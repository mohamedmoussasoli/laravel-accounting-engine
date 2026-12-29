<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\LazyCollection;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDate;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Balances\Activity;
use MohamedMoussaSoli\Accounting\Ledger\Balances\LedgerTotals;
use MohamedMoussaSoli\Accounting\Ledger\Balances\Totals;
use MohamedMoussaSoli\Accounting\Ledger\ChartOfAccounts;
use MohamedMoussaSoli\Accounting\Ledger\Dimensions;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryStatus;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\Dimension;
use MohamedMoussaSoli\Accounting\Ledger\Models\FiscalYear;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Ledger\Models\LineDimension;

/**
 * The reports of one entity.
 */
final readonly class Reports
{
    public function __construct(private Entity $entity, private ChartOfAccounts $accounts, private LedgerTotals $totals, private Dimensions $dimensions, private AccountRoles $roles) {}

    /**
     * @param  DateTimeInterface|string|null  $from  null starts at the first entry
     * @param  bool  $withZero  keep accounts that have no balance and no movement
     * @param  bool  $includeClosing  false shows the revenue and expenses of closed years as they were before closing
     */
    public function trialBalance(
        DateTimeInterface|string|null $from,
        DateTimeInterface|string $to,
        bool $includeAdjusting = true,
        bool $withZero = false,
        bool $includeClosing = true,
    ): TrialBalance {
        [$from, $to] = $this->range($from, $to);

        $before = $from === null ? [] : $this->baseTotals($this->totals->until($from->subDay(), null, $includeAdjusting));
        $until = $this->baseTotals($this->totals->until($to, null, $includeAdjusting));

        // Closing entries are adjusting ones, so they may be left out already.
        if ($includeAdjusting && ! $includeClosing) {
            foreach ($this->baseTotals($this->totals->closings($from, $to)) as $accountId => $totals) {
                $until[$accountId] = $until[$accountId]->minus($totals);
            }
        }

        $tree = $this->accounts->tree();
        $openings = $movements = [];

        // Children come after their parent, so walking backwards has every
        // group complete before it is added to its own parent.
        foreach (array_reverse($tree) as ['account' => $account]) {
            $opening = ($before[$account->id] ?? Totals::zero());
            $movement = ($until[$account->id] ?? Totals::zero())->minus($opening);

            $openings[$account->id] = $opening->plus($openings[$account->id] ?? Totals::zero());
            $movements[$account->id] = $movement->plus($movements[$account->id] ?? Totals::zero());

            if ($account->parent_id !== null) {
                $openings[$account->parent_id] = $openings[$account->id]->plus($openings[$account->parent_id] ?? Totals::zero());
                $movements[$account->parent_id] = $movements[$account->id]->plus($movements[$account->parent_id] ?? Totals::zero());
            }
        }

        $currency = $this->entity->baseCurrency();
        $rows = [];

        foreach ($tree as ['account' => $account, 'level' => $level]) {
            $opening = $openings[$account->id];
            $movement = $movements[$account->id];

            $row = new TrialBalanceRow(
                $account,
                $level,
                Money::ofMinor($opening->baseNet(), $currency),
                Money::ofMinor($movement->baseDebit, $currency),
                Money::ofMinor($movement->baseCredit, $currency),
                Money::ofMinor($opening->plus($movement)->baseNet(), $currency),
            );

            if ($withZero || ! $row->isZero()) {
                $rows[] = $row;
            }
        }

        return new TrialBalance($currency, $from, $to, $rows);
    }

    /**
     * @param  array{string, string}|null  $dimension  a dimension code and a value code: only what was posted to that value, or below it
     */
    public function incomeStatement(
        DateTimeInterface|string|null $from,
        DateTimeInterface|string $to,
        ?array $dimension = null,
        bool $includeAdjusting = true,
    ): IncomeStatement {
        [$from, $to] = $this->range($from, $to);
        $currency = $this->entity->baseCurrency();
        $amounts = [];

        if ($dimension === null) {
            foreach ($this->trialBalance($from, $to, $includeAdjusting, includeClosing: false)->rows as $row) {
                if ($row->account->type->isProfitOrLoss() && ! $row->account->is_group) {
                    $amounts[$row->account->id] = $row->credit->minus($row->debit);
                }
            }
        } else {
            $values = $this->dimensions->branch($this->dimensions->value(...$dimension));

            foreach ($this->shares($from, $to, $includeAdjusting)->whereIn('value_id', $values)->groupBy('account_id')->addSelect('account_id')->get() as $row) {
                $amounts[(int) $row->account_id] = Money::ofMinor((string) $row->net, $currency);
            }
        }

        $sections = (new IncomeStatementLayout(config('accounting.reports.income_statement')))->apply($this->accounts->tree(), $amounts, $currency);
        $profit = array_reduce($amounts, fn (Money $sum, Money $amount): Money => $sum->plus($amount), Money::zero($currency));

        return new IncomeStatement($currency, $from, $to, $sections, $profit, $dimension);
    }

    public function balanceSheet(DateTimeInterface|string $asOf, bool $includeAdjusting = true): BalanceSheet
    {
        $asOf = LedgerDate::parse($asOf);
        $currency = $this->entity->baseCurrency();

        $yearStart = FiscalYear::query()
            ->where('entity_id', $this->entity->id)
            ->where('starts_on', '<=', $asOf->format('Y-m-d'))
            ->orderByDesc('starts_on')
            ->first()?->starts_on;

        $rows = [];
        /** @var array<string, Money> $totals */
        $totals = array_fill_keys(['asset', 'liability', 'equity', 'prior', 'current'], Money::zero($currency));

        foreach ($this->trialBalance($yearStart, $asOf, $includeAdjusting)->rows as $row) {
            $type = $row->account->type;
            $amount = $type === AccountType::Asset ? $row->closing : $row->closing->negated();

            if (! $type->isProfitOrLoss() && ! $amount->isZero()) {
                $rows[$type->value][] = new StatementRow($row->account, $amount, $row->level);
            }

            if ($row->account->is_group) {
                continue;
            }

            if ($type->isProfitOrLoss()) {
                $totals['prior'] = $totals['prior']->minus($row->opening);
                $totals['current'] = $totals['current']->plus($row->credit)->minus($row->debit);
            } else {
                $totals[$type->value] = $totals[$type->value]->plus($amount);
            }
        }

        $section = fn (string $key, string $en, string $ar): StatementSection => new StatementSection($key, ['en' => $en, 'ar' => $ar], $totals[$key], $rows[$key] ?? []);

        return new BalanceSheet(
            $currency,
            $asOf,
            $section('asset', 'Assets', 'الأصول'),
            $section('liability', 'Liabilities', 'الالتزامات'),
            $section('equity', 'Equity', 'حقوق الملكية'),
            $totals['prior'],
            $totals['current'],
        );
    }

    /**
     * Where the money came from and went to, starting from the profit. The
     * exchange differences of foreign money that nobody touched are apart. A
     * difference that was realised on paying a loan counts as operating.
     */
    public function cashFlow(DateTimeInterface|string $from, DateTimeInterface|string $to): CashFlow
    {
        return (new CashFlowReporter($this->entity, $this->accounts, $this->roles, $this->totals))->between(...$this->days($from, $to));
    }

    /**
     * What profit and owners did to every equity account.
     */
    public function changesInEquity(DateTimeInterface|string $from, DateTimeInterface|string $to): ChangesInEquity
    {
        [$from, $to] = $this->days($from, $to);
        $opening = $this->balanceSheet($from->subDay());
        $closing = $this->balanceSheet($to);
        $retained = $this->roles->resolve(AccountRoles::RETAINED_EARNINGS)->id;
        $zero = Money::zero($this->entity->baseCurrency());
        $amounts = [];

        foreach (['opening' => $opening, 'closing' => $closing] as $when => $sheet) {
            foreach ($sheet->equity->rows as $row) {
                $amounts[$row->account->id][$when] = $row->amount;
            }

            // Profit that is not closed yet will go there.
            $amounts[$retained][$when] = ($amounts[$retained][$when] ?? $zero)->plus($sheet->priorEarnings)->plus($sheet->currentEarnings);
        }

        $profit = $this->incomeStatement($from, $to)->netProfit;
        $rows = [];

        foreach ($this->accounts->tree() as ['account' => $account]) {
            if (isset($amounts[$account->id]) && ! $account->is_group) {
                $rows[] = new ChangesInEquityRow($account, $amounts[$account->id]['opening'] ?? $zero, $account->id === $retained ? $profit : $zero, $amounts[$account->id]['closing'] ?? $zero);
            }
        }

        return new ChangesInEquity($this->entity->baseCurrency(), $from, $to, array_values(array_filter($rows, fn (ChangesInEquityRow $row): bool => ! $row->isZero())));
    }

    /**
     * What exchange rates earned and cost, currency by currency.
     */
    public function exchangeDifferences(DateTimeInterface|string $from, DateTimeInterface|string $to): ExchangeDifferences
    {
        [$from, $to] = $this->days($from, $to);
        $known = $this->roles->all();
        $kinds = [];

        foreach (ExchangeDifferences::ROLES as $role => $kind) {
            foreach (isset($known[$role]) ? $this->roles->accounts($role) : [] as $id) {
                $kinds[$id] = $kind;
            }
        }

        $activity = (new Activity($this->entity))->ofEntries($from, $to, array_keys($kinds));

        return ExchangeDifferences::of($this->entity->baseCurrency(), $from, $to, $kinds, $activity);
    }

    /**
     * Compares the values of one dimension, for example the cost centers.
     */
    public function dimensionSummary(
        Dimension|string $dimension,
        DateTimeInterface|string|null $from,
        DateTimeInterface|string $to,
        bool $includeAdjusting = true,
    ): DimensionSummary {
        [$from, $to] = $this->range($from, $to);
        $dimension = $this->dimensions->resolve($dimension);
        $currency = $this->entity->baseCurrency();
        $zero = Money::zero($currency);
        $accounts = (new Account)->getTable();
        $sums = [];

        $shares = $this->shares($from, $to, $includeAdjusting)
            ->where('dimension_id', $dimension->id)
            ->groupBy('value_id', "{$accounts}.type")
            ->addSelect('value_id', "{$accounts}.type")
            ->get();

        foreach ($shares as $row) {
            $sums[(int) $row->value_id][$row->type] = Money::ofMinor((string) $row->net, $currency);
        }

        $tree = $this->dimensions->tree($dimension);
        $assigned = ['revenue' => $zero, 'expense' => $zero];

        foreach (array_reverse($tree) as ['value' => $value]) {
            foreach (['revenue', 'expense'] as $type) {
                $own = $sums[$value->id][$type] ?? $zero;
                $sums[$value->id][$type] = $own;

                if ($value->parent_id === null) {
                    $assigned[$type] = $assigned[$type]->plus($own);
                } else {
                    $sums[$value->parent_id][$type] = ($sums[$value->parent_id][$type] ?? $zero)->plus($own);
                }
            }
        }

        $rows = array_map(
            fn (array $node): DimensionSummaryRow => new DimensionSummaryRow($node['value'], $sums[$node['value']->id]['revenue'], $sums[$node['value']->id]['expense']->negated(), $node['level']),
            $tree,
        );

        /** @var array<string, Money> $total */
        $total = ['revenue' => $zero, 'expense' => $zero];

        foreach ($this->trialBalance($from, $to, $includeAdjusting, includeClosing: false)->rows as $row) {
            if ($row->account->type->isProfitOrLoss() && ! $row->account->is_group) {
                $total[$row->account->type->value] = $total[$row->account->type->value]->plus($row->credit)->minus($row->debit);
            }
        }

        return new DimensionSummary(
            $dimension,
            $currency,
            $from,
            $to,
            array_values(array_filter($rows, fn (DimensionSummaryRow $row): bool => ! $row->isZero())),
            new DimensionSummaryRow(null, $total['revenue']->minus($assigned['revenue']), $total['expense']->minus($assigned['expense'])->negated()),
            new DimensionSummaryRow(null, $total['revenue'], $total['expense']->negated()),
        );
    }

    /**
     * What dimension values got from revenue and expense lines, as credits
     * minus debits. Every share of a value is on the side of its line.
     */
    private function shares(?CarbonImmutable $from, CarbonImmutable $to, bool $includeAdjusting): QueryBuilder
    {
        $shares = (new LineDimension)->getTable();
        $lines = (new JournalLine)->getTable();
        $entries = (new JournalEntry)->getTable();
        $accounts = (new Account)->getTable();

        return LineDimension::query()->toBase()
            ->join($lines, "{$lines}.id", '=', "{$shares}.line_id")
            ->join($entries, "{$entries}.id", '=', "{$lines}.entry_id")
            ->join($accounts, "{$accounts}.id", '=', "{$lines}.account_id")
            ->where("{$entries}.entity_id", $this->entity->id)
            ->where("{$entries}.status", EntryStatus::Posted->value)
            ->where("{$entries}.entry_date", '<=', $to->format('Y-m-d'))
            ->whereIn("{$accounts}.type", [AccountType::Revenue->value, AccountType::Expense->value])
            ->when($from, fn (QueryBuilder $query) => $query->where("{$entries}.entry_date", '>=', $from?->format('Y-m-d')))
            ->when(! $includeAdjusting, fn (QueryBuilder $query) => $query->where("{$entries}.is_adjusting", false))
            ->selectRaw('SUM(CASE WHEN credit > 0 OR base_credit > 0 THEN base_amount ELSE -base_amount END) as net');
    }

    /**
     * In the base currency, or in one foreign currency when it is given: then
     * only the movements in that currency are listed.
     */
    public function generalLedger(
        Account|string $account,
        DateTimeInterface|string|null $from,
        DateTimeInterface|string $to,
        Currency|string|null $currency = null,
        bool $includeAdjusting = true,
    ): GeneralLedger {
        [$from, $to] = $this->range($from, $to);

        $account = $this->accounts->resolve($account);
        $accountIds = $this->accounts->branch($account);
        $currency = $currency === null ? null : Currency::of($currency);
        $shown = $currency ?? $this->entity->baseCurrency();

        $net = function (?CarbonImmutable $until) use ($accountIds, $includeAdjusting, $currency, $account): BigInteger {
            $sum = BigInteger::zero();

            foreach ($this->totals->until($until, $accountIds, $includeAdjusting) as $byCurrency) {
                foreach ($byCurrency as $code => $totals) {
                    if ($currency === null || $currency->code === $code) {
                        $sum = $sum->plus($currency === null ? $totals->baseNet() : $totals->net());
                    }
                }
            }

            return $account->normal_side === Side::Debit ? $sum : $sum->negated();
        };

        $opening = $from === null ? Money::zero($shown) : Money::ofMinor($net($from->subDay()), $shown);

        $query = $this->lines($accountIds, $from, $to, $currency, $includeAdjusting);
        $isForeign = $currency !== null;
        $isDebitNormal = $account->normal_side === Side::Debit;

        /** @var LazyCollection<int, GeneralLedgerLine> $lines */
        $lines = LazyCollection::make(function () use ($query, $opening, $shown, $isForeign, $isDebitNormal) {
            $balance = $opening;

            foreach ($query->clone()->lazy() as $line) {
                $debit = Money::ofMinor($isForeign ? $line->debit : $line->base_debit, $shown);
                $credit = Money::ofMinor($isForeign ? $line->credit : $line->base_credit, $shown);
                $balance = $isDebitNormal ? $balance->plus($debit)->minus($credit) : $balance->plus($credit)->minus($debit);

                yield new GeneralLedgerLine($line, $debit, $credit, $balance);
            }
        });

        return new GeneralLedger($account, $from, $to, $opening, Money::ofMinor($net($to), $shown), $lines);
    }

    /**
     * @param  list<int>  $accountIds
     * @return Builder<JournalLine>
     */
    private function lines(array $accountIds, ?CarbonImmutable $from, CarbonImmutable $to, ?Currency $currency, bool $includeAdjusting): Builder
    {
        $lines = (new JournalLine)->getTable();
        $entries = (new JournalEntry)->getTable();

        return JournalLine::query()
            ->with(['entry', 'account'])
            ->select("{$lines}.*")
            ->join($entries, "{$entries}.id", '=', "{$lines}.entry_id")
            ->whereIn("{$lines}.account_id", $accountIds)
            ->where("{$entries}.status", EntryStatus::Posted)
            ->where("{$entries}.entry_date", '<=', $to->format('Y-m-d'))
            ->when($from, fn (Builder $query) => $query->where("{$entries}.entry_date", '>=', $from?->format('Y-m-d')))
            ->when($currency, fn (Builder $query) => $query->where("{$lines}.currency", $currency?->code))
            ->when(! $includeAdjusting, fn (Builder $query) => $query->where("{$entries}.is_adjusting", false))
            ->orderBy("{$entries}.entry_date")
            ->orderBy("{$entries}.posting_order")
            ->orderBy("{$lines}.line_no");
    }

    /**
     * @return array{CarbonImmutable|null, CarbonImmutable}
     */
    private function range(DateTimeInterface|string|null $from, DateTimeInterface|string $to): array
    {
        $from = $from === null ? null : LedgerDate::parse($from);
        $to = LedgerDate::parse($to);

        if ($from !== null && $from->isAfter($to)) {
            throw new InvalidDate('A report cannot start after it ends.', ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')]);
        }

        return [$from, $to];
    }

    /**
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function days(DateTimeInterface|string $from, DateTimeInterface|string $to): array
    {
        $from = LedgerDate::parse($from);
        $this->range($from, $to);

        return [$from, LedgerDate::parse($to)];
    }

    /**
     * Adds up the currencies of each account, which only makes sense for the
     * base amounts.
     *
     * @param  array<int, array<string, Totals>>  $totals
     * @return array<int, Totals>
     */
    private function baseTotals(array $totals): array
    {
        return array_map(
            fn (array $currencies): Totals => array_reduce($currencies, fn (Totals $sum, Totals $next): Totals => $sum->plus($next), Totals::zero()),
            $totals,
        );
    }
}
