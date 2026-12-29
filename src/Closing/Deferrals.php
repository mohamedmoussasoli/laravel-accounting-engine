<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Approvals\Approvals;
use MohamedMoussaSoli\Accounting\Closing\Models\Deferral;
use MohamedMoussaSoli\Accounting\Closing\Models\DeferralPart;
use MohamedMoussaSoli\Accounting\Contracts\ActorResolver;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Rates\RateFinder;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\AccountingException;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDeferral;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\ChartOfAccounts;
use MohamedMoussaSoli\Accounting\Ledger\Dimensions;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Ledger;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;

/**
 * Spreads an amount over the months it belongs to.
 *
 * What was paid or received already is posted first, to the holding account:
 * the bill of a year of insurance goes to prepaid expenses, for example. A
 * deferral then moves it on, month by month. Accruals work the other way round:
 * they build up a balance that the bill takes away.
 */
final readonly class Deferrals
{
    private const int MAX_PARTS = 600;

    public function __construct(
        private Entity $entity,
        private Ledger $ledger,
        private ChartOfAccounts $accounts,
        private AccountRoles $roles,
        private Dimensions $dimensions,
        private RateFinder $rates,
        private Approvals $approvals,
        private Sequences $sequences,
        private FeatureManager $features,
        private AuditLog $audit,
        private ActorResolver $actors,
    ) {}

    /**
     * @param  string  $name  its own within the entity
     * @param  Account|string  $account  the expense or revenue account, or the name of an account role
     * @param  DateTimeInterface|string  $from  the first day it is about
     * @param  DateTimeInterface|string  $to  the last day it is about
     * @param  Account|string|null  $holding  instead of the usual balance sheet account of its kind
     * @param  ExchangeRate|string|null  $rate  of what was paid in a foreign currency, instead of the stored one of the first day
     * @param  Money|null  $base  what was paid in the base currency, when it is known, instead of a rate
     * @param  array<string, string|array<string, int|string>>  $dimensions  of the expense or revenue, see JournalBuilder::debit()
     */
    public function create(
        string $name,
        DeferralKind $kind,
        Account|string $account,
        Money $amount,
        DateTimeInterface|string $from,
        DateTimeInterface|string $to,
        Spread $spread = Spread::Monthly,
        Account|string|null $holding = null,
        ExchangeRate|string|null $rate = null,
        ?Money $base = null,
        array $dimensions = [],
    ): Deferral {
        $this->features->ensure('deferrals');
        [$from, $to] = [LedgerDate::parse($from), LedgerDate::parse($to)];

        $problem = match (true) {
            trim($name) === '' || mb_strlen($name) > 191 => 'its name must have 1 to 191 characters',
            ! $amount->isPositive() => 'its amount must be above zero',
            $to->isBefore($from) => 'it ends before it starts',
            $from->addMonthsNoOverflow(self::MAX_PARTS)->isBefore($to) => 'it covers more than '.self::MAX_PARTS.' months',
            default => null,
        };

        if ($problem !== null) {
            throw $this->invalid($name, $problem);
        }

        $parts = $spread->parts($from, $to);

        if (! end($parts)[0]->equalTo($to)) {
            throw $this->invalid($name, 'it does not cover whole months. Spread it by days');
        }

        $base = $this->baseValue($name, $kind, $amount, $rate, $base, $from);
        $weights = array_column($parts, 1);
        [$amounts, $baseAmounts] = [$amount->allocate($weights), $base?->allocate($weights)];

        $values = $this->target($account, $dimensions) + [
            'entity_id' => $this->entity->id,
            'name' => $name,
            'kind' => $kind,
            'spread' => $spread,
            'holding_account_id' => $this->postable($holding ?? $kind->holdingRole())->id,
            'currency' => $amount->currency->code,
            'amount' => $amount->minor,
            'base_amount' => $base?->minor,
            'starts_on' => $from,
            'ends_on' => $to,
            'is_stopped' => false,
        ];

        try {
            return DB::transaction(function () use ($values, $parts, $amounts, $baseAmounts): Deferral {
                $this->sequences->lockLedger($this->entity);
                $deferral = Deferral::query()->create($values);
                $rows = [];

                foreach ($parts as $index => [$day]) {
                    // A tiny amount may not be enough for every month.
                    if (! $amounts[$index]->isZero() || ($baseAmounts !== null && ! $baseAmounts[$index]->isZero())) {
                        $rows[] = [
                            'deferral_id' => $deferral->id,
                            'number' => count($rows) + 1,
                            'falls_on' => $day->format('Y-m-d'),
                            'amount' => $amounts[$index]->minor,
                            'base_amount' => $baseAmounts === null ? null : $baseAmounts[$index]->minor,
                        ];
                    }
                }

                foreach (array_chunk($rows, 100) as $chunk) {
                    DeferralPart::query()->insert($chunk);
                }

                $this->audit->record($this->entity->id, 'deferral.created', $deferral, ['name' => $deferral->name]);

                return $deferral;
            });
        } catch (UniqueConstraintViolationException) {
            throw new InvalidDeferral("There already is a deferral [{$name}].", ['name' => $name]);
        }
    }

    /**
     * Posts every part that is due, or submits it when it needs approval. One
     * deferral that fails waits for the next run and does not hold up the others.
     *
     * @param  DateTimeInterface|string|null  $until  the last day to post, or null for today
     */
    public function run(DateTimeInterface|string|null $until = null): ScheduledRun
    {
        $this->features->ensure('deferrals');
        $until = $until === null ? LedgerDate::today() : LedgerDate::parse($until);
        [$entries, $failures] = [[], []];

        $due = DeferralPart::query()
            ->with('deferral')
            ->whereNull('entry_id')
            ->where('falls_on', '<=', $until->format('Y-m-d'))
            ->whereIn('deferral_id', $this->query()->where('is_stopped', false)->select('id'))
            ->orderBy('falls_on')
            ->orderBy('id')
            ->get();

        foreach ($due as $part) {
            if (isset($failures[$part->deferral_id])) {
                continue;
            }

            try {
                $entry = $this->postPart($part);

                if ($entry !== null) {
                    $entries[] = $entry;
                }
            } catch (AccountingException $exception) {
                $failures[$part->deferral_id] = new ScheduledFailure($part->deferral, $part->falls_on, $exception);
            }
        }

        return new ScheduledRun($entries, array_values($failures));
    }

    /**
     * Posts all that is left at once, for example because the contract ended.
     */
    public function finish(Deferral $deferral, DateTimeInterface|string $on): JournalEntry
    {
        $this->features->ensure('deferrals');
        $on = LedgerDate::parse($on);

        return DB::transaction(function () use ($deferral, $on): JournalEntry {
            $this->ledger->lockComplete();
            $deferral = $this->current($deferral);
            $left = $deferral->parts()->outstanding()->with('entry')->get();

            if ($left->isEmpty()) {
                throw $this->unfinished($deferral, 'nothing is left of it');
            }

            if ($left->contains(fn (DeferralPart $part): bool => $part->entry !== null && ! $part->entry->isPosted())) {
                throw $this->unfinished($deferral, 'a draft of it is still waiting. Post or delete that first');
            }

            $entry = $this->approvals->post($this->entry(
                $deferral,
                $on,
                Money::ofMinor((int) $left->sum('amount'), $deferral->currency),
                $deferral->base_amount === null ? null : Money::ofMinor((int) $left->sum('base_amount'), $this->entity->baseCurrency()),
                "{$deferral->name}, the rest",
            ));

            DeferralPart::query()->whereIn('id', $left->modelKeys())->update(['entry_id' => $entry->id]);
            $this->audit->record($this->entity->id, 'deferral.finished', $deferral, ['name' => $deferral->name, 'entry' => $entry->id]);

            return $entry;
        });
    }

    /**
     * Posts the months that are left somewhere else.
     *
     * @param  Account|string  $account  an account, or the name of an account role
     * @param  array<string, string|array<string, int|string>>  $dimensions
     */
    public function change(Deferral $deferral, Account|string $account, array $dimensions = []): Deferral
    {
        $this->features->ensure('deferrals');

        return $this->update($deferral, 'changed', $this->target($account, $dimensions));
    }

    /**
     * Leaves the rest on the holding account until it is resumed or finished.
     */
    public function stop(Deferral $deferral): Deferral
    {
        return $this->update($deferral, 'stopped', ['is_stopped' => true]);
    }

    /**
     * Months that passed in between are caught up on the next run.
     */
    public function resume(Deferral $deferral): Deferral
    {
        return $this->update($deferral, 'resumed', ['is_stopped' => false]);
    }

    /**
     * What is not in the ledger yet. An entry that was reversed counts again.
     */
    public function outstanding(Deferral $deferral): Money
    {
        $this->assertOwn($deferral);

        return Money::ofMinor((int) $deferral->parts()->outstanding()->sum('amount'), $deferral->currency);
    }

    /**
     * @return Builder<Deferral>
     */
    public function query(): Builder
    {
        return Deferral::query()->where('entity_id', $this->entity->id);
    }

    /**
     * Another process may be doing the same, so what is due is only known under
     * the lock.
     */
    private function postPart(DeferralPart $part): ?JournalEntry
    {
        return DB::transaction(function () use ($part): ?JournalEntry {
            $deferral = $this->current($part->deferral);
            $part = $this->sequences->lockRow($part);

            if ($part->entry_id !== null || $deferral->is_stopped) {
                return null;
            }

            $entry = $this->approvals->post($this->entry(
                $deferral,
                $part->falls_on,
                Money::ofMinor($part->amount, $deferral->currency),
                $part->base_amount === null ? null : Money::ofMinor($part->base_amount, $this->entity->baseCurrency()),
                "{$deferral->name}, {$part->number} of {$deferral->parts()->count()}",
            )->idempotencyKey("deferral:{$part->id}"));

            $part->update(['entry_id' => $entry->id]);

            return $entry;
        });
    }

    private function entry(Deferral $deferral, CarbonImmutable $day, Money $amount, ?Money $base, string $memo): JournalBuilder
    {
        $entry = (new JournalBuilder($this->ledger, (string) config('accounting.closing.journals.deferrals')))->on($day)->memo($memo)->source($deferral);
        $isDebit = $deferral->kind->side() === Side::Debit;

        // The debit goes first, as everywhere else.
        return $isDebit
            ? $entry->debit($deferral->account, $amount, base: $base, dimensions: $deferral->dimensions)->credit($deferral->holdingAccount, $amount, base: $base)
            : $entry->debit($deferral->holdingAccount, $amount, base: $base)->credit($deferral->account, $amount, base: $base, dimensions: $deferral->dimensions);
    }

    private function baseValue(string $name, DeferralKind $kind, Money $amount, ExchangeRate|string|null $rate, ?Money $base, CarbonImmutable $on): ?Money
    {
        $currency = $this->entity->baseCurrency();
        $isGiven = $rate !== null || $base !== null;

        $problem = match (true) {
            $rate !== null && $base !== null => 'give either a rate or a base amount, not both',
            $isGiven && ! $kind->hasFixedValue() => 'what is only due later gets the rate of every day it is posted',
            $isGiven && $amount->currency->is($currency) => "money in the base currency {$currency->code} needs no rate",
            $base !== null && (! $base->isPositive() || ! $base->currency->is($currency)) => "its base amount must be above zero and in {$currency->code}",
            default => null,
        };

        if ($problem !== null) {
            throw $this->invalid($name, $problem);
        }

        if (! $kind->hasFixedValue()) {
            return null;
        }

        if ($base !== null) {
            return $base;
        }

        $rate ??= $this->rates->find($this->entity, $amount->currency, $currency, $on);

        return ($rate instanceof ExchangeRate ? $rate : ExchangeRate::of($amount->currency, $currency, $rate, $on))->convert($amount);
    }

    /**
     * @param  array<string, string|array<string, int|string>>  $dimensions
     * @return array<string, mixed>
     */
    private function target(Account|string $account, array $dimensions): array
    {
        if ($dimensions !== []) {
            $this->features->ensure('dimensions');
            $this->dimensions->split($dimensions, Money::zero($this->entity->baseCurrency()), Money::zero($this->entity->baseCurrency()));
        }

        return ['account_id' => $this->postable($account)->id, 'dimensions' => $dimensions, 'planned_by' => $this->actors->actorId()];
    }

    private function postable(Account|string $account): Account
    {
        $account = is_string($account) ? $this->roles->resolve($account) : $this->accounts->resolve($account);

        return $account->is_group || $account->is_control
            ? throw new InvalidDeferral("Account [{$account->code}] is a group or a control account, which a deferral cannot use.", ['account' => $account->code])
            : $account;
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function update(Deferral $deferral, string $event, array $changes): Deferral
    {
        return DB::transaction(function () use ($deferral, $event, $changes): Deferral {
            $deferral = $this->current($deferral);
            $deferral->update($changes);
            $this->audit->record($this->entity->id, "deferral.{$event}", $deferral, ['name' => $deferral->name]);

            return $deferral;
        });
    }

    /**
     * Read again under the ledger lock.
     */
    private function current(Deferral $deferral): Deferral
    {
        $this->assertOwn($deferral);
        $this->sequences->lockLedger($this->entity);

        return $this->sequences->lockRow($deferral);
    }

    private function assertOwn(Deferral $deferral): void
    {
        if ($deferral->entity_id !== $this->entity->id) {
            throw new EntityMismatch("The deferral does not belong to entity [{$this->entity->code}].", ['entity' => $this->entity->code, 'deferral' => $deferral->id]);
        }
    }

    private function invalid(string $name, string $problem): InvalidDeferral
    {
        return new InvalidDeferral("The deferral [{$name}] cannot be saved: {$problem}.", ['name' => $name]);
    }

    private function unfinished(Deferral $deferral, string $problem): InvalidDeferral
    {
        return new InvalidDeferral("The deferral [{$deferral->name}] cannot be finished: {$problem}.", ['name' => $deferral->name]);
    }
}
