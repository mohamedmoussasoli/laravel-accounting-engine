<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Loans;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Finance\Fingerprint;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\Operation;
use MohamedMoussaSoli\Accounting\Finance\PaymentDeduction;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

final readonly class LoanRequest
{
    /**
     * @param  MoneyAccount|Account|string|null  $through  null when the loan is in the books already
     * @param  array<string, string|array<string, int|string>>  $dimensions
     */
    public function __construct(
        public LoanKind $kind,
        public string $name,
        public Money $amount,
        public LoanTerms $terms,
        public MoneyAccount|Account|string|null $through,
        public ExchangeRate|string|null $rate,
        public ?PaymentDeduction $fee,
        public Account|string $account,
        public Account|string $accruedAccount,
        public Account|string $interestAccount,
        public array $dimensions,
        public Operation $operation,
    ) {}

    public function fingerprint(): string
    {
        return Fingerprint::of([
            $this->kind->value, $this->name, $this->amount, $this->through, $this->rate, $this->account, $this->accruedAccount, $this->interestAccount, $this->dimensions, $this->operation->date,
            $this->terms->method->value, $this->terms->percent, $this->terms->installments, $this->terms->every, $this->terms->firstDueOn, $this->terms->given,
            $this->fee === null ? null : [$this->fee->account, $this->fee->amount, $this->fee->dimensions],
        ]);
    }
}
