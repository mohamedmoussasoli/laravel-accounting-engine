<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Subledger;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Contracts\ActorResolver;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidSettlement;
use MohamedMoussaSoli\Accounting\Exceptions\ItemSettled;
use MohamedMoussaSoli\Accounting\Exceptions\OverSettlement;
use MohamedMoussaSoli\Accounting\Exceptions\SettlementUndone;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Ledger;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Ledger\Periods;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;
use MohamedMoussaSoli\Accounting\Subledger\Models\OpenItem;
use MohamedMoussaSoli\Accounting\Subledger\Models\Settlement;

/**
 * Matches what parties owe with what was paid.
 */
final readonly class OpenItems
{
    public function __construct(
        private Entity $entity,
        private Ledger $ledger,
        private Periods $periods,
        private Sequences $sequences,
        private AuditLog $audit,
        private ActorResolver $actors,
    ) {}

    /**
     * What is still open for a party, first due first.
     *
     * @return Collection<int, OpenItem>
     */
    public function of(Model $party, ?Side $side = null, Currency|string|null $currency = null, ?Account $account = null): Collection
    {
        return $this->query()
            ->open()
            ->where('party_type', $party->getMorphClass())
            ->where('party_id', (string) $party->getKey())
            ->when($side, fn (Builder $query) => $query->where('side', $side))
            ->when($currency, fn (Builder $query) => $query->where('currency', Currency::of($currency ?? '')->code))
            ->when($account, fn (Builder $query) => $query->where('account_id', $account?->id))
            ->orderBy('due_on')
            ->orderBy('id')
            ->get();
    }

    /**
     * The items behind an entry, or behind all the entries of a document.
     *
     * @return Collection<int, OpenItem>
     */
    public function behind(Model $target): Collection
    {
        if ($target instanceof OpenItem) {
            return new Collection([$target]);
        }

        $entries = JournalEntry::query()->where('entity_id', $this->entity->id)->posted();

        if ($target instanceof JournalEntry) {
            $entries->whereKey($target->id);
        } else {
            $entries->where('source_type', $target->getMorphClass())->where('source_id', (string) $target->getKey());
        }

        return $this->query()
            ->whereIn('line_id', JournalLine::query()->whereIn('entry_id', $entries->select('id'))->select('id'))
            ->orderBy('due_on')
            ->orderBy('id')
            ->get();
    }

    /**
     * Matches two opposite items of one party, by default as far as they go.
     * Items on different accounts, such as an advance and an invoice, are first
     * brought together by an entry. When the two were worth something else in
     * the base currency, the difference is posted as an exchange gain or loss.
     *
     * @return list<Settlement> two when an entry had to bring the items together
     */
    public function settle(OpenItem $one, OpenItem $other, ?Money $amount = null, DateTimeInterface|string|null $on = null): array
    {
        return DB::transaction(function () use ($one, $other, $amount, $on): array {
            $this->sequences->lockLedger($this->entity);
            [$debit, $credit] = $this->pair($one, $other);

            $most = $debit->openMoney()->compareTo($credit->openMoney()) > 0 ? $credit->openMoney() : $debit->openMoney();
            $amount ??= $most;
            $this->assertAmount($amount, $most);

            $earliest = $debit->posted_on->max($credit->posted_on);
            $date = $on === null ? $this->periods->openDay($earliest) : LedgerDate::parse($on);

            if ($date->isBefore($earliest)) {
                throw new InvalidSettlement(
                    "Items cannot be settled before both exist, on {$earliest->format('Y-m-d')}.",
                    ['date' => $date->format('Y-m-d')],
                );
            }

            return $debit->account_id === $credit->account_id
                ? [$this->match($debit, $credit, $amount, $date)]
                : $this->transfer($debit, $credit, $amount, $date);
        });
    }

    /**
     * Opens both items again, and reverses what the settlement posted.
     */
    public function undo(Settlement $settlement, DateTimeInterface|string|null $on = null): void
    {
        DB::transaction(function () use ($settlement, $on): void {
            $this->sequences->lockLedger($this->entity);
            $settlement = $this->current($settlement);

            $together = $settlement->transfer_entry_id === null
                ? new Collection([$settlement])
                : Settlement::query()->active()->where('transfer_entry_id', $settlement->transfer_entry_id)->orderByDesc('id')->get()
                    ->map(fn (Settlement $part): Settlement => $this->current($part));

            $date = $on === null ? $this->periods->openDay($settlement->settled_on) : LedgerDate::parse($on);
            $date = $date->max($settlement->settled_on);

            foreach ($together as $part) {
                $this->reopen($part, $date);
            }

            if ($settlement->transferEntry !== null) {
                $this->ledger->reverse($settlement->transferEntry, $date);
            }
        });
    }

    /**
     * Undoes every settlement that an entry took part in, so that it can be
     * reversed.
     *
     * @param  JournalEntry|null  $with  only the settlements with this entry
     */
    public function release(JournalEntry $entry, DateTimeInterface|string|null $on = null, ?JournalEntry $with = null): void
    {
        DB::transaction(function () use ($entry, $on, $with): void {
            $this->sequences->lockLedger($this->entity);
            $items = $this->ofEntry($entry)->modelKeys();
            $others = $with === null ? null : $this->ofEntry($with)->modelKeys();

            $settlements = fn (): ?Settlement => Settlement::query()->active()
                ->where(fn (Builder $query) => $query->whereIn('debit_item_id', $items)->orWhereIn('credit_item_id', $items))
                ->when($others !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereIn('debit_item_id', $others)->orWhereIn('credit_item_id', $others)))
                ->orderByDesc('id')
                ->first();

            while (($settlement = $settlements()) !== null) {
                $this->undo($settlement, $on);
            }
        });
    }

    /**
     * Matches two locked items on the same account.
     *
     * @internal
     */
    public function match(OpenItem $debit, OpenItem $credit, Money $amount, CarbonImmutable $date, ?JournalEntry $transfer = null): Settlement
    {
        $debitBase = $this->baseShare($debit, $amount);
        $creditBase = $this->baseShare($credit, $amount);

        foreach ([[$debit, $debitBase], [$credit, $creditBase]] as [$item, $base]) {
            $item->update(['open_amount' => $item->open_amount - $amount->minor, 'open_base' => $item->open_base - $base->minor]);
        }

        $settlement = Settlement::query()->create([
            'entity_id' => $this->entity->id,
            'debit_item_id' => $debit->id,
            'credit_item_id' => $credit->id,
            'amount' => $amount->minor,
            'debit_base' => $debitBase->minor,
            'credit_base' => $creditBase->minor,
            'settled_on' => $date,
            'exchange_entry_id' => $this->postDifference($debit, $creditBase->minus($debitBase), $date)?->id,
            'transfer_entry_id' => $transfer?->id,
            'created_by' => $this->actors->actorId(),
        ]);

        $this->audit->record($this->entity->id, 'items.settled', $settlement, ['amount' => (string) $amount, 'debit_item' => $debit->id, 'credit_item' => $credit->id]);

        return $settlement;
    }

    /**
     * What a part of an item is worth in the base currency. The last part takes
     * whatever is left, so nothing stays behind.
     *
     * @internal
     */
    public function baseShare(OpenItem $item, Money $amount): Money
    {
        $openBase = Money::ofMinor($item->open_base, $this->entity->baseCurrency());

        return $amount->minor === $item->open_amount
            ? $openBase
            : $openBase->allocate([$amount->minor, $item->open_amount - $amount->minor])[0];
    }

    /**
     * The items of one entry by the number of their line, locked.
     *
     * @internal
     *
     * @return Collection<int, OpenItem>
     */
    public function ofEntry(JournalEntry $entry): Collection
    {
        $lines = JournalLine::query()->where('entry_id', $entry->id)->pluck('line_no', 'id');

        return $this->query()->whereIn('line_id', $lines->keys())->orderBy('id')->get()
            ->map(fn (OpenItem $item): OpenItem => $this->lock($item))
            ->keyBy(fn (OpenItem $item): int => $lines[$item->line_id]);
    }

    /**
     * Reads an item again under the ledger lock. One at a time by its key,
     * because MySQL may scan a small table for anything else and lock the
     * items of other entities with it.
     *
     * @internal
     */
    public function lock(OpenItem $item): OpenItem
    {
        if ($item->entity_id !== $this->entity->id) {
            throw new EntityMismatch("The open item does not belong to entity [{$this->entity->code}].", ['entity' => $this->entity->code, 'item' => $item->id]);
        }

        return $this->query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Matches the lines of a reversal with the lines they mirror.
     *
     * @internal
     */
    public function cancel(JournalEntry $reversal): void
    {
        /** @var JournalEntry $original */
        $original = $reversal->reversalOf;

        if (Settlement::query()->active()->where(fn (Builder $query) => $query
            ->where('exchange_entry_id', $original->id)
            ->orWhere('transfer_entry_id', $original->id))->exists()) {
            throw new ItemSettled("Entry [{$original->number}] belongs to a settlement. Undo the settlement instead.", ['entry' => $original->id]);
        }

        $mirrored = $this->ofEntry($reversal);

        foreach ($this->ofEntry($original) as $lineNo => $item) {
            if (! $item->isUntouched()) {
                throw new ItemSettled(
                    "Entry [{$original->number}] is already settled with other entries. Undo those settlements first.",
                    ['entry' => $original->id, 'item' => $item->id],
                );
            }

            /** @var OpenItem $mirror */
            $mirror = $mirrored->get($lineNo);
            [$debit, $credit] = $item->side === Side::Debit ? [$item, $mirror] : [$mirror, $item];

            $this->match($debit, $credit, $item->money(), $reversal->entry_date);
        }
    }

    /**
     * @return array{OpenItem, OpenItem} the debit and the credit item, locked
     */
    private function pair(OpenItem $one, OpenItem $other): array
    {
        [$one, $other] = $one->id < $other->id ? [$this->lock($one), $this->lock($other)] : array_reverse([$this->lock($other), $this->lock($one)]);

        $problem = match (true) {
            $one->side === $other->side => 'they are on the same side',
            [$one->party_type, $one->party_id] !== [$other->party_type, $other->party_id] => 'they belong to different parties',
            $one->currency !== $other->currency => "one is in {$one->currency} and the other in {$other->currency}",
            default => null,
        };

        if ($problem !== null) {
            throw new InvalidSettlement("The items cannot settle each other: {$problem}.", ['item' => $one->id, 'other_item' => $other->id]);
        }

        return $one->side === Side::Debit ? [$one, $other] : [$other, $one];
    }

    private function assertAmount(Money $amount, Money $most): void
    {
        if (! $amount->currency->is($most->currency)) {
            throw new CurrencyMismatch(
                "The items are in {$most->currency->code}, not {$amount->currency->code}.",
                ['expected' => $most->currency->code, 'actual' => $amount->currency->code],
            );
        }

        if ($amount->compareTo($most) > 0 || $most->isZero()) {
            throw new OverSettlement("Only {$most} is open, {$amount} given.", ['open' => (string) $most, 'given' => (string) $amount]);
        }

        if (! $amount->isPositive()) {
            throw new InvalidSettlement("The amount to settle must be above zero, [{$amount}] given.");
        }
    }

    /**
     * @return list<Settlement>
     */
    private function transfer(OpenItem $debit, OpenItem $credit, Money $amount, CarbonImmutable $date): array
    {
        $party = (new Party($debit->party_type, $debit->party_id))->reference();
        [$debitBase, $creditBase] = [$this->baseShare($debit, $amount), $this->baseShare($credit, $amount)];

        $entry = $this->journal($date, "Settlement of {$this->label($debit)} with {$this->label($credit)}")
            ->debit($credit->account, $amount, $party, base: $creditBase, reference: $credit->reference)
            ->credit($debit->account, $amount, $party, base: $debitBase, reference: $debit->reference);

        $entry = $this->withDifference($entry, $creditBase->minus($debitBase))->post();

        /** @var OpenItem $moved */
        /** @var OpenItem $cleared */
        [1 => $moved, 2 => $cleared] = $this->ofEntry($entry);

        return [
            $this->match($moved, $credit, $amount, $date, $entry),
            $this->match($debit, $cleared, $amount, $date, $entry),
        ];
    }

    /**
     * @param  Money  $gain  negative for a loss
     */
    private function postDifference(OpenItem $debit, Money $gain, CarbonImmutable $date): ?JournalEntry
    {
        if ($gain->isZero()) {
            return null;
        }

        $party = (new Party($debit->party_type, $debit->party_id))->reference();
        $nothing = Money::zero($debit->currency);
        $entry = $this->journal($date, "Exchange difference on {$this->label($debit)}");

        $entry = $gain->isPositive()
            ? $entry->debit($debit->account, $nothing, $party, base: $gain, reference: $debit->reference)
            : $entry->credit($debit->account, $nothing, $party, base: $gain->abs(), reference: $debit->reference);

        return $this->withDifference($entry, $gain)->post();
    }

    private function withDifference(JournalBuilder $entry, Money $gain): JournalBuilder
    {
        return match (true) {
            $gain->isPositive() => $entry->credit(AccountRoles::EXCHANGE_GAIN, $gain),
            $gain->isNegative() => $entry->debit(AccountRoles::EXCHANGE_LOSS, $gain->abs()),
            default => $entry,
        };
    }

    private function journal(CarbonImmutable $date, string $memo): JournalBuilder
    {
        return (new JournalBuilder($this->ledger, (string) config('accounting.finance.journals.settlements')))
            ->on($date)
            ->memo($memo)
            ->allowControlAccounts();
    }

    private function reopen(Settlement $settlement, CarbonImmutable $date): void
    {
        foreach ([[$settlement->debitItem, $settlement->debit_base], [$settlement->creditItem, $settlement->credit_base]] as [$item, $base]) {
            $item = $this->lock($item);
            $item->update(['open_amount' => $item->open_amount + $settlement->amount, 'open_base' => $item->open_base + $base]);
        }

        $settlement->update(['undone_on' => $date]);
        $this->audit->record($this->entity->id, 'items.reopened', $settlement, ['amount' => (string) $settlement->money()]);

        if ($settlement->exchangeEntry !== null) {
            $this->ledger->reverse($settlement->exchangeEntry, $date);
        }
    }

    private function current(Settlement $settlement): Settlement
    {
        if ($settlement->entity_id !== $this->entity->id) {
            throw new EntityMismatch("The settlement does not belong to entity [{$this->entity->code}].", ['entity' => $this->entity->code, 'settlement' => $settlement->id]);
        }

        $settlement = Settlement::query()->whereKey($settlement->id)->lockForUpdate()->firstOrFail();

        if (! $settlement->isActive()) {
            throw new SettlementUndone('The settlement was already undone.', ['settlement' => $settlement->id]);
        }

        return $settlement;
    }

    private function label(OpenItem $item): string
    {
        return $item->reference ?? "item {$item->id}";
    }

    /**
     * @return Builder<OpenItem>
     */
    private function query(): Builder
    {
        return OpenItem::query()->where('entity_id', $this->entity->id);
    }
}
