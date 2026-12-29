<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidReportLayout;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * Groups revenue and expense accounts under headings. The headings are data;
 * an account they leave out still shows up, under a heading of its own.
 */
final readonly class IncomeStatementLayout
{
    private const array REST = [
        'other_revenue' => ['type' => AccountType::Revenue, 'name' => ['en' => 'Other revenue', 'ar' => 'إيرادات أخرى غير مبوبة']],
        'other_expenses' => ['type' => AccountType::Expense, 'name' => ['en' => 'Other expenses', 'ar' => 'مصروفات أخرى غير مبوبة']],
    ];

    /**
     * @param  list<array{key: string, name: array<string, string>, accounts?: list<string>}>  $sections  one without accounts is a subtotal
     */
    public function __construct(private array $sections) {}

    /**
     * @param  list<array{account: Account, level: int}>  $tree
     * @param  array<int, Money>  $amounts  by account id
     * @return list<StatementSection>
     */
    public function apply(array $tree, array $amounts, Currency $currency): array
    {
        $sectionOf = $this->assign($tree);
        $rows = [];

        foreach ($tree as ['account' => $account]) {
            $amount = $amounts[$account->id] ?? null;

            if ($amount !== null && ! $amount->isZero()) {
                $key = $sectionOf[$account->id] ?? ($account->type === AccountType::Revenue ? 'other_revenue' : 'other_expenses');
                $rows[$key][] = new StatementRow($account, $amount);
            }
        }

        $sections = [];
        $running = Money::zero($currency);
        $add = function (string $key, array $name) use (&$sections, &$running, $rows, $currency): void {
            $total = array_reduce($rows[$key] ?? [], fn (Money $sum, StatementRow $row): Money => $sum->plus($row->amount), Money::zero($currency));
            $running = $running->plus($total);
            $sections[] = new StatementSection($key, $name, $total, $rows[$key] ?? []);
        };

        foreach ($this->sections as $section) {
            if (isset($section['accounts'])) {
                $add($section['key'], $section['name']);
            } else {
                $sections[] = new StatementSection($section['key'], $section['name'], $running, isSubtotal: true);
            }
        }

        foreach (self::REST as $key => ['name' => $name]) {
            if (isset($rows[$key])) {
                $add($key, $name);
            }
        }

        return $sections;
    }

    /**
     * An account code stands for everything below it. Codes the chart does not
     * have are skipped, because one layout serves several entities.
     *
     * @param  list<array{account: Account, level: int}>  $tree
     * @return array<int, string> section key by account id
     */
    private function assign(array $tree): array
    {
        $sectionOfCode = [];

        foreach ($this->sections as $section) {
            if (isset(self::REST[$section['key']])) {
                throw new InvalidReportLayout("The section key [{$section['key']}] is reserved.", ['section' => $section['key']]);
            }

            foreach ($section['accounts'] ?? [] as $code) {
                if (isset($sectionOfCode[$code])) {
                    throw new InvalidReportLayout("Account [{$code}] is in two sections of the income statement.", ['account' => $code]);
                }

                $sectionOfCode[$code] = $section['key'];
            }
        }

        $sectionOf = [];

        // Parents come first, so a child can take the section of its parent.
        foreach ($tree as ['account' => $account]) {
            $own = $sectionOfCode[$account->code] ?? null;

            if ($own !== null && ! $account->type->isProfitOrLoss()) {
                throw new InvalidReportLayout("Account [{$account->code}] is not a revenue or expense account.", ['account' => $account->code]);
            }

            $section = $own ?? $sectionOf[$account->parent_id] ?? null;

            if ($section !== null) {
                $sectionOf[$account->id] = $section;
            }
        }

        return $sectionOf;
    }
}
