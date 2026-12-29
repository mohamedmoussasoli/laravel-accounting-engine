<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Custody;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Finance\Fingerprint;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\Operation;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

final readonly class CustodyRequest
{
    public function __construct(
        public Model $employee,
        public Money $amount,
        public MoneyAccount|Account|string $from,
        public ?CarbonImmutable $dueOn,
        public ExchangeRate|string|null $rate,
        public Operation $operation,
    ) {}

    public function fingerprint(): string
    {
        return Fingerprint::of([$this->employee, $this->amount, $this->from, $this->dueOn, $this->rate, $this->operation->date]);
    }
}
