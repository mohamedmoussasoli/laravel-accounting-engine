<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Money;

use MohamedMoussaSoli\Accounting\Core\Models\CurrencyRecord;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyLocked;
use MohamedMoussaSoli\Accounting\Exceptions\UnknownCurrency;

final class CurrencyRepository
{
    /** @var array<string, Currency> */
    private array $currencies = [];

    /**
     * @param  array<string, int>  $custom  minor units by currency code
     */
    public function __construct(array $custom = [])
    {
        /** @var array<int, list<string>> $iso */
        $iso = require __DIR__.'/../../../resources/currencies.php';

        foreach ($iso as $minorUnits => $codes) {
            foreach ($codes as $code) {
                $this->currencies[$code] = new Currency($code, $minorUnits);
            }
        }

        foreach ($custom as $code => $minorUnits) {
            $this->currencies[$code] = new Currency($code, $minorUnits);
        }
    }

    public function get(string $code): Currency
    {
        return $this->currencies[strtoupper($code)]
            ?? throw new UnknownCurrency("Unknown currency [{$code}].", ['currency' => $code]);
    }

    /**
     * Amounts are stored in minor units, so changing the decimals of a currency
     * that is already in use would silently rescale history. The first use
     * records them, and any later difference is refused.
     */
    public function lock(Currency $currency): void
    {
        if (CurrencyRecord::query()->whereKey($currency->code)->doesntExist()) {
            CurrencyRecord::query()->insertOrIgnore([
                'code' => $currency->code,
                'minor_units' => $currency->minorUnits,
                'created_at' => now(),
            ]);
        }

        $minorUnits = CurrencyRecord::query()->whereKey($currency->code)->sharedLock()->firstOrFail()->minor_units;

        if ($minorUnits !== $currency->minorUnits) {
            throw new CurrencyLocked(
                "Currency [{$currency->code}] is in use with {$minorUnits} decimals and cannot change to {$currency->minorUnits}.",
                ['currency' => $currency->code, 'stored' => $minorUnits, 'configured' => $currency->minorUnits],
            );
        }
    }
}
