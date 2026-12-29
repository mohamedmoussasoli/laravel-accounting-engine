<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Consolidation;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\ChartOfAccounts;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Reporting\BalanceSheet;
use MohamedMoussaSoli\Accounting\Reporting\IncomeStatement;
use MohamedMoussaSoli\Accounting\Reporting\IncomeStatementLayout;
use MohamedMoussaSoli\Accounting\Reporting\StatementRow;
use MohamedMoussaSoli\Accounting\Reporting\StatementSection;

/**
 * Adds the parts of a group up and takes out what they have with each other.
 */
final readonly class GroupStatements
{
    public function __construct(
        private Entity $parent,
        private ChartOfAccounts $accounts,
        private AccountRoles $roles,
        private CarbonImmutable $from,
        private CarbonImmutable $to,
    ) {}

    /**
     * @param  list<GroupPart>  $parts
     */
    public function of(array $parts): ConsolidatedReport
    {
        $currency = $this->parent->baseCurrency();
        $zero = Money::zero($currency);
        $sums = [];
        $othersProfit = $zero;

        foreach ($parts as $part) {
            $othersProfit = $othersProfit->plus($part->othersProfit);

            foreach ($part->amounts as $id => $amount) {
                $sums[$id] = ($sums[$id] ?? $zero)->plus($amount);
            }
        }

        [$eliminated, $unmatched] = $this->eliminations($sums);
        $rows = $totals = [];

        foreach ($this->accounts->tree() as ['account' => $account]) {
            if (array_filter($parts, fn (GroupPart $part): bool => ! ($part->amounts[$account->id] ?? $zero)->isZero()) !== []) {
                $amounts = [];

                foreach ($parts as $part) {
                    $amounts[$part->entity->code] = $part->amounts[$account->id] ?? $zero;
                }

                $taken = $eliminated[$account->id] ?? $zero;
                $totals[$account->id] = $sums[$account->id]->plus($taken);
                $rows[] = new ConsolidatedRow($account, $amounts, $taken, $totals[$account->id]);
            }
        }

        $income = $this->incomeStatement($totals);

        return new ConsolidatedReport($currency, $this->from, $this->to, $rows, $income, $this->balanceSheet($totals, $income->netProfit, $othersProfit), $othersProfit, $unmatched);
    }

    /**
     * @param  array<int, Money>  $sums
     * @return array{array<int, Money>, array<string, Money>} what to add to each account, and what the two sides disagree on
     */
    private function eliminations(array $sums): array
    {
        $zero = Money::zero($this->parent->baseCurrency());
        $known = $this->roles->all();
        $eliminated = $unmatched = [];

        foreach (config('accounting.consolidation.intercompany') as [$debit, $credit]) {
            $sides = [];

            foreach ([$debit, $credit] as $side => $role) {
                $sides[$side] = [];

                foreach (isset($known[$role]) ? $this->roles->accounts($role) : [] as $id) {
                    $amount = $side === 0 ? $sums[$id] ?? $zero : ($sums[$id] ?? $zero)->negated();

                    if ($amount->isPositive()) {
                        $sides[$side][$id] = $amount;
                    }
                }
            }

            $totals = array_map(fn (array $amounts): Money => array_reduce($amounts, fn (Money $sum, Money $amount): Money => $sum->plus($amount), $zero), $sides);
            $agreed = $totals[0]->compareTo($totals[1]) < 0 ? $totals[0] : $totals[1];

            foreach ($sides as $side => $amounts) {
                $left = $agreed;

                foreach ($amounts as $id => $amount) {
                    $taken = $amount->compareTo($left) < 0 ? $amount : $left;
                    $eliminated[$id] = $side === 0 ? $taken->negated() : $taken;
                    $left = $left->minus($taken);
                }
            }

            if (! $totals[0]->equals($totals[1])) {
                $unmatched["{$debit}/{$credit}"] = $totals[0]->minus($totals[1]);
            }
        }

        return [$eliminated, $unmatched];
    }

    /**
     * @param  array<int, Money>  $totals
     */
    private function incomeStatement(array $totals): IncomeStatement
    {
        $currency = $this->parent->baseCurrency();
        $tree = $this->accounts->tree();
        $amounts = [];
        $profit = Money::zero($currency);

        foreach ($tree as ['account' => $account]) {
            if (isset($totals[$account->id]) && $account->type->isProfitOrLoss()) {
                $amounts[$account->id] = $totals[$account->id]->negated();
                $profit = $profit->plus($amounts[$account->id]);
            }
        }

        $sections = (new IncomeStatementLayout(config('accounting.reports.income_statement')))->apply($tree, $amounts, $currency);

        return new IncomeStatement($currency, $this->from, $this->to, $sections, $profit);
    }

    /**
     * @param  array<int, Money>  $totals
     */
    private function balanceSheet(array $totals, Money $profit, Money $othersProfit): BalanceSheet
    {
        $currency = $this->parent->baseCurrency();
        $zero = Money::zero($currency);
        $tree = $this->accounts->tree();

        if (! $othersProfit->isZero()) {
            $others = $this->roles->resolve(AccountRoles::NON_CONTROLLING)->id;
            $totals[$others] = ($totals[$others] ?? $zero)->minus($othersProfit);
        }

        /** @var array<string, Money> $sums */
        $sums = array_fill_keys(['asset', 'liability', 'equity'], $zero);

        // Children come after their parent, so every group is complete before it is added to its own.
        foreach (array_reverse($tree) as ['account' => $account]) {
            if (isset($totals[$account->id]) && $account->parent_id !== null) {
                $totals[$account->parent_id] = ($totals[$account->parent_id] ?? $zero)->plus($totals[$account->id]);
            }
        }

        $rows = [];

        foreach ($tree as ['account' => $account, 'level' => $level]) {
            $amount = $totals[$account->id] ?? $zero;

            if (! $account->type->isProfitOrLoss() && ! $amount->isZero()) {
                $amount = $account->type === AccountType::Asset ? $amount : $amount->negated();
                $rows[$account->type->value][] = new StatementRow($account, $amount, $level);
                $sums[$account->type->value] = $account->is_group ? $sums[$account->type->value] : $sums[$account->type->value]->plus($amount);
            }
        }

        $section = fn (string $key, string $en, string $ar): StatementSection => new StatementSection($key, ['en' => $en, 'ar' => $ar], $sums[$key], $rows[$key] ?? []);

        return new BalanceSheet(
            $currency,
            $this->to,
            $section('asset', 'Assets', 'الأصول'),
            $section('liability', 'Liabilities', 'الالتزامات'),
            $section('equity', 'Equity', 'حقوق الملكية'),
            $zero,
            $profit->minus($othersProfit),
        );
    }
}
