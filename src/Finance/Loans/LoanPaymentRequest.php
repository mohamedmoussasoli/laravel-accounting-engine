<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Loans;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Finance\Fingerprint;
use MohamedMoussaSoli\Accounting\Finance\Models\Loan;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\Operation;
use MohamedMoussaSoli\Accounting\Finance\PaymentDeduction;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

final readonly class LoanPaymentRequest
{
    public function __construct(
        public Loan $loan,
        public MoneyAccount|Account|string $through,
        public LoanPaymentMode $mode,
        public ?Money $amount,
        public ?Money $interest,
        public ?LoanTerms $then,
        public ExchangeRate|string|null $rate,
        public ?PaymentDeduction $fee,
        public Operation $operation,
    ) {}

    public function fingerprint(): string
    {
        return Fingerprint::of([
            $this->loan, $this->through, $this->mode->value, $this->amount, $this->interest, $this->rate, $this->operation->date,
            $this->fee === null ? null : [$this->fee->account, $this->fee->amount, $this->fee->dimensions],
        ]);
    }
}
