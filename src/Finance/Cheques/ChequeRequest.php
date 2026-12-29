<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Cheques;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\PaymentBuilder;
use MohamedMoussaSoli\Accounting\Finance\PaymentKind;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

final readonly class ChequeRequest
{
    /**
     * @param  PaymentBuilder  $payment  what the cheque settles, complete but for its account
     */
    public function __construct(
        public PaymentKind $kind,
        public PaymentBuilder $payment,
        public string $number,
        public ?string $bank,
        public ?CarbonImmutable $dueOn,
        public MoneyAccount|Account|string|null $drawnOn,
    ) {}

    public function direction(): ChequeDirection
    {
        return $this->kind->isIncoming() ? ChequeDirection::Incoming : ChequeDirection::Outgoing;
    }
}
