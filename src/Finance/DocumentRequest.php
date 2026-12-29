<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Finance\Models\Document;
use MohamedMoussaSoli\Accounting\Finance\Models\Tax;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

final readonly class DocumentRequest
{
    /**
     * @param  array<string, int|string>  $installments
     * @param  list<DocumentLineInput>  $lines
     */
    public function __construct(
        public DocumentKind $kind,
        public Model $party,
        public Currency $currency,
        public CarbonImmutable $date,
        public ExchangeRate|string|null $rate,
        public array $installments,
        public array $lines,
        public Money|string|null $discount,
        public bool $pricesIncludeTax,
        public ?Document $original,
        public ?string $reference,
        public ?string $memo,
        public ?Model $source,
        public ?string $idempotencyKey,
        public bool $ignoresCreditLimit,
    ) {}

    /**
     * Recognises the same request again.
     */
    public function fingerprint(): string
    {
        $account = fn (Account|string|null $account): ?string => $account instanceof Account ? "account:{$account->id}" : $account;

        return hash('sha256', json_encode([
            $this->kind->value,
            [$this->party->getMorphClass(), (string) $this->party->getKey()],
            $this->currency->code,
            $this->date->format('Y-m-d'),
            $this->rate instanceof ExchangeRate ? $this->rate->toDecimal() : $this->rate,
            $this->installments,
            array_map(fn (DocumentLineInput $line): array => [
                $line->description,
                $line->unitPrice,
                $line->quantity,
                $account($line->account),
                (string) $line->discount,
                array_map(fn (Tax|string $tax): string => is_string($tax) ? $tax : $tax->code, $line->taxes),
                $line->dimensions,
                $line->context,
            ], $this->lines),
            (string) $this->discount,
            $this->pricesIncludeTax,
            $this->original?->id,
            $this->reference,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The supplier's number may be used once per supplier.
     */
    public function referenceKey(): ?string
    {
        return $this->kind->isSale() || $this->reference === null
            ? null
            : hash('sha256', "{$this->kind->value}|{$this->party->getMorphClass()}|{$this->party->getKey()}|".mb_strtolower(trim($this->reference)));
    }
}
