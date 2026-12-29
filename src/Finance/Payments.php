<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Rates\RateFinder;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\IdempotencyConflict;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidPayment;
use MohamedMoussaSoli\Accounting\Exceptions\PaymentVoided;
use MohamedMoussaSoli\Accounting\Finance\Models\Cheque;
use MohamedMoussaSoli\Accounting\Finance\Models\Payment;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\ChartOfAccounts;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Ledger;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Periods;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;
use MohamedMoussaSoli\Accounting\Subledger\Models\OpenItem;
use MohamedMoussaSoli\Accounting\Subledger\OpenItems;

/**
 * Money from and to customers and suppliers, and what it settles.
 */
final readonly class Payments
{
    public function __construct(
        private Entity $entity,
        private Ledger $ledger,
        private ChartOfAccounts $accounts,
        private AccountRoles $roles,
        private Periods $periods,
        private OpenItems $items,
        private PaymentPlanner $planner,
        private RateFinder $rates,
        private Numbering $numbers,
        private Sequences $sequences,
        private FeatureManager $features,
        private AuditLog $audit,
    ) {}

    public function receive(Model $customer, Money $amount): PaymentBuilder
    {
        return new PaymentBuilder($this, PaymentKind::Receipt, $customer, $amount);
    }

    public function pay(Model $supplier, Money $amount): PaymentBuilder
    {
        return new PaymentBuilder($this, PaymentKind::Payment, $supplier, $amount);
    }

    /**
     * Gives a customer money back, for a credit note or an advance.
     */
    public function refundTo(Model $customer, Money $amount): PaymentBuilder
    {
        return new PaymentBuilder($this, PaymentKind::CustomerRefund, $customer, $amount);
    }

    public function refundFrom(Model $supplier, Money $amount): PaymentBuilder
    {
        return new PaymentBuilder($this, PaymentKind::SupplierRefund, $supplier, $amount);
    }

    /**
     * Posts one entry for the money, what it settles, the exchange difference
     * and any advance, and then matches the items.
     */
    public function post(PaymentRequest $request): Payment
    {
        $existing = $this->existing($request);

        if ($existing !== null) {
            return $existing;
        }

        $this->features->ensure('payments');
        $this->features->ensure($request->kind->feature());
        $funds = $this->funds($request);

        try {
            return DB::transaction(function () use ($request, $funds): Payment {
                $this->sequences->lockLedger($this->entity);

                return $this->existing($request) ?? $this->write($request, $funds);
            });
        } catch (UniqueConstraintViolationException $exception) {
            return $this->existing($request, lock: true) ?? throw $exception;
        }
    }

    /**
     * After a mistake or a returned transfer: opens everything it settled again
     * and reverses its entry. A payment by cheque ends with its cheque.
     */
    public function void(Payment $payment, DateTimeInterface|string|null $on = null): Payment
    {
        if ($payment->entity_id !== $this->entity->id) {
            throw new EntityMismatch("The payment does not belong to entity [{$this->entity->code}].", ['entity' => $this->entity->code, 'payment' => $payment->id]);
        }

        return DB::transaction(function () use ($payment, $on): Payment {
            $this->sequences->lockLedger($this->entity);
            $payment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->isVoided()) {
                throw new PaymentVoided("Payment [{$payment->number}] is already void.", ['payment' => $payment->id]);
            }

            $cheque = Cheque::query()->whereNotNull('live_key')
                ->where(fn ($query) => $query->where('payment_id', $payment->id)->orWhere('endorsement_id', $payment->id))
                ->first();

            if ($cheque !== null) {
                throw new InvalidPayment("Payment [{$payment->number}] was made by cheque [{$cheque->number}]. Say what became of the cheque instead.", ['payment' => $payment->id, 'cheque' => $cheque->id]);
            }

            $date = $on === null ? $this->periods->openDay($payment->paid_on) : LedgerDate::parse($on);

            $this->items->release($payment->entry, $date);
            $payment->update(['voided_on' => $date]);
            $this->ledger->reverse($payment->entry, $date, "Void of {$payment->number}");
            $this->audit->record($this->entity->id, 'payment.voided', $payment, ['number' => $payment->number]);

            return $payment;
        });
    }

    private function write(PaymentRequest $request, Money $funds): Payment
    {
        $account = is_string($request->account) ? $this->roles->resolve($request->account) : $this->accounts->resolve($request->account);
        [$settlements, $left] = $this->planner->plan($request, $funds);

        $payment = Payment::query()->create([
            'entity_id' => $this->entity->id,
            'kind' => $request->kind,
            'number' => $this->numbers->next($request->kind->value, $request->date),
            'party_type' => $request->party->getMorphClass(),
            'party_id' => (string) $request->party->getKey(),
            'account_id' => $account->id,
            'paid_on' => $request->date,
            'currency' => $request->amount->currency->code,
            'amount' => $request->amount->minor,
            'settled_amount' => $funds->minor,
            'reference' => $request->reference,
            'memo' => $request->memo,
            'source_type' => $request->source?->getMorphClass(),
            'source_id' => $request->source === null ? null : (string) $request->source->getKey(),
            'idempotency_key' => $request->idempotencyKey,
            'fingerprint' => $request->idempotencyKey === null ? null : $request->fingerprint(),
        ]);

        $entry = $this->postEntry($payment, $request, $account, $settlements, $left);
        $payment->update(['entry_id' => $entry->id]);
        $items = $this->items->ofEntry($entry);

        foreach ($settlements as $index => $settlement) {
            /** @var OpenItem $paid its account had items before, so it still keeps them */
            $paid = $items->get($index + 1);

            [$debit, $credit] = $request->kind->settles() === Side::Debit ? [$settlement->item, $paid] : [$paid, $settlement->item];
            $this->items->match($debit, $credit, $settlement->amount, $request->date->max($settlement->item->posted_on));
        }

        $this->audit->record($this->entity->id, 'payment.posted', $payment, ['number' => $payment->number, 'amount' => (string) $request->amount]);

        return $payment;
    }

    /**
     * What it settles comes first, so that a line can be found by its number.
     *
     * @param  list<PlannedSettlement>  $settlements
     */
    private function postEntry(Payment $payment, PaymentRequest $request, Account $account, array $settlements, Money $left): JournalEntry
    {
        [$moneySide, $partySide] = $request->kind->isIncoming() ? ['debit', 'credit'] : ['credit', 'debit'];
        $rate = $this->rate($request);
        $base = $rate->convert($request->amount);

        foreach ($request->deductions as $deduction) {
            $base = $base->plus($rate->convert($deduction->amount));
        }

        // Shared out, so that the entry balances to the last minor unit.
        $values = $base->allocate([...array_map(fn (PlannedSettlement $settlement): int => $settlement->paying->minor, $settlements), $left->minor]);

        $entry = (new JournalBuilder($this->ledger, (string) config('accounting.finance.journals.payments')))
            ->on($request->date)
            ->memo($request->memo ?? "{$payment->number}".($request->reference === null ? '' : " ({$request->reference})"))
            ->source($payment)
            ->allowControlAccounts();

        [$gain, $loss] = [Money::zero($base->currency), Money::zero($base->currency)];

        foreach ($settlements as $index => $settlement) {
            $entry->{$partySide}($settlement->item->account, $settlement->amount, $request->party, base: $settlement->carried, reference: $settlement->item->reference ?? $request->reference);

            $difference = $values[$index]->minus($settlement->carried);
            $difference = $request->kind->isIncoming() ? $difference : $difference->negated();
            [$gain, $loss] = $difference->isPositive() ? [$gain->plus($difference), $loss] : [$gain, $loss->minus($difference)];
        }

        if ($left->isPositive()) {
            $advances = $request->kind->advanceRole() ?? throw new InvalidPayment("A refund must settle something in full, {$left} is left.", ['left' => (string) $left]);
            $entry->{$partySide}($this->roles->resolveControl($advances), $left, $request->party, base: $values[count($settlements)], reference: $request->reference ?? $payment->number);
        }

        $entry->{$moneySide}($account, $request->amount, rate: $rate, reference: $request->reference);

        foreach ($request->deductions as $deduction) {
            $entry->{$moneySide}($deduction->account, $deduction->amount, $request->party, rate: $rate, description: $deduction->description, dimensions: $deduction->dimensions, reference: $request->reference);
        }

        if ($gain->isPositive()) {
            $entry->credit(AccountRoles::EXCHANGE_GAIN, $gain);
        }

        if ($loss->isPositive()) {
            $entry->debit(AccountRoles::EXCHANGE_LOSS, $loss);
        }

        return $entry->post();
    }

    private function rate(PaymentRequest $request): ExchangeRate
    {
        [$from, $to] = [$request->amount->currency, $this->entity->baseCurrency()];

        return match (true) {
            $request->rate instanceof ExchangeRate => $request->rate,
            $request->rate !== null => ExchangeRate::of($from, $to, $request->rate, $request->date),
            default => $this->rates->find($this->entity, $from, $to, $request->date),
        };
    }

    /**
     * What the payment settles: the money that moved and what was held back.
     */
    private function funds(PaymentRequest $request): Money
    {
        if ($request->party->getKey() === null) {
            throw new InvalidPayment('The party of a payment must be saved first.', ['model' => $request->party::class]);
        }

        $funds = $request->amount;

        foreach ([$request->amount, ...array_map(fn (PaymentDeduction $deduction): Money => $deduction->amount, $request->deductions)] as $index => $amount) {
            if (! $amount->isPositive()) {
                throw new InvalidPayment("Every amount of a payment must be above zero, [{$amount}] given.");
            }

            if (! $amount->currency->is($funds->currency)) {
                throw new CurrencyMismatch("Deductions must be in the currency of the payment, {$funds->currency->code}.", ['expected' => $funds->currency->code, 'actual' => $amount->currency->code]);
            }

            $funds = $index === 0 ? $funds : $funds->plus($amount);
        }

        return $funds;
    }

    private function existing(PaymentRequest $request, bool $lock = false): ?Payment
    {
        if ($request->idempotencyKey === null) {
            return null;
        }

        $payment = Payment::query()
            ->where('entity_id', $this->entity->id)
            ->where('idempotency_key', $request->idempotencyKey)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();

        if ($payment !== null && $payment->fingerprint !== $request->fingerprint()) {
            throw new IdempotencyConflict(
                "The idempotency key [{$request->idempotencyKey}] was already used for a different payment.",
                ['key' => $request->idempotencyKey, 'payment' => $payment->id],
            );
        }

        return $payment;
    }
}
