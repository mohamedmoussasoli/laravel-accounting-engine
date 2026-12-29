<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Budgeting;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Budgeting\Models\Budget;
use MohamedMoussaSoli\Accounting\Budgeting\Models\BudgetLine;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidBudget;
use MohamedMoussaSoli\Accounting\Ledger\Balances\Activity;
use MohamedMoussaSoli\Accounting\Ledger\ChartOfAccounts;
use MohamedMoussaSoli\Accounting\Ledger\Dimensions;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\DimensionValue;
use MohamedMoussaSoli\Accounting\Ledger\Models\FiscalYear;
use MohamedMoussaSoli\Accounting\Ledger\Models\Period;

/**
 * What one entity plans to spend and to earn, by account, cost center and
 * period. A year can have several budgets, such as the first one and a revised
 * one: each has its own control.
 */
final readonly class Budgets
{
    public function __construct(
        private Entity $entity,
        private ChartOfAccounts $accounts,
        private Dimensions $dimensions,
        private Activity $activity,
        private Sequences $sequences,
        private FeatureManager $features,
        private AuditLog $audit,
    ) {}

    /**
     * @param  string  $name  its own within the year
     * @param  BudgetControl  $control  what happens to an entry that goes over it. Only costs and assets are held back, never revenue
     */
    public function create(FiscalYear $year, string $name, BudgetControl $control = BudgetControl::Report, BudgetScope $scope = BudgetScope::YearToDate): Budget
    {
        $this->features->ensure('budgets');

        if ($year->entity_id !== $this->entity->id) {
            throw new EntityMismatch("The fiscal year does not belong to entity [{$this->entity->code}].", ['entity' => $this->entity->code, 'year' => $year->id]);
        }

        if (trim($name) === '' || mb_strlen($name) > 191) {
            throw new InvalidBudget('A budget needs a name of 1 to 191 characters.');
        }

        try {
            return DB::transaction(function () use ($year, $name, $control, $scope): Budget {
                $this->sequences->lockLedger($this->entity);
                $budget = Budget::query()->create(['entity_id' => $this->entity->id, 'fiscal_year_id' => $year->id, 'name' => $name, 'control' => $control, 'scope' => $scope]);
                $this->audit->record($this->entity->id, 'budget.created', $budget, ['name' => $name, 'control' => $control->value, 'scope' => $scope->value]);

                return $budget;
            });
        } catch (UniqueConstraintViolationException) {
            throw new InvalidBudget("Fiscal year [{$year->name}] already has a budget [{$name}].", ['name' => $name, 'year' => $year->name]);
        }
    }

    /**
     * Plans an account, or replaces its plan.
     *
     * @param  Account|string  $account  an account or its code. A group stands for everything below it
     * @param  Money|array<int, Money>  $amounts  of the year, in equal parts, or by period number. Periods that are left out get nothing
     * @param  array{string, string}|null  $dimension  a dimension code and a value code, for that value and everything below it
     */
    public function set(Budget $budget, Account|string $account, Money|array $amounts, ?array $dimension = null): Budget
    {
        $this->features->ensure('budgets');
        $budget->loadMissing('fiscalYear');
        $account = $this->accounts->resolve($account);
        $value = $this->value($dimension);
        $periods = $this->periods($budget);
        $amounts = $amounts instanceof Money ? $this->spread($amounts, $periods) : $amounts;
        $currency = $this->entity->baseCurrency();

        foreach ($amounts as $number => $amount) {
            if ($periods->firstWhere('number', $number) === null) {
                throw new InvalidBudget("Fiscal year [{$budget->fiscalYear->name}] has no ordinary period [{$number}].", ['period' => $number]);
            }

            if ($amount->isNegative() || ! $amount->currency->is($currency)) {
                throw new InvalidBudget("A budget must be in {$currency->code} and not negative, [{$amount}] given.", ['account' => $account->code]);
            }
        }

        return $this->update($budget, function (Budget $budget) use ($account, $value, $periods, $amounts): void {
            $key = ['budget_id' => $budget->id, 'account_id' => $account->id, 'value_id' => $value?->id];
            BudgetLine::query()->where($key)->delete();
            BudgetLine::query()->insert(array_values($periods->map(
                fn (Period $period): array => $key + ['period_id' => $period->id, 'amount' => ($amounts[$period->number] ?? null)->minor ?? 0],
            )->all()));

            $this->audit->record($this->entity->id, 'budget.line_set', $budget, [
                'account' => $account->code,
                'value' => $value?->code,
                'total' => (string) array_reduce($amounts, fn (Money $sum, Money $amount): Money => $sum->plus($amount), Money::zero($this->entity->baseCurrency())),
            ]);
        });
    }

    /**
     * Takes an account out of the budget, so that nothing holds it back.
     *
     * @param  array{string, string}|null  $dimension  a dimension code and a value code
     */
    public function remove(Budget $budget, Account|string $account, ?array $dimension = null): Budget
    {
        $account = $this->accounts->resolve($account);
        $value = $this->value($dimension);

        return $this->update($budget, function (Budget $budget) use ($account, $value): void {
            BudgetLine::query()->where(['budget_id' => $budget->id, 'account_id' => $account->id, 'value_id' => $value?->id])->delete();
            $this->audit->record($this->entity->id, 'budget.line_removed', $budget, ['account' => $account->code, 'value' => $value?->code]);
        });
    }

    public function control(Budget $budget, BudgetControl $control, ?BudgetScope $scope = null): Budget
    {
        $this->features->ensure('budgets');

        return $this->update($budget, function (Budget $budget) use ($control, $scope): void {
            $budget->update(['control' => $control, 'scope' => $scope ?? $budget->scope]);
            $this->audit->record($this->entity->id, 'budget.control_changed', $budget, ['control' => $control->value, 'scope' => $budget->scope->value]);
        });
    }

    public function delete(Budget $budget): void
    {
        $this->update($budget, function (Budget $budget): void {
            $budget->lines()->delete();
            $budget->delete();
            $this->audit->record($this->entity->id, 'budget.deleted', $budget, ['name' => $budget->name]);
        });
    }

    /**
     * Compares whole periods: the ones that the two days fall in, and those in between.
     *
     * @param  DateTimeInterface|string|null  $from  null for the first period of the year
     * @param  DateTimeInterface|string|null  $to  null for the last period of the year
     */
    public function compare(Budget $budget, DateTimeInterface|string|null $from = null, DateTimeInterface|string|null $to = null): BudgetReport
    {
        $this->assertOwn($budget);
        $budget->loadMissing('fiscalYear');
        $from = $from === null ? $budget->fiscalYear->starts_on : LedgerDate::parse($from);
        $to = $to === null ? $budget->fiscalYear->ends_on : LedgerDate::parse($to);
        $periods = $this->periods($budget)->filter(fn (Period $period): bool => $period->ends_on->greaterThanOrEqualTo($from) && $period->starts_on->lessThanOrEqualTo($to));
        [$first, $last] = [$periods->first(), $periods->last()];

        if ($first === null || $last === null) {
            throw new InvalidBudget("Fiscal year [{$budget->fiscalYear->name}] has no period between {$from->format('Y-m-d')} and {$to->format('Y-m-d')}.", ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')]);
        }

        $currency = $this->entity->baseCurrency();
        $lines = $budget->lines()->with(['account', 'value'])->whereIn('period_id', $periods->modelKeys())->get();
        $rows = [];

        foreach ($lines->groupBy(fn (BudgetLine $line): string => "{$line->account_id}:{$line->value_id}") as $line) {
            [$account, $value] = [$line->firstOrFail()->account, $line->firstOrFail()->value];
            $activity = $this->activity->byDay($first->starts_on, $last->ends_on, $this->accounts->branch($account), $value === null ? null : $this->dimensions->branch($value));
            $actual = array_reduce($activity, fn (Money $sum, Money $net): Money => $sum->plus($net), Money::zero($currency));

            $rows[] = new BudgetRow($account, $value, Money::ofMinor((int) $line->sum('amount'), $currency), $account->normal_side === Side::Debit ? $actual : $actual->negated());
        }

        usort($rows, fn (BudgetRow $a, BudgetRow $b): int => [$a->account->code, $a->value?->code] <=> [$b->account->code, $b->value?->code]);

        return new BudgetReport($budget, $currency, $first->starts_on, $last->ends_on, $rows);
    }

    /**
     * @return Builder<Budget>
     */
    public function query(): Builder
    {
        return Budget::query()->where('entity_id', $this->entity->id);
    }

    /**
     * @param  Collection<int, Period>  $periods
     * @return array<int, Money> by period number
     */
    private function spread(Money $amount, Collection $periods): array
    {
        return array_combine($periods->pluck('number')->all(), $amount->split($periods->count()));
    }

    /**
     * The adjusting period belongs to the last one.
     *
     * @return Collection<int, Period>
     */
    private function periods(Budget $budget): Collection
    {
        return Period::query()->where('fiscal_year_id', $budget->fiscal_year_id)->where('is_adjusting', false)->orderBy('number')->get();
    }

    /**
     * @param  array{string, string}|null  $dimension
     */
    private function value(?array $dimension): ?DimensionValue
    {
        return $dimension === null ? null : $this->dimensions->value(...$dimension);
    }

    /**
     * Posting takes the same lock, so it sees either the old plan or the new one.
     *
     * @param  callable(Budget): void  $change
     */
    private function update(Budget $budget, callable $change): Budget
    {
        $this->assertOwn($budget);

        return DB::transaction(function () use ($budget, $change): Budget {
            $this->sequences->lockLedger($this->entity);
            $budget = $this->sequences->lockRow($budget);
            $change($budget);

            return $budget;
        });
    }

    private function assertOwn(Budget $budget): void
    {
        if ($budget->entity_id !== $this->entity->id) {
            throw new EntityMismatch("The budget does not belong to entity [{$this->entity->code}].", ['entity' => $this->entity->code, 'budget' => $budget->id]);
        }
    }
}
