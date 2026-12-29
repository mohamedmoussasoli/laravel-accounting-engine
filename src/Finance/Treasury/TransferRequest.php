<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Treasury;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Finance\Fingerprint;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\Operation;
use MohamedMoussaSoli\Accounting\Finance\PaymentDeduction;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

final readonly class TransferRequest
{
    public function __construct(
        public Money $amount,
        public MoneyAccount|Account|string $from,
        public MoneyAccount|Account|string $to,
        public ?Money $received,
        public ExchangeRate|string|null $rate,
        public ?PaymentDeduction $fee,
        public bool $inTransit,
        public Operation $operation,
    ) {}

    public function fingerprint(): string
    {
        return Fingerprint::of([
            $this->amount, $this->from, $this->to, $this->received, $this->rate, $this->inTransit, $this->operation->date,
            $this->fee === null ? null : [$this->fee->account, $this->fee->amount, $this->fee->dimensions],
        ]);
    }
}
