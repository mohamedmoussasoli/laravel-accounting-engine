<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Rates\RateFinder;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\DocumentVoided;
use MohamedMoussaSoli\Accounting\Exceptions\DuplicateReference;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\IdempotencyConflict;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDocument;
use MohamedMoussaSoli\Accounting\Finance\Models\Document;
use MohamedMoussaSoli\Accounting\Finance\Models\DocumentLine;
use MohamedMoussaSoli\Accounting\Finance\Models\DocumentTax;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\ChartOfAccounts;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Ledger;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Periods;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;
use MohamedMoussaSoli\Accounting\Subledger\OpenItems;
use MohamedMoussaSoli\Accounting\Subledger\Party;

/**
 * Invoices, bills and the notes that take them back.
 */
final readonly class Documents
{
    public function __construct(
        private Entity $entity,
        private Ledger $ledger,
        private ChartOfAccounts $accounts,
        private AccountRoles $roles,
        private Periods $periods,
        private OpenItems $items,
        private DocumentCalculator $calculator,
        private CreditLimits $limits,
        private RateFinder $rates,
        private Numbering $numbers,
        private Sequences $sequences,
        private FeatureManager $features,
        private AuditLog $audit,
    ) {}

    /**
     * @param  Currency|string|null  $currency  the base currency when null
     */
    public function invoice(Model $customer, Currency|string|null $currency = null): DocumentBuilder
    {
        return $this->build(DocumentKind::Invoice, $customer, $currency);
    }

    public function bill(Model $supplier, Currency|string|null $currency = null): DocumentBuilder
    {
        return $this->build(DocumentKind::Bill, $supplier, $currency);
    }

    /**
     * For one invoice, whose currency and rate it takes and which it settles
     * as far as that is open, or for a customer in general.
     */
    public function creditNote(Document|Model $for, Currency|string|null $currency = null): DocumentBuilder
    {
        return $this->build(DocumentKind::CreditNote, $for, $currency);
    }

    public function debitNote(Document|Model $for, Currency|string|null $currency = null): DocumentBuilder
    {
        return $this->build(DocumentKind::DebitNote, $for, $currency);
    }

    public function calculate(DocumentRequest $request): CalculatedDocument
    {
        return $this->calculator->calculate($request);
    }

    public function issue(DocumentRequest $request): Document
    {
        $existing = $this->existing($request);

        if ($existing !== null) {
            return $existing;
        }

        $this->features->ensure($request->kind->feature());

        if ($request->party->getKey() === null) {
            throw new InvalidDocument('The party of a document must be saved first.', ['model' => $request->party::class]);
        }

        $installments = $this->installments($request);

        try {
            return DB::transaction(function () use ($request, $installments): Document {
                $this->sequences->lockLedger($this->entity);

                return $this->existing($request) ?? $this->write($request, $this->calculate($request), $installments);
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = $this->existing($request, lock: true);

            if ($existing === null) {
                $this->assertNewReference($request, lock: true);
            }

            return $existing ?? throw $exception;
        }
    }

    /**
     * Cancels a document that should not have been issued, by reversing its
     * entry. Undo its payments and void its notes first.
     */
    public function void(Document $document, DateTimeInterface|string|null $on = null): Document
    {
        $this->assertOwn($document);

        return DB::transaction(function () use ($document, $on): Document {
            $this->sequences->lockLedger($this->entity);
            $document = $this->current($document);
            $date = $on === null ? $this->periods->openDay($document->issued_on) : LedgerDate::parse($on);

            if ($document->credited > 0) {
                throw new InvalidDocument("Document [{$document->number}] has notes against it. Void them first.", ['document' => $document->id]);
            }

            if ($document->original !== null) {
                $this->items->release($document->entry, $date, $document->original->entry);
                $original = $this->current($document->original);
                $original->update(['credited' => $original->credited - $document->total]);
            }

            $document->update(['voided_on' => $date, 'reference_key' => null]);
            $this->ledger->reverse($document->entry, $date, "Void of {$document->number}");
            $this->audit->record($this->entity->id, 'document.voided', $document, ['number' => $document->number]);

            return $document;
        });
    }

    private function build(DocumentKind $kind, Document|Model $for, Currency|string|null $currency): DocumentBuilder
    {
        if (! $for instanceof Document) {
            return new DocumentBuilder($this, $kind, $for, $currency === null ? $this->entity->baseCurrency() : Currency::of($currency));
        }

        $this->assertOwn($for);

        if ($for->kind !== $kind->original() || ($currency !== null && Currency::of($currency)->code !== $for->currency)) {
            throw new InvalidDocument("A {$kind->value} cannot be made for document [{$for->number}] in that currency or of that kind.", ['document' => $for->id]);
        }

        return new DocumentBuilder($this, $kind, (new Party($for->party_type, $for->party_id))->reference(), Currency::of($for->currency), $for);
    }

    /**
     * @param  non-empty-list<array{CarbonImmutable, int|string}>  $installments
     */
    private function write(DocumentRequest $request, CalculatedDocument $amounts, array $installments): Document
    {
        $this->assertNewReference($request);
        $original = $this->takeBack($request, $amounts->total);
        $rate = $original === null ? $this->rate($request) : ExchangeRate::of($request->currency, $this->entity->baseCurrency(), $original->exchange_rate, $request->date);

        if ($request->kind === DocumentKind::Invoice && ! $request->ignoresCreditLimit) {
            $this->limits->assertRoomFor($request->party, $rate->convert($amounts->total));
        }

        $document = Document::query()->create([
            'entity_id' => $this->entity->id,
            'kind' => $request->kind,
            'number' => $this->numbers->next($request->kind->value, $request->date),
            'party_type' => $request->party->getMorphClass(),
            'party_id' => (string) $request->party->getKey(),
            'issued_on' => $request->date,
            'due_on' => $installments[count($installments) - 1][0],
            'currency' => $request->currency->code,
            'exchange_rate' => $rate->toDecimal(),
            'prices_include_tax' => $request->pricesIncludeTax,
            'net' => $amounts->net->minor,
            'tax' => $amounts->tax->minor,
            'total' => $amounts->total->minor,
            'original_id' => $original?->id,
            'reference' => $request->reference,
            'reference_key' => $request->referenceKey(),
            'memo' => $request->memo,
            'source_type' => $request->source?->getMorphClass(),
            'source_id' => $request->source === null ? null : (string) $request->source->getKey(),
            'idempotency_key' => $request->idempotencyKey,
            'fingerprint' => $request->idempotencyKey === null ? null : $request->fingerprint(),
        ]);

        $entry = $this->postEntry($document, $request, $amounts, $installments, $rate);
        $document->update(['entry_id' => $entry->id]);

        if ($original !== null) {
            $this->settleOriginal($entry, $original);
        }

        $this->audit->record($this->entity->id, 'document.issued', $document, ['number' => $document->number, 'total' => (string) $amounts->total]);

        return $document;
    }

    /**
     * @param  non-empty-list<array{CarbonImmutable, int|string}>  $installments
     */
    private function postEntry(Document $document, DocumentRequest $request, CalculatedDocument $amounts, array $installments, ExchangeRate $rate): JournalEntry
    {
        [$partySide, $otherSide] = $request->kind->partySide() === Side::Debit ? ['debit', 'credit'] : ['credit', 'debit'];
        $reference = $request->reference ?? $document->number;

        // One share per line and one per tax that has its own account.
        $shares = [];

        foreach ($amounts->lines as $index => $line) {
            $shares["line:{$index}"] = $line->amounts->net;
        }

        foreach ($amounts->taxes as $taxId => $tax) {
            if ($this->taxRole($request, $tax['applied']->tax) !== null) {
                $shares["tax:{$taxId}"] = $tax['amount'];

                continue;
            }

            foreach ($amounts->lines as $index => $line) {
                if (isset($line->amounts->taxes[$taxId])) {
                    $shares["line:{$index}"] = $shares["line:{$index}"]->plus($line->amounts->taxes[$taxId]['amount']);
                }
            }
        }

        // The total is converted once and shared out, so that the entry
        // balances to the last minor unit of the base currency.
        $total = $rate->convert($amounts->total);
        $values = $total->allocate(array_map(fn (Money $share): int => $share->minor, $shares));

        $entry = (new JournalBuilder($this->ledger, (string) config('accounting.finance.journals.documents')))
            ->on($request->date)
            ->memo($request->memo ?? $document->number)
            ->source($document)
            ->allowControlAccounts();

        $partyAccount = $this->roles->resolveControl($request->kind->partyRole());
        $ratios = array_column($installments, 1);
        [$parts, $partValues] = [$amounts->total->allocate($ratios), $total->allocate($ratios)];

        foreach ($installments as $index => [$dueOn]) {
            if ($parts[$index]->isPositive()) {
                $entry->{$partySide}($partyAccount, $parts[$index], $request->party, base: $partValues[$index], dueOn: $dueOn, reference: $reference);
            }
        }

        foreach ($amounts->lines as $index => $line) {
            $account = $this->account($request, $line->input);

            DocumentLine::query()->create([
                'document_id' => $document->id,
                'position' => $index + 1,
                'account_id' => $account->id,
                'description' => $line->input->description,
                'quantity' => $line->input->quantity,
                'unit_price' => $line->input->unitPrice,
                'discount' => $line->discount->minor,
                'net' => $line->amounts->net->minor,
                'tax' => $line->amounts->tax()->minor,
            ]);

            if ($shares["line:{$index}"]->isPositive()) {
                $entry->{$otherSide}($account, $shares["line:{$index}"], $request->party, base: $values["line:{$index}"], description: $line->input->description, dimensions: $line->input->dimensions, reference: $reference);
            }
        }

        foreach ($amounts->taxes as $taxId => $tax) {
            $role = $this->taxRole($request, $tax['applied']->tax);

            DocumentTax::query()->create([
                'document_id' => $document->id,
                'tax_id' => $taxId,
                'percent' => $tax['applied']->percent,
                'is_recoverable' => $role !== null,
                'taxable' => $tax['taxable']->minor,
                'amount' => $tax['amount']->minor,
                'base_taxable' => $rate->convert($tax['taxable'])->minor,
                'base_amount' => ($values["tax:{$taxId}"] ?? $rate->convert($tax['amount']))->minor,
            ]);

            if ($role !== null && $tax['amount']->isPositive()) {
                $entry->{$otherSide}($role, $tax['amount'], $request->party, base: $values["tax:{$taxId}"], description: $tax['applied']->tax->displayName(), reference: $reference);
            }
        }

        return $entry->post();
    }

    private function taxRole(DocumentRequest $request, Models\Tax $tax): ?string
    {
        return $request->kind->isSale() ? $tax->sales_role : $tax->purchase_role;
    }

    private function account(DocumentRequest $request, DocumentLineInput $line): Account
    {
        if ($line->account instanceof Account) {
            return $this->accounts->resolve($line->account);
        }

        $role = $line->account ?? $request->kind->lineRole()
            ?? throw new InvalidDocument("Line [{$line->description}] of a purchase needs an account.", ['line' => $line->description]);

        return $this->roles->resolve($role, $line->context);
    }

    /**
     * Counts a note against its original, which it cannot exceed.
     */
    private function takeBack(DocumentRequest $request, Money $total): ?Document
    {
        if ($request->original === null) {
            return null;
        }

        $original = $this->current($request->original);
        $left = $original->totalMoney()->minus(Money::ofMinor($original->credited, $original->currency));

        $problem = match (true) {
            $request->rate !== null => 'it takes the exchange rate of the original',
            $total->compareTo($left) > 0 => "only {$left} of the original is left",
            $request->date->isBefore($original->issued_on) => 'it is dated before the original',
            default => null,
        };

        if ($problem !== null) {
            throw new InvalidDocument("The note cannot be issued for [{$original->number}]: {$problem}.", ['document' => $original->id]);
        }

        $original->update(['credited' => $original->credited + $total->minor]);

        return $original;
    }

    private function settleOriginal(JournalEntry $entry, Document $original): void
    {
        foreach ($this->items->behind($entry) as $note) {
            foreach ($this->items->behind($original->entry) as $item) {
                [$note, $item] = [$this->items->lock($note), $this->items->lock($item)];

                if ($note->isOpen() && $item->isOpen()) {
                    $this->items->settle($note, $item, on: $entry->entry_date);
                }
            }
        }
    }

    /**
     * @return non-empty-list<array{CarbonImmutable, int|string}> sorted by date
     */
    private function installments(DocumentRequest $request): array
    {
        $installments = [];

        foreach ($request->installments as $date => $share) {
            $installments[] = [$dueOn = LedgerDate::parse((string) $date), $share];

            if ($dueOn->isBefore($request->date)) {
                throw new InvalidDocument("The document cannot be due on {$dueOn->format('Y-m-d')}, before its own date.", ['due_on' => $dueOn->format('Y-m-d')]);
            }
        }

        usort($installments, fn (array $one, array $other): int => $one[0] <=> $other[0]);

        return $installments === [] ? throw new InvalidDocument('A document needs a due date.') : $installments;
    }

    private function rate(DocumentRequest $request): ExchangeRate
    {
        [$from, $to] = [$request->currency, $this->entity->baseCurrency()];

        return match (true) {
            $request->rate instanceof ExchangeRate => $request->rate,
            $request->rate !== null => ExchangeRate::of($from, $to, $request->rate, $request->date),
            default => $this->rates->find($this->entity, $from, $to, $request->date),
        };
    }

    /**
     * @param  bool  $lock  reads past the snapshot of the host transaction
     */
    private function assertNewReference(DocumentRequest $request, bool $lock = false): void
    {
        $key = $request->referenceKey();

        if ($key === null) {
            return;
        }

        $taken = Document::query()
            ->where('entity_id', $this->entity->id)
            ->where('reference_key', $key)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();

        if ($taken !== null) {
            throw new DuplicateReference("The supplier's {$request->kind->value} [{$request->reference}] was already entered.", ['reference' => $request->reference]);
        }
    }

    private function assertOwn(Document $document): void
    {
        if ($document->entity_id !== $this->entity->id) {
            throw new EntityMismatch("The document does not belong to entity [{$this->entity->code}].", ['entity' => $this->entity->code, 'document' => $document->id]);
        }
    }

    private function current(Document $document): Document
    {
        $document = Document::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();

        return $document->isVoided()
            ? throw new DocumentVoided("Document [{$document->number}] is void.", ['document' => $document->id])
            : $document;
    }

    private function existing(DocumentRequest $request, bool $lock = false): ?Document
    {
        if ($request->idempotencyKey === null) {
            return null;
        }

        $document = Document::query()
            ->where('entity_id', $this->entity->id)
            ->where('idempotency_key', $request->idempotencyKey)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();

        if ($document !== null && $document->fingerprint !== $request->fingerprint()) {
            throw new IdempotencyConflict(
                "The idempotency key [{$request->idempotencyKey}] was already used for a different document.",
                ['key' => $request->idempotencyKey, 'document' => $document->id],
            );
        }

        return $document;
    }
}
