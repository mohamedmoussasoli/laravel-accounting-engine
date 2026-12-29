<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Linking;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidPosting;

/**
 * What a document of the host application says about one of its events.
 */
final class PostingData
{
    private ?CarbonImmutable $date = null;

    private ?Currency $currency = null;

    private ?Model $party = null;

    private ?string $memo = null;

    private ?string $reference = null;

    private ExchangeRate|string|null $rate = null;

    private ?CarbonImmutable $dueOn = null;

    /** @var array<string, string|array<string, int|string>> */
    private array $dimensions = [];

    /** @var array<string, string> */
    private array $context = [];

    /** @var array<string, list<PostingAmount>> */
    private array $amounts = [];

    public static function make(): self
    {
        return new self;
    }

    public function on(DateTimeInterface|string $date): self
    {
        $this->date = LedgerDate::parse($date);

        return $this;
    }

    /**
     * The currency of amounts that are given as plain numbers.
     */
    public function currency(Currency|string $currency): self
    {
        $this->currency = Currency::of($currency);

        return $this;
    }

    /**
     * The customer, supplier or employee. Control accounts get it on their line.
     */
    public function party(?Model $party): self
    {
        $this->party = $party;

        return $this;
    }

    public function memo(?string $memo): self
    {
        $this->memo = $memo;

        return $this;
    }

    /**
     * The number people know the document by.
     */
    public function reference(?string $reference): self
    {
        $this->reference = $reference;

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

    public function dueOn(DateTimeInterface|string|null $date): self
    {
        $this->dueOn = $date === null ? null : LedgerDate::parse($date);

        return $this;
    }

    /**
     * Applies to every line. An amount can replace it with its own.
     *
     * @param  string|array<string, int|string>  $value  a value code, or ratios by value code
     */
    public function dimension(string $dimension, string|array $value): self
    {
        $this->dimensions[$dimension] = $value;

        return $this;
    }

    /**
     * Something that account overrides look at, such as a category or a branch.
     */
    public function context(string $key, string $value): self
    {
        $this->context[$key] = $value;

        return $this;
    }

    /**
     * Repeating a name adds another line, for example one per category.
     *
     * @param  Money|int|string|null  $amount  null and zero add no line
     * @param  array<string, string>  $context
     * @param  array<string, string|array<string, int|string>>  $dimensions
     */
    public function amount(
        string $name,
        Money|int|string|null $amount,
        ?string $description = null,
        array $context = [],
        array $dimensions = [],
        DateTimeInterface|string|null $dueOn = null,
    ): self {
        $money = $amount instanceof Money ? $amount : Money::of(
            $amount ?? 0,
            $this->currency ?? throw new InvalidPosting("Set the currency before the amount [{$name}], or pass Money.", ['amount' => $name]),
        );

        $this->amounts[$name][] = new PostingAmount(
            $money,
            $description,
            $context,
            $dimensions,
            $dueOn === null ? null : LedgerDate::parse($dueOn),
        );

        return $this;
    }

    public function date(): CarbonImmutable
    {
        return $this->date ?? throw new InvalidPosting('The posting data needs a date.');
    }

    public function getMemo(): ?string
    {
        return $this->memo;
    }

    public function getReference(): ?string
    {
        return $this->reference;
    }

    public function getParty(): ?Model
    {
        return $this->party;
    }

    public function getRate(): ExchangeRate|string|null
    {
        return $this->rate;
    }

    /**
     * The amounts with this name, with what they inherit from the document.
     *
     * @return list<PostingAmount>
     */
    public function amounts(string $name): array
    {
        $amounts = $this->amounts[$name] ?? throw new InvalidPosting(
            "The posting rule needs the amount [{$name}], which the document does not give. It gives: ".(implode(', ', array_keys($this->amounts)) ?: 'nothing').'.',
            ['amount' => $name],
        );

        $context = $this->context;

        if ($this->party?->getKey() !== null) {
            $context += ['party' => $this->party->getMorphClass().':'.$this->party->getKey()];
        }

        return array_map(fn (PostingAmount $amount): PostingAmount => new PostingAmount(
            $amount->money,
            $amount->description,
            $amount->context + $context,
            $amount->dimensions + $this->dimensions,
            $amount->dueOn ?? $this->dueOn,
        ), $amounts);
    }

    /**
     * Recognises the same data again, whatever the rule does with it.
     */
    public function fingerprint(): string
    {
        $amounts = array_map(fn (array $amounts): array => array_map(fn (PostingAmount $amount): array => [
            (string) $amount->money,
            $amount->context,
            $amount->dimensions,
            $amount->dueOn?->format('Y-m-d'),
        ], $amounts), $this->amounts);
        ksort($amounts);

        return hash('sha256', json_encode([
            $this->date()->format('Y-m-d'),
            $this->party === null ? null : [$this->party->getMorphClass(), (string) $this->party->getKey()],
            $this->rate instanceof ExchangeRate ? $this->rate->toDecimal() : $this->rate,
            $this->reference,
            $this->dueOn?->format('Y-m-d'),
            $this->dimensions,
            $this->context,
            $amounts,
        ], JSON_THROW_ON_ERROR));
    }
}
