<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Closing\Events\FiscalYearClosed;
use MohamedMoussaSoli\Accounting\Closing\Events\FiscalYearReopened;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidYearEnd;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\PeriodStatus;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Journals;
use MohamedMoussaSoli\Accounting\Ledger\Ledger;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\FiscalYear;
use MohamedMoussaSoli\Accounting\Ledger\Models\Period;
use MohamedMoussaSoli\Accounting\Ledger\Periods;
use MohamedMoussaSoli\Accounting\Ledger\Posting\PreparedEntry;
use MohamedMoussaSoli\Accounting\Ledger\Posting\PreparedLine;

/**
 * Closes the fiscal years of one entity, one after the other. Assets,
 * liabilities and equity need nothing: their balances simply go on.
 */
final readonly class YearEnd
{
    public function __construct(
        private Entity $entity,
        private Ledger $ledger,
        private Holdings $holdings,
        private AccountRoles $roles,
        private Journals $journals,
        private Periods $periods,
        private Sequences $sequences,
        private AuditLog $audit,
    ) {}

    /**
     * Closes every period that is still open, and moves the profit to retained
     * earnings with an entry in the adjusting period. The income statement of
     * the year stays as it was.
     */
    public function close(FiscalYear $year): FiscalYear
    {
        return DB::transaction(function () use ($year): FiscalYear {
            $year = $this->current($year);

            if ($year->isClosed()) {
                throw new InvalidYearEnd("Fiscal year [{$year->name}] is already closed.", ['year' => $year->name]);
            }

            $earlier = $this->years()->where('starts_on', '<', $year->starts_on->format('Y-m-d'))->whereNull('closed_at')->orderBy('starts_on')->first();

            if ($earlier !== null) {
                throw new InvalidYearEnd("Close fiscal year [{$earlier->name}] before [{$year->name}].", ['year' => $year->name, 'earlier' => $earlier->name]);
            }

            $adjusting = $this->closePeriods($year);
            $profit = $this->moveProfit($year);
            $this->periods->close($adjusting);

            $year->update(['closed_at' => now()]);
            $this->audit->record($this->entity->id, 'fiscal_year.closed', $year, ['name' => $year->name, 'profit' => (string) $profit]);
            event(new FiscalYearClosed($year, $profit));

            return $year->unsetRelations();
        });
    }

    /**
     * Takes the closing entry back and opens the adjusting period. The other
     * periods stay closed: reopen the ones that need a correction.
     */
    public function reopen(FiscalYear $year, string $reason): FiscalYear
    {
        return DB::transaction(function () use ($year, $reason): FiscalYear {
            $year = $this->current($year);

            if (! $year->isClosed()) {
                throw new InvalidYearEnd("Fiscal year [{$year->name}] is not closed.", ['year' => $year->name]);
            }

            $later = $this->years()->where('starts_on', '>', $year->starts_on->format('Y-m-d'))->whereNotNull('closed_at')->orderByDesc('starts_on')->first();

            if ($later !== null) {
                throw new InvalidYearEnd("Reopen fiscal year [{$later->name}] before [{$year->name}].", ['year' => $year->name, 'later' => $later->name]);
            }

            $year->update(['closed_at' => null]);
            $this->periods->reopen($this->adjustingPeriod($year), $reason);
            $entry = $year->closingEntry();

            if ($entry !== null) {
                $this->ledger->mirror($entry, memo: "Reopening of {$year->name}");
            }

            $this->audit->record($this->entity->id, 'fiscal_year.reopened', $year, ['name' => $year->name, 'reason' => $reason]);
            event(new FiscalYearReopened($year, $reason));

            return $year->unsetRelations();
        });
    }

    /**
     * @return Period the adjusting period, open for the closing entry
     */
    private function closePeriods(FiscalYear $year): Period
    {
        foreach ($year->periods as $period) {
            if ($period->status === PeriodStatus::Future) {
                throw new InvalidYearEnd("Period [{$period->label()}] has not been opened yet.", ['year' => $year->name, 'period' => $period->label()]);
            }

            if (! $period->is_adjusting && $period->status !== PeriodStatus::Closed) {
                $this->periods->close($period);
            }
        }

        $adjusting = $this->adjustingPeriod($year);

        return $adjusting->status === PeriodStatus::Closed ? $this->periods->reopen($adjusting, "Closing of {$year->name}") : $adjusting;
    }

    private function adjustingPeriod(FiscalYear $year): Period
    {
        return $year->periods()->where('is_adjusting', true)->firstOrFail();
    }

    /**
     * Empties every revenue and expense account, in each of its currencies.
     */
    private function moveProfit(FiscalYear $year): Money
    {
        $base = $this->entity->baseCurrency();
        $profit = Money::zero($base);
        $lines = [];

        $accounts = Account::query()->where('entity_id', $this->entity->id)->whereIn('type', [AccountType::Revenue, AccountType::Expense])->where('is_group', false)->get();

        foreach ($this->holdings->until($year->ends_on, $accounts) as $holding) {
            $amount = Money::ofMinor($holding->totals->net(), $holding->currency);
            $value = Money::ofMinor($holding->totals->baseNet(), $base);
            $profit = $profit->minus($value);

            foreach ($this->sides($amount, $value) as [$side, $amount, $value]) {
                $lines[] = PreparedLine::valued($side, $holding->account, $amount, $value, $year->ends_on, $holding->partyType, $holding->partyId);
            }
        }

        if (! $profit->isZero()) {
            $lines[] = PreparedLine::valued($profit->isPositive() ? Side::Credit : Side::Debit, $this->retainedEarnings(), $profit->abs(), $profit->abs(), $year->ends_on);
        }

        if ($lines !== []) {
            $this->ledger->postPrepared(new PreparedEntry(
                entity: $this->entity,
                journal: $this->journals->get((string) config('accounting.closing.journals.year_end')),
                date: $year->ends_on,
                lines: $lines,
                memo: "Closing of {$year->name}",
                type: EntryType::Closing,
                adjusting: true,
                sourceType: $year->getMorphClass(),
                sourceId: (string) $year->id,
                allowSoftClosed: true,
                allowControlAccounts: true,
            ));
        }

        return $profit;
    }

    /**
     * The lines that take a balance away. Rates can leave an amount on one side
     * and its value on the other, which takes two.
     *
     * @return list<array{Side, Money, Money}>
     */
    private function sides(Money $amount, Money $value): array
    {
        $against = fn (Money $money): Side => $money->isPositive() ? Side::Credit : Side::Debit;

        return match (true) {
            $amount->isZero() && $value->isZero() => [],
            $amount->isZero() => [[$against($value), $amount, $value->abs()]],
            $value->isZero() || $against($amount) === $against($value) => [[$against($amount), $amount->abs(), $value->abs()]],
            default => [
                [$against($amount), $amount->abs(), Money::zero($value->currency)],
                [$against($value), Money::zero($amount->currency), $value->abs()],
            ],
        };
    }

    private function retainedEarnings(): Account
    {
        $account = $this->roles->resolve(AccountRoles::RETAINED_EARNINGS);

        return $account->type === AccountType::Equity ? $account : throw new InvalidYearEnd(
            "Profit goes to an equity account, but the role [retained_earnings] leads to [{$account->code}].",
            ['account' => $account->code],
        );
    }

    /**
     * Read again under the ledger lock.
     */
    private function current(FiscalYear $year): FiscalYear
    {
        if ($year->entity_id !== $this->entity->id) {
            throw new EntityMismatch("The fiscal year does not belong to entity [{$this->entity->code}].", ['entity' => $this->entity->code, 'year' => $year->id]);
        }

        $this->ledger->lockComplete();

        return $this->sequences->lockRow($year);
    }

    /**
     * @return Builder<FiscalYear>
     */
    private function years(): Builder
    {
        return FiscalYear::query()->where('entity_id', $this->entity->id);
    }
}
