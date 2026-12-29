<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Custody;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Finance\Fingerprint;
use MohamedMoussaSoli\Accounting\Finance\Models\Custody;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\Operation;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

final readonly class CustodySettlementRequest
{
    /**
     * @param  list<Spending>  $spendings
     */
    public function __construct(
        public Custody $custody,
        public array $spendings,
        public ?Money $returned,
        public bool $reimburses,
        public MoneyAccount|Account|string|null $through,
        public ExchangeRate|string|null $rate,
        public Operation $operation,
    ) {}

    public function fingerprint(): string
    {
        return Fingerprint::of([
            $this->custody, $this->returned, $this->reimburses, $this->through, $this->rate, $this->operation->date,
            array_map(fn (Spending $spending): array => [$spending->account, $spending->amount, $spending->dimensions, $spending->party], $this->spendings),
        ]);
    }
}
