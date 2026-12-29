<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use MohamedMoussaSoli\Accounting\Exceptions\InvalidReportLayout;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * Says which section of the cash flow statement an account belongs to.
 */
final readonly class CashFlowLayout
{
    /**
     * @param  array{cash: list<string>, investing: list<string>, financing: list<string>, not_operating: array<string, list<string>>, depreciation: list<string>}  $layout  account codes
     */
    public function __construct(private array $layout) {}

    /**
     * Codes that the chart does not have are skipped, because one layout
     * serves several entities.
     *
     * @param  list<array{account: Account, level: int}>  $tree
     * @return array<int, string> cash, investing, financing or operating, by account id
     */
    public function sections(array $tree): array
    {
        $sheet = $this->byCode(['cash' => $this->layout['cash'], 'investing' => $this->layout['investing'], 'financing' => $this->layout['financing']]);
        $results = $this->byCode($this->layout['not_operating']);
        $sections = [];

        // Parents come first, so a child can take the section of its parent.
        foreach ($tree as ['account' => $account]) {
            $isResult = $account->type->isProfitOrLoss();

            if (isset(($isResult ? $sheet : $results)[$account->code])) {
                throw new InvalidReportLayout("Account [{$account->code}] is in the wrong part of the cash flow layout: revenue and expenses belong under not_operating, and nothing else does.", ['account' => $account->code]);
            }

            $sections[$account->id] = ($isResult ? $results : $sheet)[$account->code] ?? $sections[$account->parent_id] ?? 'operating';
        }

        return $sections;
    }

    /**
     * @param  list<array{account: Account, level: int}>  $tree
     * @return list<int> ids of the accounts where depreciation adds up
     */
    public function depreciation(array $tree): array
    {
        $ids = [];

        foreach ($tree as ['account' => $account]) {
            if (in_array($account->code, $this->layout['depreciation'], true) || isset($ids[$account->parent_id])) {
                $ids[$account->id] = $account->id;
            }
        }

        return array_values($ids);
    }

    /**
     * @param  array<string, list<string>>  $sections
     * @return array<array-key, string>
     */
    private function byCode(array $sections): array
    {
        $byCode = [];

        foreach ($sections as $section => $codes) {
            foreach ($codes as $code) {
                if (isset($byCode[$code])) {
                    throw new InvalidReportLayout("Account [{$code}] is in two sections of the cash flow statement.", ['account' => $code]);
                }

                $byCode[$code] = $section;
            }
        }

        return $byCode;
    }
}
