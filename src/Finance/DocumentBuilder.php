<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDocument;
use MohamedMoussaSoli\Accounting\Finance\Models\Document;
use MohamedMoussaSoli\Accounting\Finance\Models\Tax;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * Describes a document. Nothing is stored before issue().
 */
final class DocumentBuilder
{
    private ?CarbonImmutable $date = null;

    private ExchangeRate|string|null $rate = null;

    /** @var array<string, int|string>|null */
    private ?array $installments = null;

    /** @var list<DocumentLineInput> */
    private array $lines = [];

    private Money|string|null $discount = null;

    private bool $pricesIncludeTax = false;

    private ?string $reference = null;

    private ?string $memo = null;

    private ?Model $source = null;

    private ?string $idempotencyKey = null;

    private bool $ignoresCreditLimit = false;

    public function __construct(
        private readonly Documents $documents,
        private readonly DocumentKind $kind,
        private readonly Model $party,
        private readonly Currency $currency,
        private readonly ?Document $original = null,
    ) {}

    public function on(DateTimeInterface|string $date): self
    {
        $this->date = LedgerDate::parse($date);

        return $this;
    }

    /**
     * Without it the document is due on its own date.
     */
    public function dueOn(DateTimeInterface|string $date): self
    {
        return $this->installments([LedgerDate::parse($date)->format('Y-m-d') => 1]);
    }

    /**
     * Splits the total over several due dates.
     *
     * @param  array<string, int|string>  $shares  what falls due on each date, as parts of the whole: [date => 50, date => 50]
     */
    public function installments(array $shares): self
    {
        $this->installments = $shares;

        return $this;
    }

    /**
     * Base currency units per one unit of the document's currency, instead of
     * the stored rate of the day.
     */
    public function rate(ExchangeRate|string|null $rate): self
    {
        $this->rate = $rate;

        return $this;
    }

    /**
     * @param  string  $unitPrice  may have more decimals than the currency
     * @param  Account|string|null  $account  an account or an account role; sales without one go to the usual role
     * @param  Money|string|null  $discount  an amount, or a percentage such as "10%"
     * @param  list<Tax|string>  $taxes  in the order they are charged
     * @param  array<string, string|array<string, int|string>>  $dimensions
     * @param  array<string, string>  $context  picks between the overrides of an account role
     */
    public function line(
        string $description,
        string $unitPrice,
        string $quantity = '1',
        Account|string|null $account = null,
        Money|string|null $discount = null,
        array $taxes = [],
        array $dimensions = [],
        array $context = [],
    ): self {
        $this->lines[] = new DocumentLineInput($description, $unitPrice, $quantity, $account, $discount, $taxes, $dimensions, $context);

        return $this;
    }

    /**
     * Off the whole document, before taxes. The lines share it.
     *
     * @param  Money|string  $discount  an amount, or a percentage such as "10%"
     */
    public function discount(Money|string $discount): self
    {
        $this->discount = $discount;

        return $this;
    }

    public function pricesIncludeTax(bool $include = true): self
    {
        $this->pricesIncludeTax = $include;

        return $this;
    }

    /**
     * The supplier's own number on a purchase. Each can be entered once.
     */
    public function reference(?string $reference): self
    {
        $this->reference = $reference;

        return $this;
    }

    public function memo(?string $memo): self
    {
        $this->memo = $memo;

        return $this;
    }

    /**
     * The document's own record in the host application.
     */
    public function source(Model $source): self
    {
        $this->source = $source;

        return $this;
    }

    /**
     * Issuing twice with the same key returns the first document.
     */
    public function idempotencyKey(string $key): self
    {
        $this->idempotencyKey = $key;

        return $this;
    }

    public function ignoreCreditLimit(): self
    {
        $this->ignoresCreditLimit = true;

        return $this;
    }

    /**
     * The amounts it would be issued with, for showing a draft.
     */
    public function preview(): CalculatedDocument
    {
        return $this->documents->calculate($this->toRequest());
    }

    public function issue(): Document
    {
        return $this->documents->issue($this->toRequest());
    }

    private function toRequest(): DocumentRequest
    {
        return new DocumentRequest(
            kind: $this->kind,
            party: $this->party,
            currency: $this->currency,
            date: $this->date ?? throw new InvalidDocument('A document needs a date.'),
            rate: $this->rate,
            installments: $this->installments ?? [$this->date->format('Y-m-d') => 1],
            lines: $this->lines,
            discount: $this->discount,
            pricesIncludeTax: $this->pricesIncludeTax,
            original: $this->original,
            reference: $this->reference,
            memo: $this->memo,
            source: $this->source,
            idempotencyKey: $this->idempotencyKey,
            ignoresCreditLimit: $this->ignoresCreditLimit,
        );
    }
}
