<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Assets;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Closing\Spread;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Finance\Fingerprint;
use MohamedMoussaSoli\Accounting\Finance\Operation;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

final readonly class AssetRequest
{
    /**
     * @param  Account|string|null  $payFrom  null when its cost is in the books already
     * @param  array<string, string|array<string, int|string>>  $dimensions
     */
    public function __construct(
        public string $name,
        public Money $cost,
        public ExchangeRate|string|null $rate,
        public ?Money $base,
        public Account|string|null $payFrom,
        public ?string $number,
        public ?string $category,
        public Account|string $account,
        public Account|string $depreciationAccount,
        public Account|string $expenseAccount,
        public DepreciationMethod $method,
        public Spread $spread,
        public ?int $life,
        public ?string $percent,
        public ?Money $residual,
        public CarbonImmutable $startsOn,
        public ?Money $depreciated,
        public int $unitsUsed,
        public array $dimensions,
        public Operation $operation,
    ) {}

    public function fingerprint(): string
    {
        return Fingerprint::of([
            $this->name, $this->cost, $this->rate, $this->base, $this->payFrom, $this->number, $this->account, $this->method->value, $this->spread->value,
            $this->life, $this->percent, $this->residual, $this->startsOn, $this->depreciated, $this->unitsUsed, $this->dimensions, $this->operation->date,
        ]);
    }
}
