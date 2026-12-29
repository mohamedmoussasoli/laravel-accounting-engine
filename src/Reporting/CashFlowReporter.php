<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Balances\Activity;
use MohamedMoussaSoli\Accounting\Ledger\Balances\LedgerTotals;
use MohamedMoussaSoli\Accounting\Ledger\ChartOfAccounts;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * Works the cash flow statement out backwards: whatever moved an account other
 * than cash took money, or brought it.
 */
final readonly class CashFlowReporter
{
    public function __construct(private Entity $entity, private ChartOfAccounts $accounts, private AccountRoles $roles, private LedgerTotals $totals) {}

    public function between(CarbonImmutable $from, CarbonImmutable $to): CashFlow
    {
        $zero = Money::zero($this->entity->baseCurrency());
        $tree = $this->accounts->tree();
        $layout = new CashFlowLayout(config('accounting.reports.cash_flow'));
        $sections = $layout->sections($tree);
        $activity = new Activity($this->entity);
        $moved = $activity->byAccount($from, $to, array_keys($sections));
        $revalued = $activity->ofRevaluation($from, $to, array_keys(array_filter($sections, fn (string $section): bool => $section !== 'operating')));
        $depreciated = $activity->togetherWith($from, $to, array_keys($sections), $layout->depreciation($tree));
        $equity = $this->surplusMoved($activity, $from, $to);

        $profit = $exchange = $zero;
        $rows = ['operating' => [], 'investing' => [], 'financing' => []];
        $adjust = function (string $section, Account $account, Money $amount) use (&$rows): void {
            if (! $amount->isZero()) {
                $rows[$section][] = new StatementRow($account, $amount);
            }
        };

        foreach ($tree as ['account' => $account]) {
            $flow = ($moved[$account->id] ?? $zero)->negated();
            $section = $sections[$account->id];

            if ($account->type->isProfitOrLoss()) {
                $profit = $profit->plus($flow);

                [$section, $flow] = $section === 'operating' ? ['investing', ($depreciated[$account->id] ?? $zero)->negated()] : [$section, $flow];
                $adjust('operating', $account, $flow->negated());
                $adjust($section, $account, $flow);

                continue;
            }

            // The profit has these differences, but they brought no money.
            $difference = $revalued[$account->id] ?? $zero;
            $adjust('operating', $account, $difference->negated());

            if ($section === 'cash') {
                $exchange = $exchange->plus($difference);

                continue;
            }

            $transfer = ($equity[$account->id] ?? $zero)->negated();
            $adjust($section, $account, $flow->plus($difference)->minus($transfer));
            $adjust('investing', $account, $transfer);
        }

        $cash = array_keys(array_filter($sections, fn (string $section): bool => $section === 'cash'));
        $section = fn (string $key, string $en, string $ar, Money $start): StatementSection => new StatementSection(
            $key,
            ['en' => $en, 'ar' => $ar],
            array_reduce($rows[$key], fn (Money $sum, StatementRow $row): Money => $sum->plus($row->amount), $start),
            $rows[$key],
        );

        return new CashFlow(
            $this->entity->baseCurrency(),
            $from,
            $to,
            $profit,
            $section('operating', 'Operating activities', 'الأنشطة التشغيلية', $profit),
            $section('investing', 'Investing activities', 'الأنشطة الاستثمارية', $zero),
            $section('financing', 'Financing activities', 'الأنشطة التمويلية', $zero),
            $exchange,
            $this->balance($cash, $from->subDay()),
            $this->balance($cash, $to),
        );
    }

    /**
     * When an asset goes, what it was revalued by moves to retained earnings.
     * That is no money of the owners.
     *
     * @return array<int, Money> by account id
     */
    private function surplusMoved(Activity $activity, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $known = $this->roles->all();

        return isset($known[AccountRoles::REVALUATION_SURPLUS], $known[AccountRoles::RETAINED_EARNINGS])
            ? $activity->togetherWith($from, $to, $this->roles->accounts(AccountRoles::RETAINED_EARNINGS), $this->roles->accounts(AccountRoles::REVALUATION_SURPLUS))
            : [];
    }

    /**
     * @param  list<int>  $accountIds
     */
    private function balance(array $accountIds, CarbonImmutable $on): Money
    {
        $sum = Money::zero($this->entity->baseCurrency());

        foreach ($this->totals->until($on, $accountIds) as $currencies) {
            foreach ($currencies as $totals) {
                $sum = $sum->plus(Money::ofMinor($totals->baseNet(), $sum->currency));
            }
        }

        return $sum;
    }
}
