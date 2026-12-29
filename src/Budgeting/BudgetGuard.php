<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Budgeting;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use MohamedMoussaSoli\Accounting\Budgeting\Events\BudgetOverrun;
use MohamedMoussaSoli\Accounting\Budgeting\Models\Budget;
use MohamedMoussaSoli\Accounting\Budgeting\Models\BudgetLine;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Exceptions\BudgetExceeded;
use MohamedMoussaSoli\Accounting\Exceptions\OutdatedRecord;
use MohamedMoussaSoli\Accounting\Ledger\Balances\Activity;
use MohamedMoussaSoli\Accounting\Ledger\ChartOfAccounts;
use MohamedMoussaSoli\Accounting\Ledger\Dimensions;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\DimensionValue;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Ledger\Models\LineDimension;
use MohamedMoussaSoli\Accounting\Ledger\Models\Period;

/**
 * Looks at every entry that adds to something with a budget.
 *
 * Reversals always pass, and so does what the engine works out itself, such as
 * a revaluation: stopping those would only make the books wrong.
 */
final readonly class BudgetGuard
{
    public function __construct(
        private Entity $entity,
        private ChartOfAccounts $accounts,
        private Dimensions $dimensions,
        private Activity $activity,
        private FeatureManager $features,
        private AuditLog $audit,
    ) {}

    public function check(JournalEntry $entry): void
    {
        if ($entry->type !== EntryType::Standard) {
            return;
        }

        $budgets = Budget::query()
            ->with('fiscalYear')
            ->where('entity_id', $this->entity->id)
            ->where('fiscal_year_id', $entry->period?->fiscal_year_id)
            ->where('control', '!=', BudgetControl::Report)
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        if ($budgets->isEmpty() || ! $this->features->enabled('budgets')) {
            return;
        }

        foreach ($this->plans($budgets, $entry) as $plan) {
            $first = $plan->firstOrFail();
            $budget = $budgets->firstOrFail('id', $first->budget_id);

            if ($budget->control === BudgetControl::Block) {
                $this->assertComplete($entry);
            }

            $overrun = $this->overrun($budget, $first->account, $first->value, $plan, $entry);

            if ($overrun !== null) {
                $this->report($overrun);
            }
        }
    }

    /**
     * The lines of the budgets that this entry uses up, by budget, account and value.
     *
     * @param  Collection<int, Budget>  $budgets
     * @return BaseCollection<string, Collection<int, BudgetLine>>
     */
    private function plans(Collection $budgets, JournalEntry $entry): BaseCollection
    {
        $lines = $entry->lines()->with('dimensions')->get();
        $accounts = $this->chains(Account::query(), $lines->pluck('account_id')->unique()->all());
        $values = $this->chains(DimensionValue::query(), $lines->flatMap(fn (JournalLine $line) => $line->dimensions->pluck('value_id'))->unique()->all());

        return BudgetLine::query()
            ->with(['account', 'value'])
            ->whereIn('budget_id', $budgets->modelKeys())
            ->whereIn('account_id', array_unique(array_merge(...array_values($accounts))))
            ->where(fn (Builder $query) => $query->whereNull('value_id')->orWhereIn('value_id', array_unique(array_merge([], ...array_values($values)))))
            ->orderBy('id')
            ->get()
            ->groupBy(fn (BudgetLine $line): string => "{$line->budget_id}:{$line->account_id}:{$line->value_id}")
            ->filter(function (Collection $plan) use ($lines, $accounts, $values): bool {
                $first = $plan->firstOrFail();

                return in_array($first->account->type, [AccountType::Asset, AccountType::Expense], true)
                    && $lines
                        ->filter(fn (JournalLine $line): bool => in_array($first->account_id, $accounts[$line->account_id], true))
                        ->sum(fn (JournalLine $line): int => $this->added($line, $first->value_id, $values)) > 0;
            });
    }

    /**
     * What a line adds to an account, or to one value of it.
     *
     * @param  array<int, list<int>>  $values
     */
    private function added(JournalLine $line, ?int $valueId, array $values): int
    {
        $amount = $valueId === null
            ? $line->base_debit + $line->base_credit
            : (int) $line->dimensions->filter(fn (LineDimension $share): bool => in_array($valueId, $values[$share->value_id], true))->sum('base_amount');

        return $line->base_credit > 0 ? -$amount : $amount;
    }

    /**
     * @param  Collection<int, BudgetLine>  $plan
     */
    private function overrun(Budget $budget, Account $account, ?DimensionValue $value, Collection $plan, JournalEntry $entry): ?BudgetOverrun
    {
        $year = $budget->fiscalYear;
        $periods = Period::query()->where('fiscal_year_id', $year->id)->where('is_adjusting', false)->orderBy('number')->get();
        $activity = $this->activity->byDay($year->starts_on, $year->ends_on, $this->accounts->branch($account), $value === null ? null : $this->dimensions->branch($value));

        foreach ($this->windows($budget->scope, $periods, $entry->entry_date) as $window) {
            [$from, $to] = [$window->firstOrFail()->starts_on, $window->last()->ends_on ?? $entry->entry_date];
            $currency = $this->entity->baseCurrency();
            $planned = Money::ofMinor((int) $plan->whereIn('period_id', $window->modelKeys())->sum('amount'), $currency);
            $actual = Money::zero($currency);

            foreach ($activity as $day => $net) {
                if ($day >= $from->format('Y-m-d') && $day <= $to->format('Y-m-d')) {
                    $actual = $actual->plus($net);
                }
            }

            if ($actual->compareTo($planned) > 0) {
                return new BudgetOverrun($budget, $account, $value, $to, $planned, $actual, $entry);
            }
        }

        return null;
    }

    /**
     * The periods that share an amount. What is spent in March is also spent by
     * the end of April, so an earlier day can break a later month.
     *
     * @param  Collection<int, Period>  $periods
     * @return list<Collection<int, Period>>
     */
    private function windows(BudgetScope $scope, Collection $periods, CarbonImmutable $day): array
    {
        return match ($scope) {
            BudgetScope::Year => [$periods],
            BudgetScope::Period => [$periods->filter(fn (Period $period): bool => $day->betweenIncluded($period->starts_on, $period->ends_on))],
            BudgetScope::YearToDate => array_values($periods
                ->filter(fn (Period $period): bool => $period->ends_on->greaterThanOrEqualTo($day))
                ->map(fn (Period $last): Collection => $periods->filter(fn (Period $period): bool => $period->number <= $last->number))
                ->all()),
        };
    }

    private function report(BudgetOverrun $overrun): void
    {
        $where = $overrun->value === null ? "[{$overrun->account->code}]" : "[{$overrun->account->code}] of [{$overrun->value->code}]";
        $context = [
            'budget' => $overrun->budget->name,
            'account' => $overrun->account->code,
            'value' => $overrun->value?->code,
            'until' => $overrun->until->format('Y-m-d'),
            'planned' => (string) $overrun->planned,
            'actual' => (string) $overrun->actual,
        ];

        if ($overrun->budget->control === BudgetControl::Block) {
            throw new BudgetExceeded("{$where} would reach {$overrun->actual} by {$context['until']}, but the budget [{$overrun->budget->name}] only has {$overrun->planned}.", $context);
        }

        $this->audit->record($this->entity->id, 'budget.overrun', $overrun->entry, $context);
        event($overrun);
    }

    /**
     * The host may have started its transaction before the last entries were
     * posted. Then their amounts are missing here.
     */
    private function assertComplete(JournalEntry $entry): void
    {
        $previous = (int) $entry->posting_order - 1;

        if ($previous > 0 && JournalEntry::query()->where('entity_id', $this->entity->id)->where('posting_order', $previous)->doesntExist()) {
            throw new OutdatedRecord('Somebody else posted to the ledger in the meantime. Try again.', ['entity' => $this->entity->code]);
        }
    }

    /**
     * Every row with the ids of the groups it is in, itself first.
     *
     * @param  Builder<covariant Account|DimensionValue>  $query
     * @param  array<int, int>  $ids
     * @return array<int, list<int>> by id
     */
    private function chains(Builder $query, array $ids): array
    {
        $parents = [];

        for ($wanted = $ids; $wanted !== [];) {
            $found = (clone $query)->whereIn('id', $wanted)->pluck('parent_id', 'id')->all();
            $parents += $found;
            $wanted = array_diff(array_unique(array_filter($found)), array_keys($parents));
        }

        $chains = [];

        foreach ($ids as $id) {
            for ($current = $id; $current !== null; $current = $parents[$current]) {
                $chains[$id][] = $current;
            }
        }

        return $chains;
    }
}
