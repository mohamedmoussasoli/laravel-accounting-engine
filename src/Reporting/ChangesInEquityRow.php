<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * One equity account, or all of them together.
 */
final readonly class ChangesInEquityRow
{
    public function __construct(public ?Account $account, public Money $opening, public Money $profit, public Money $closing) {}

    /**
     * What is not profit: capital, dividends, reserves.
     */
    public function other(): Money
    {
        return $this->closing->minus($this->opening)->minus($this->profit);
    }

    public function isZero(): bool
    {
        return $this->opening->isZero() && $this->profit->isZero() && $this->closing->isZero();
    }

    public function plus(self $row): self
    {
        return new self($this->account, $this->opening->plus($row->opening), $this->profit->plus($row->profit), $this->closing->plus($row->closing));
    }
}
