<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Posting;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidEntry;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Ledger;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * Describes an entry. Nothing is stored before post() or saveDraft().
 */
final class JournalBuilder
{
    private ?CarbonImmutable $date = null;

    /** @var list<LineInput> */
    private array $lines = [];

    private ?string $memo = null;

    private EntryType $type = EntryType::Standard;

    private bool $adjusting = false;

    private ?Model $source = null;

    private ?string $sourceEvent = null;

    private ?string $fingerprint = null;

    private ?string $idempotencyKey = null;

    private ?string $rateType = null;

    private Account|string|null $balanceWith = null;

    private bool $allowSoftClosed = false;

    private bool $allowControlAccounts = false;

    public function __construct(private readonly Ledger $ledger, private readonly string $journal) {}

    public function on(DateTimeInterface|string $date): self
    {
        $this->date = LedgerDate::parse($date);

        return $this;
    }

    public function memo(?string $memo): self
    {
        $this->memo = $memo;

        return $this;
    }

    /**
     * @param  Account|string  $account  an account, or the name of an account role
     * @param  ExchangeRate|string|null  $rate  base currency units per one unit of the amount's currency
     * @param  Money|null  $base  the exact base amount, when it is known, instead of a rate. With an amount of zero the line only moves the base value
     * @param  array<string, string|array<string, int|string>>  $dimensions  ['cost_center' => 'A'], or ratios: ['cost_center' => ['A' => 60, 'B' => 40]]
     * @param  array<string, string>  $context  picks between the account overrides of a role
     */
    public function debit(
        Account|string $account,
        Money $amount,
        ?Model $party = null,
        ExchangeRate|string|null $rate = null,
        ?Money $base = null,
        ?string $description = null,
        array $dimensions = [],
        DateTimeInterface|string|null $dueOn = null,
        ?string $reference = null,
        array $context = [],
    ): self {
        $this->lines[] = new LineInput(Side::Debit, $account, $amount, $party, $rate, $base, $description, $dimensions, $dueOn === null ? null : LedgerDate::parse($dueOn), $reference, $context);

        return $this;
    }

    /**
     * @param  Account|string  $account  an account, or the name of an account role
     * @param  ExchangeRate|string|null  $rate  base currency units per one unit of the amount's currency
     * @param  Money|null  $base  the exact base amount, when it is known, instead of a rate. With an amount of zero the line only moves the base value
     * @param  array<string, string|array<string, int|string>>  $dimensions  ['cost_center' => 'A'], or ratios: ['cost_center' => ['A' => 60, 'B' => 40]]
     * @param  array<string, string>  $context  picks between the account overrides of a role
     */
    public function credit(
        Account|string $account,
        Money $amount,
        ?Model $party = null,
        ExchangeRate|string|null $rate = null,
        ?Money $base = null,
        ?string $description = null,
        array $dimensions = [],
        DateTimeInterface|string|null $dueOn = null,
        ?string $reference = null,
        array $context = [],
    ): self {
        $this->lines[] = new LineInput(Side::Credit, $account, $amount, $party, $rate, $base, $description, $dimensions, $dueOn === null ? null : LedgerDate::parse($dueOn), $reference, $context);

        return $this;
    }

    /**
     * The document in the host application that caused the entry.
     */
    public function source(Model $source): self
    {
        $this->source = $source;

        return $this;
    }

    /**
     * Used by the linking layer, which recognises an entry by its document.
     *
     * @internal
     */
    public function recorded(Model $source, string $event, string $fingerprint): self
    {
        $this->source = $source;
        $this->sourceEvent = $event;
        $this->fingerprint = $fingerprint;

        return $this;
    }

    /**
     * Posting twice with the same key returns the first entry.
     */
    public function idempotencyKey(string $key): self
    {
        $this->idempotencyKey = $key;

        return $this;
    }

    /**
     * Which kind of exchange rate to look up, instead of the default.
     */
    public function rateType(string $type): self
    {
        $this->rateType = $type;

        return $this;
    }

    /**
     * Opening balances may go to control accounts.
     */
    public function opening(): self
    {
        $this->type = EntryType::Opening;
        $this->allowControlAccounts = true;

        return $this;
    }

    /**
     * Puts whatever is missing in the base currency on this account. It hides
     * mistakes, so keep it for opening balances and the like.
     *
     * @param  Account|string  $account  an account, or the name of an account role
     */
    public function balanceWith(Account|string $account): self
    {
        $this->balanceWith = $account;

        return $this;
    }

    /**
     * Posts to the adjusting period on the last day of the fiscal year.
     */
    public function adjusting(): self
    {
        $this->adjusting = true;

        return $this;
    }

    public function allowSoftClosed(): self
    {
        $this->allowSoftClosed = true;

        return $this;
    }

    public function allowControlAccounts(): self
    {
        $this->allowControlAccounts = true;

        return $this;
    }

    public function post(): JournalEntry
    {
        return $this->ledger->post($this->toRequest());
    }

    public function saveDraft(): JournalEntry
    {
        return $this->ledger->saveDraft($this->toRequest());
    }

    public function toRequest(): EntryRequest
    {
        return new EntryRequest(
            journal: $this->journal,
            date: $this->date ?? throw new InvalidEntry('An entry needs a date.'),
            lines: $this->lines,
            memo: $this->memo,
            type: $this->type,
            adjusting: $this->adjusting,
            source: $this->source,
            idempotencyKey: $this->idempotencyKey,
            rateType: $this->rateType,
            allowSoftClosed: $this->allowSoftClosed,
            allowControlAccounts: $this->allowControlAccounts,
            sourceEvent: $this->sourceEvent,
            givenFingerprint: $this->fingerprint,
            balanceWith: $this->balanceWith,
        );
    }
}
