<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Custody;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidCustody;
use MohamedMoussaSoli\Accounting\Exceptions\OverSettlement;
use MohamedMoussaSoli\Accounting\Finance\BaseRates;
use MohamedMoussaSoli\Accounting\Finance\Models\Custody;
use MohamedMoussaSoli\Accounting\Finance\Models\CustodySettlement;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\Numbering;
use MohamedMoussaSoli\Accounting\Finance\Once;
use MohamedMoussaSoli\Accounting\Finance\Treasury\MoneyAccounts;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Ledger;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Periods;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;
use MohamedMoussaSoli\Accounting\Subledger\Models\OpenItem;
use MohamedMoussaSoli\Accounting\Subledger\OpenItems;
use MohamedMoussaSoli\Accounting\Subledger\Party;

/**
 * Money that employees hold for the entity, or owe it, until they account for
 * it with receipts, cash or a deduction.
 */
final readonly class Custodies
{
    public function __construct(
        private Entity $entity,
        private Ledger $ledger,
        private AccountRoles $roles,
        private MoneyAccounts $accounts,
        private Periods $periods,
        private OpenItems $items,
        private BaseRates $rates,
        private Numbering $numbers,
        private Once $once,
        private Sequences $sequences,
        private FeatureManager $features,
        private AuditLog $audit,
    ) {}

    public function give(Model $employee, Money $amount): CustodyBuilder
    {
        return new CustodyBuilder($this, $employee, $amount);
    }

    /**
     * Accounts for a custody, in full or in part.
     */
    public function settle(Custody $custody): CustodySettlementBuilder
    {
        return new CustodySettlementBuilder($this, $custody);
    }

    public function post(CustodyRequest $request): Custody
    {
        return $this->once->run(Custody::class, $request->operation->idempotencyKey, $request->fingerprint(), fn (): Custody => $this->write($request));
    }

    public function postSettlement(CustodySettlementRequest $request): CustodySettlement
    {
        return $this->once->run(CustodySettlement::class, $request->operation->idempotencyKey, $request->fingerprint(), fn (): CustodySettlement => $this->writeSettlement($request));
    }

    /**
     * Takes back a custody that was never given. Void its settlements first.
     */
    public function void(Custody $custody, DateTimeInterface|string|null $on = null): Custody
    {
        return DB::transaction(function () use ($custody, $on): Custody {
            $custody = $this->current($custody);

            if ($custody->settlements()->whereNull('voided_on')->exists()) {
                throw new InvalidCustody("Custody [{$custody->number}] has settlements. Void them first.", ['custody' => $custody->id]);
            }

            $this->takeBack($custody, $custody->entry, $custody->given_on, $on);

            return $custody;
        });
    }

    public function voidSettlement(CustodySettlement $settlement, DateTimeInterface|string|null $on = null): CustodySettlement
    {
        return DB::transaction(function () use ($settlement, $on): CustodySettlement {
            $this->current($settlement->custody);
            $settlement = $this->sequences->lockRow($settlement);

            if ($settlement->isVoided()) {
                throw new InvalidCustody("Settlement [{$settlement->number}] is already void.", ['settlement' => $settlement->id]);
            }

            $this->takeBack($settlement, $settlement->entry, $settlement->settled_on, $on);

            return $settlement;
        });
    }

    /**
     * What the employee still has to account for.
     */
    public function outstanding(Custody $custody): Money
    {
        $this->assertOwn($custody);
        $item = $this->items->behind($custody->entry)->firstOrFail();

        return $item->openMoney();
    }

    /**
     * Custodies that are not fully settled, first due first.
     *
     * @return Collection<int, Custody>
     */
    public function open(?Model $employee = null): Collection
    {
        return Custody::query()->outstanding()
            ->with('moneyAccount')
            ->where('entity_id', $this->entity->id)
            ->when($employee, fn ($query) => $query->where('party_type', $employee?->getMorphClass())->where('party_id', (string) $employee?->getKey()))
            ->orderBy('due_on')
            ->orderBy('id')
            ->get();
    }

    private function write(CustodyRequest $request): Custody
    {
        $this->features->ensure('expenses');
        $from = $this->accounts->get($request->from);
        $date = $request->operation->date;
        $dueOn = $request->dueOn ?? $date;

        $problem = match (true) {
            $request->employee->getKey() === null => 'the employee must be saved first',
            ! $request->amount->isPositive() => "the amount must be above zero, [{$request->amount}] given",
            $dueOn->isBefore($date) => 'it is due before it is given',
            default => null,
        };

        if ($problem !== null) {
            throw new InvalidCustody("The custody cannot be given: {$problem}.");
        }

        $this->assertCurrency($from, $request->amount);

        $custody = Custody::query()->create([
            'entity_id' => $this->entity->id,
            'number' => $this->numbers->next('custody', $date),
            'party_type' => $request->employee->getMorphClass(),
            'party_id' => (string) $request->employee->getKey(),
            'money_account_id' => $from->id,
            'amount' => $request->amount->minor,
            'given_on' => $date,
            'due_on' => $dueOn,
        ] + $request->operation->columns($request->fingerprint()));

        $rate = $this->rates->of($from->holds(), $request->rate, $date);
        $reference = $request->operation->reference;

        $entry = $this->journal($date, $request->operation->memoFor($custody->number), $custody)
            ->debit($this->roles->resolveControl('employee_advances'), $request->amount, $request->employee, rate: $rate, dueOn: $dueOn, reference: $reference ?? $custody->number)
            ->credit($from->account, $request->amount, rate: $rate, reference: $reference)
            ->post();

        $custody->update(['entry_id' => $entry->id]);
        $this->audit->record($this->entity->id, 'custody.given', $custody, ['number' => $custody->number, 'amount' => (string) $request->amount]);

        return $custody;
    }

    private function writeSettlement(CustodySettlementRequest $request): CustodySettlement
    {
        $custody = $this->current($request->custody);
        $operation = $request->operation;

        if ($operation->date->isBefore($custody->given_on)) {
            throw new InvalidCustody("Custody [{$custody->number}] was only given on {$custody->given_on->format('Y-m-d')}.", ['custody' => $custody->id]);
        }

        $account = $this->accounts->get($request->through ?? $custody->moneyAccount);
        $this->assertCurrency($account, $custody->money());

        /** @var OpenItem $item */
        $item = $this->items->ofEntry($custody->entry)->first();
        [$spent, $returned, $cleared, $excess] = $this->amounts($request, $item);

        // Spent money is worth what it was when it was given, and what the
        // employee paid on top is worth what it is today.
        $carried = $this->items->baseShare($item, $cleared);
        $rate = $excess->isPositive() ? $this->rates->of($account->holds(), $request->rate, $operation->date) : null;
        $extra = $rate === null ? Money::zero($carried->currency) : $rate->convert($excess);
        $shares = $carried->plus($extra)->allocate([...array_map(fn (Spending $spending): int => $spending->amount->minor, $request->spendings), $returned->minor]);

        $settlement = CustodySettlement::query()->create([
            'entity_id' => $this->entity->id,
            'custody_id' => $custody->id,
            'number' => $this->numbers->next('custody_settlement', $operation->date),
            'settled_on' => $operation->date,
            'spent' => $spent->minor,
            'returned' => $returned->minor,
            'reimbursed' => $excess->minor,
        ] + $operation->columns($request->fingerprint()));

        // What it settles comes first, so that the line can be found by its number.
        $entry = $this->journal($operation->date, $operation->memoFor($settlement->number), $settlement)
            ->credit($item->account, $cleared, (new Party($custody->party_type, $custody->party_id))->reference(), base: $carried, reference: $item->reference);

        foreach ($request->spendings as $index => $spending) {
            $entry->debit($spending->account, $spending->amount, $spending->party, base: $shares[$index], description: $spending->description, dimensions: $spending->dimensions, reference: $operation->reference);
        }

        if ($returned->isPositive()) {
            $entry->debit($account->account, $returned, base: $shares[count($request->spendings)], reference: $operation->reference);
        }

        if ($excess->isPositive()) {
            $entry->credit($account->account, $excess, base: $extra, reference: $operation->reference);
        }

        $entry = $entry->post();
        $settlement->update(['entry_id' => $entry->id]);

        /** @var OpenItem $settling */
        $settling = $this->items->ofEntry($entry)->get(1);
        $this->items->match($item, $settling, $cleared, $operation->date);
        $this->audit->record($this->entity->id, 'custody.settled', $settlement, ['number' => $settlement->number, 'amount' => (string) $cleared]);

        return $settlement;
    }

    /**
     * @return array{Money, Money, Money, Money} what was spent, what came back, what that clears, and what was paid on top
     */
    private function amounts(CustodySettlementRequest $request, OpenItem $item): array
    {
        $open = $item->openMoney();
        $spent = Money::zero($open->currency);

        foreach ([...array_map(fn (Spending $spending): Money => $spending->amount, $request->spendings), ...($request->returned === null ? [] : [$request->returned])] as $amount) {
            if (! $amount->currency->is($open->currency)) {
                throw new CurrencyMismatch("The custody is in {$open->currency->code}, not {$amount->currency->code}.", ['expected' => $open->currency->code, 'actual' => $amount->currency->code]);
            }

            if (! $amount->isPositive()) {
                throw new InvalidCustody("Every amount of a settlement must be above zero, [{$amount}] given.");
            }

            $spent = $spent->plus($amount);
        }

        if ($spent->isZero()) {
            throw new InvalidCustody('A settlement needs something that was spent or returned.');
        }

        $returned = $request->returned ?? Money::zero($open->currency);
        $excess = $spent->compareTo($open) > 0 ? $spent->minus($open) : Money::zero($open->currency);

        if ($excess->isPositive() && (! $request->reimburses || $returned->isPositive() || $open->isZero())) {
            throw new OverSettlement("Only {$open} is left of the custody, {$spent} given.", ['open' => (string) $open, 'given' => (string) $spent]);
        }

        return [$spent->minus($returned), $returned, $spent->minus($excess), $excess];
    }

    private function takeBack(Custody|CustodySettlement $record, JournalEntry $entry, CarbonImmutable $day, DateTimeInterface|string|null $on): void
    {
        $date = $on === null ? $this->periods->openDay($day) : LedgerDate::parse($on);

        if ($date->isBefore($day)) {
            throw new InvalidCustody("[{$record->number}] cannot be void before {$day->format('Y-m-d')}.", ['date' => $date->format('Y-m-d')]);
        }

        if ($record instanceof CustodySettlement) {
            $this->items->release($entry, $date);
        }

        $record->update(['voided_on' => $date]);
        $this->ledger->reverse($entry, $date, "Void of {$record->number}");
        $this->audit->record($this->entity->id, $record instanceof Custody ? 'custody.voided' : 'custody.settlement_voided', $record, ['number' => $record->number]);
    }

    private function assertCurrency(MoneyAccount $account, Money $money): void
    {
        if (! $money->currency->is($account->holds())) {
            throw new CurrencyMismatch("Account [{$account->account->code}] holds {$account->currency}, not {$money->currency->code}.", ['expected' => $account->currency, 'actual' => $money->currency->code]);
        }
    }

    private function assertOwn(Custody $custody): void
    {
        if ($custody->entity_id !== $this->entity->id) {
            throw new EntityMismatch("The custody does not belong to entity [{$this->entity->code}].", ['entity' => $this->entity->code, 'custody' => $custody->id]);
        }
    }

    /**
     * Read again under the ledger lock, and still valid.
     */
    private function current(Custody $custody): Custody
    {
        $this->assertOwn($custody);
        $this->sequences->lockLedger($this->entity);
        $custody = $this->sequences->lockRow($custody);

        return $custody->isVoided()
            ? throw new InvalidCustody("Custody [{$custody->number}] is void.", ['custody' => $custody->id])
            : $custody;
    }

    private function journal(CarbonImmutable $date, string $memo, Custody|CustodySettlement $source): JournalBuilder
    {
        return (new JournalBuilder($this->ledger, (string) config('accounting.finance.journals.treasury')))
            ->on($date)
            ->memo($memo)
            ->source($source)
            ->allowControlAccounts();
    }
}
