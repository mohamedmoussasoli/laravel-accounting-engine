<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Rates;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Models\ExchangeRateRecord;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidExchangeRate;

/**
 * The exchange rates one entity sees.
 */
final readonly class ExchangeRates
{
    public function __construct(private Entity $entity, private RateFinder $finder, private AuditLog $audit) {}

    /**
     * Stores or corrects the rate of one day. Posted entries keep the rate they
     * were posted with. A shared rate is visible to every entity.
     */
    public function set(
        Currency|string $from,
        Currency|string $to,
        mixed $rate,
        DateTimeInterface|string $date,
        ?string $type = null,
        string $source = 'manual',
        bool $shared = false,
    ): ExchangeRate {
        $rate = ExchangeRate::of($from, $to, $rate, $date, $source);

        if ($rate->from->is($rate->to)) {
            throw new InvalidExchangeRate('A rate needs two different currencies.', ['currency' => $rate->from->code]);
        }

        DB::transaction(function () use ($rate, $type, $shared): void {
            $record = ExchangeRateRecord::query()->updateOrCreate([
                'entity_id' => $shared ? ExchangeRateRecord::SHARED : $this->entity->id,
                'from_currency' => $rate->from->code,
                'to_currency' => $rate->to->code,
                'type' => $type ?? config('accounting.rates.default_type'),
                'effective_on' => $rate->date->format('Y-m-d'),
            ], ['rate' => $rate->toDecimal(), 'source' => $rate->source]);

            $this->audit->record($shared ? null : $this->entity->id, 'exchange_rate.set', $record, [
                'pair' => "{$rate->from->code}/{$rate->to->code}",
                'type' => $record->type,
                'date' => $rate->date->format('Y-m-d'),
                'rate' => $rate->toDecimal(),
            ]);
        });

        return $rate;
    }

    public function find(
        Currency|string $from,
        Currency|string $to,
        DateTimeInterface|string $on,
        ?string $type = null,
    ): ExchangeRate {
        return $this->finder->find($this->entity, Currency::of($from), Currency::of($to), LedgerDate::parse($on), $type);
    }
}
