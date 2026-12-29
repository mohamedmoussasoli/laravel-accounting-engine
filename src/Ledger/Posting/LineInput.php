<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Posting;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * One side of an entry as the caller asked for it.
 */
final readonly class LineInput
{
    /**
     * @param  array<string, string|array<string, int|string>>  $dimensions  by dimension code: one value code, or ratios by value code
     * @param  array<string, string>  $context  picks between the account overrides of a role
     */
    public function __construct(
        public Side $side,
        public Account|string $account,
        public Money $money,
        public ?Model $party = null,
        public ExchangeRate|string|null $rate = null,
        public ?Money $base = null,
        public ?string $description = null,
        public array $dimensions = [],
        public ?CarbonImmutable $dueOn = null,
        public ?string $reference = null,
        public array $context = [],
    ) {}

    /**
     * What the caller asked for, without anything the engine works out, so a
     * retry still matches after a rate or a role mapping changed.
     */
    public function fingerprint(): string
    {
        $dimensions = array_map(fn (string|array $value): array => is_array($value) ? array_map(strval(...), $value) : [$value => '1'], $this->dimensions);
        $dimensions = array_map(function (array $ratios): array {
            ksort($ratios);

            return $ratios;
        }, $dimensions);
        $context = $this->context;
        ksort($dimensions);
        ksort($context);

        return json_encode([
            $this->side->value,
            is_string($this->account) ? "role:{$this->account}" : "account:{$this->account->id}",
            (string) $this->money,
            $this->party === null ? null : [$this->party->getMorphClass(), (string) $this->party->getKey()],
            $this->rate instanceof ExchangeRate ? $this->rate->toDecimal() : $this->rate,
            $this->base === null ? null : (string) $this->base,
            $dimensions,
            $this->dueOn?->format('Y-m-d'),
            $this->reference,
            $context,
        ], JSON_THROW_ON_ERROR);
    }
}
