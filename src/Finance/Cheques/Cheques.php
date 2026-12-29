<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Cheques;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Contracts\ActorResolver;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\IdempotencyConflict;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidCheque;
use MohamedMoussaSoli\Accounting\Finance\BaseRates;
use MohamedMoussaSoli\Accounting\Finance\Models\Cheque;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\Models\Payment;
use MohamedMoussaSoli\Accounting\Finance\PaymentBuilder;
use MohamedMoussaSoli\Accounting\Finance\PaymentKind;
use MohamedMoussaSoli\Accounting\Finance\Payments;
use MohamedMoussaSoli\Accounting\Finance\Treasury\MoneyAccounts;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Ledger;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;

/**
 * Cheques in and out. A cheque settles what it pays for on the day it changes
 * hands, and waits on the notes_receivable or notes_payable role until the
 * bank pays it. When it bounces, everything it settled is open again.
 */
final readonly class Cheques
{
    public function __construct(
        private Entity $entity,
        private Ledger $ledger,
        private Payments $payments,
        private MoneyAccounts $accounts,
        private BaseRates $rates,
        private Sequences $sequences,
        private FeatureManager $features,
        private AuditLog $audit,
        private ActorResolver $actors,
    ) {}

    /**
     * A cheque from a customer.
     */
    public function receive(Model $customer, Money $amount): ChequeBuilder
    {
        return new ChequeBuilder($this, PaymentKind::Receipt, $this->payments->receive($customer, $amount));
    }

    /**
     * A cheque to a supplier.
     */
    public function issue(Model $supplier, Money $amount): ChequeBuilder
    {
        return new ChequeBuilder($this, PaymentKind::Payment, $this->payments->pay($supplier, $amount));
    }

    /**
     * A cheque that gives a customer money back.
     */
    public function refundTo(Model $customer, Money $amount): ChequeBuilder
    {
        return new ChequeBuilder($this, PaymentKind::CustomerRefund, $this->payments->refundTo($customer, $amount));
    }

    /**
     * A cheque from a supplier who gives money back.
     */
    public function refundFrom(Model $supplier, Money $amount): ChequeBuilder
    {
        return new ChequeBuilder($this, PaymentKind::SupplierRefund, $this->payments->refundFrom($supplier, $amount));
    }

    public function post(ChequeRequest $request): Cheque
    {
        $key = null;

        try {
            return DB::transaction(function () use ($request, &$key): Cheque {
                $this->sequences->lockLedger($this->entity);
                $drawnOn = $this->drawnOn($request);
                $payment = $request->payment->through($request->direction()->role())->reference($request->number)->post();

                if (! $payment->wasRecentlyCreated) {
                    return $this->same($payment, $request, $drawnOn);
                }

                $this->features->ensure('cheques');

                if ($drawnOn !== null) {
                    $this->assertCurrency($drawnOn, $payment->money());
                }

                $key = $this->liveKey($request, $payment, $drawnOn);

                return $this->duplicate($key, $request->number) === null
                    ? $this->create($request, $payment, $drawnOn, $key)
                    : throw $this->duplicate($key, $request->number);
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->duplicate($key, $request->number, lock: true) ?? $exception;
        }
    }

    /**
     * Hands an incoming cheque to the bank for collection. The books change
     * when the bank pays.
     *
     * @param  MoneyAccount|Account|string  $bank  or the name of an account role
     */
    public function deposit(Cheque $cheque, MoneyAccount|Account|string $bank, DateTimeInterface|string $on): Cheque
    {
        return $this->step($cheque, $on, [ChequeStatus::Received], function (Cheque $cheque, CarbonImmutable $date) use ($bank): Cheque {
            $bank = $this->accounts->get($bank);

            if (! $bank->isBank()) {
                throw new InvalidCheque("Cheque [{$cheque->number}] can only be deposited in a bank account.", ['cheque' => $cheque->id]);
            }

            $this->assertCurrency($bank, $cheque->money());

            return $this->become($cheque, ChequeStatus::Deposited, $date, changes: ['money_account_id' => $bank->id]);
        });
    }

    /**
     * The money of an incoming cheque arrived.
     *
     * @param  MoneyAccount|Account|string|null  $into  where, when it was not deposited first
     * @param  Money|null  $fee  what the bank kept
     * @param  ExchangeRate|string|null  $rate  base currency units per one unit of the cheque's currency
     */
    public function collect(
        Cheque $cheque,
        DateTimeInterface|string $on,
        MoneyAccount|Account|string|null $into = null,
        ?Money $fee = null,
        ExchangeRate|string|null $rate = null,
    ): Cheque {
        return $this->step($cheque, $on, [ChequeStatus::Received, ChequeStatus::Deposited], function (Cheque $cheque, CarbonImmutable $date) use ($into, $fee, $rate): Cheque {
            return $this->pay($cheque, ChequeStatus::Collected, $this->accountOf($cheque, $into), $date, $fee, $rate);
        });
    }

    /**
     * Our bank paid an outgoing cheque.
     *
     * @param  Money|null  $fee  what the bank took on top
     * @param  ExchangeRate|string|null  $rate  base currency units per one unit of the cheque's currency
     */
    public function clear(Cheque $cheque, DateTimeInterface|string $on, ?Money $fee = null, ExchangeRate|string|null $rate = null): Cheque
    {
        return $this->step($cheque, $on, [ChequeStatus::Issued], fn (Cheque $cheque, CarbonImmutable $date): Cheque => $this->pay($cheque, ChequeStatus::Cleared, $this->accountOf($cheque), $date, $fee, $rate));
    }

    /**
     * Pays a supplier with a cheque of a customer.
     *
     * @param  (Closure(PaymentBuilder): mixed)|null  $settle  says what it settles, such as fn ($payment) => $payment->against($bill)
     */
    public function endorse(Cheque $cheque, Model $supplier, DateTimeInterface|string $on, ?Closure $settle = null): Cheque
    {
        return $this->step($cheque, $on, [ChequeStatus::Received], function (Cheque $cheque, CarbonImmutable $date) use ($supplier, $settle): Cheque {
            $payment = $this->payments->pay($supplier, $cheque->money());

            if ($settle !== null) {
                $settle($payment);
            }

            // At what the cheque is carried at, so that nothing stays behind.
            $payment = $payment->on($date)
                ->through($cheque->payment->account)
                ->rate(ExchangeRate::implied($cheque->money(), $this->carried($cheque), $date))
                ->reference($cheque->number)
                ->post();

            return $this->become($cheque, ChequeStatus::Endorsed, $date, $payment->entry, ['endorsement_id' => $payment->id]);
        });
    }

    /**
     * The bank refused it, even after it was paid or passed on. Whatever it
     * settled is open again, for the customer and for the supplier.
     *
     * @param  Money|null  $fee  what the bank charged us for it
     */
    public function bounce(Cheque $cheque, DateTimeInterface|string $on, ?Money $fee = null): Cheque
    {
        $from = [ChequeStatus::Received, ChequeStatus::Deposited, ChequeStatus::Collected, ChequeStatus::Endorsed, ChequeStatus::Issued, ChequeStatus::Cleared];

        return $this->step($cheque, $on, $from, function (Cheque $cheque, CarbonImmutable $date) use ($fee): Cheque {
            $charged = $fee === null ? null : $this->accountOf($cheque);
            $cheque = $this->end($cheque, ChequeStatus::Bounced, $date);

            if ($fee !== null && $charged !== null) {
                $this->assertFee($cheque, $charged, $fee);
                $entry = $this->journal($cheque, $date, "Bounced cheque {$cheque->number}")
                    ->debit('bank_charges', $fee, reference: $cheque->number)
                    ->credit($charged->account, $fee, reference: $cheque->number)
                    ->post();
                $cheque->events()->where('status', ChequeStatus::Bounced)->firstOrFail()->update(['entry_id' => $entry->id]);
            }

            return $cheque;
        });
    }

    /**
     * Gives an incoming cheque back to whoever wrote it. What it settled is
     * open again.
     */
    public function giveBack(Cheque $cheque, DateTimeInterface|string $on): Cheque
    {
        return $this->step($cheque, $on, [ChequeStatus::Received], fn (Cheque $cheque, CarbonImmutable $date): Cheque => $this->end($cheque, ChequeStatus::Returned, $date));
    }

    /**
     * Takes back an outgoing cheque that the bank has not paid. What it settled
     * is open again.
     */
    public function cancel(Cheque $cheque, DateTimeInterface|string $on): Cheque
    {
        return $this->step($cheque, $on, [ChequeStatus::Issued], fn (Cheque $cheque, CarbonImmutable $date): Cheque => $this->end($cheque, ChequeStatus::Cancelled, $date));
    }

    /**
     * Undoes the way it went since it was received or issued, such as when it
     * comes back from the bank or a supplier unpaid but still good, or when a
     * step was entered by mistake.
     */
    public function reopen(Cheque $cheque, DateTimeInterface|string $on): Cheque
    {
        return $this->step($cheque, $on, [ChequeStatus::Deposited, ChequeStatus::Collected, ChequeStatus::Endorsed, ChequeStatus::Cleared], function (Cheque $cheque, CarbonImmutable $date): Cheque {
            [$paid, $endorsement] = [$cheque->paidEntry, $cheque->endorsement];
            $changes = ['endorsement_id' => null, 'paid_entry_id' => null] + ($cheque->direction === ChequeDirection::Incoming ? ['money_account_id' => null] : []);
            $cheque = $this->become($cheque, $cheque->direction->start(), $date, changes: $changes);
            $this->takeBack($cheque, $date, $paid, $endorsement);

            return $cheque;
        });
    }

    /**
     * Cheques whose money still has to move, first due first.
     *
     * @param  DateTimeInterface|string|null  $dueBy  only what is due until that day
     * @return Collection<int, Cheque>
     */
    public function open(?ChequeDirection $direction = null, DateTimeInterface|string|null $dueBy = null): Collection
    {
        return Cheque::query()->open()
            ->with('payment')
            ->where('entity_id', $this->entity->id)
            ->when($direction, fn ($query) => $query->where('direction', $direction))
            ->when($dueBy, fn ($query) => $query->where('due_on', '<=', LedgerDate::parse($dueBy ?? '')->format('Y-m-d')))
            ->orderBy('due_on')
            ->orderBy('id')
            ->get();
    }

    private function create(ChequeRequest $request, Payment $payment, ?MoneyAccount $drawnOn, string $key): Cheque
    {
        $held = JournalLine::query()->where('entry_id', $payment->entry_id)->where('account_id', $payment->account_id);

        $cheque = Cheque::query()->create([
            'entity_id' => $this->entity->id,
            'direction' => $request->direction(),
            'status' => $request->direction()->start(),
            'number' => $request->number,
            'bank' => $request->bank,
            'due_on' => $request->dueOn ?? $payment->paid_on,
            'base_amount' => abs((int) $held->sum('base_debit') - (int) $held->sum('base_credit')),
            'payment_id' => $payment->id,
            'money_account_id' => $drawnOn?->id,
            'changed_on' => $payment->paid_on,
            'live_key' => $key,
        ]);

        return $this->become($cheque, $cheque->status, $payment->paid_on, $payment->entry);
    }

    /**
     * Moves the money between the bank and the account that held the cheque.
     */
    private function pay(Cheque $cheque, ChequeStatus $status, MoneyAccount $account, CarbonImmutable $date, ?Money $fee, ExchangeRate|string|null $rate): Cheque
    {
        $this->assertCurrency($account, $cheque->money());
        $rate = $this->rates->of($cheque->money()->currency, $rate, $date);
        [$worth, $carried] = [$rate->convert($cheque->money()), $this->carried($cheque)];
        [$debited, $credited, $gain] = $status === ChequeStatus::Collected
            ? [[$account->account, $worth], [$cheque->payment->account, $carried], $worth->minus($carried)]
            : [[$cheque->payment->account, $carried], [$account->account, $worth], $carried->minus($worth)];

        $entry = $this->journal($cheque, $date, "Cheque {$cheque->number} {$status->value}")
            ->debit($debited[0], $cheque->money(), base: $debited[1], reference: $cheque->number)
            ->credit($credited[0], $cheque->money(), base: $credited[1], reference: $cheque->number);

        if ($gain->isPositive()) {
            $entry->credit(AccountRoles::EXCHANGE_GAIN, $gain);
        }

        if ($gain->isNegative()) {
            $entry->debit(AccountRoles::EXCHANGE_LOSS, $gain->abs());
        }

        if ($fee !== null) {
            $this->assertFee($cheque, $account, $fee);
            $entry->debit('bank_charges', $fee, rate: $rate, reference: $cheque->number)->credit($account->account, $fee, rate: $rate, reference: $cheque->number);
        }

        return $this->become($cheque, $status, $date, $entry = $entry->post(), ['money_account_id' => $account->id, 'paid_entry_id' => $entry->id]);
    }

    /**
     * The cheque is over, and what it settled is open again.
     */
    private function end(Cheque $cheque, ChequeStatus $status, CarbonImmutable $date): Cheque
    {
        [$paid, $endorsement] = [$cheque->paidEntry, $cheque->endorsement];
        $cheque = $this->become($cheque, $status, $date, changes: ['live_key' => null, 'paid_entry_id' => null]);
        $this->takeBack($cheque, $date, $paid, $endorsement);
        $this->payments->void($cheque->payment, $date);

        return $cheque;
    }

    private function takeBack(Cheque $cheque, CarbonImmutable $date, ?JournalEntry $paid, ?Payment $endorsement): void
    {
        if ($paid !== null) {
            $this->ledger->reverse($paid, $date, "Cheque {$cheque->number} {$cheque->status->value}");
        }

        if ($endorsement !== null) {
            $this->payments->void($endorsement, $date);
        }
    }

    /**
     * Runs a step on the cheque as it is now, under the ledger lock.
     *
     * @param  list<ChequeStatus>  $from  the statuses the step can start from
     * @param  Closure(Cheque, CarbonImmutable): Cheque  $step
     */
    private function step(Cheque $cheque, DateTimeInterface|string $on, array $from, Closure $step): Cheque
    {
        if ($cheque->entity_id !== $this->entity->id) {
            throw new EntityMismatch("The cheque does not belong to entity [{$this->entity->code}].", ['entity' => $this->entity->code, 'cheque' => $cheque->id]);
        }

        $date = LedgerDate::parse($on);

        return DB::transaction(function () use ($cheque, $date, $from, $step): Cheque {
            $this->sequences->lockLedger($this->entity);
            $cheque = $this->sequences->lockRow($cheque);

            if (! in_array($cheque->status, $from, true)) {
                throw new InvalidCheque("Cheque [{$cheque->number}] is {$cheque->status->value}, so that cannot be done with it.", ['cheque' => $cheque->id, 'status' => $cheque->status->value]);
            }

            if ($date->isBefore($cheque->changed_on)) {
                throw new InvalidCheque("Cheque [{$cheque->number}] became {$cheque->status->value} on {$cheque->changed_on->format('Y-m-d')}, after {$date->format('Y-m-d')}.", ['cheque' => $cheque->id, 'date' => $date->format('Y-m-d')]);
            }

            // Payments it had are void by now, so whoever asks gets them anew.
            return $step($cheque, $date)->unsetRelations();
        });
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function become(Cheque $cheque, ChequeStatus $status, CarbonImmutable $date, ?JournalEntry $entry = null, array $changes = []): Cheque
    {
        $cheque->update(['status' => $status, 'changed_on' => $date] + $changes);
        $cheque->events()->create(['status' => $status, 'happened_on' => $date, 'entry_id' => $entry?->id, 'created_by' => $this->actors->actorId()]);
        $this->audit->record($this->entity->id, "cheque.{$status->value}", $cheque, ['number' => $cheque->number, 'amount' => (string) $cheque->money()]);

        return $cheque;
    }

    private function drawnOn(ChequeRequest $request): ?MoneyAccount
    {
        if ($request->direction() === ChequeDirection::Incoming) {
            return $request->drawnOn === null ? null : throw new InvalidCheque('Only a cheque of ours is drawn on one of our accounts. Say where an incoming one goes when it is deposited.');
        }

        $account = $this->accounts->get($request->drawnOn ?? throw new InvalidCheque('A cheque needs the bank account it is drawn on.'));

        return $account->isBank() ? $account : throw new InvalidCheque('A cheque can only be drawn on a bank account.', ['account' => $account->account->code]);
    }

    private function accountOf(Cheque $cheque, MoneyAccount|Account|string|null $given = null): MoneyAccount
    {
        return $given !== null ? $this->accounts->get($given) : $cheque->moneyAccount ?? throw new InvalidCheque(
            "Cheque [{$cheque->number}] was not deposited, so say which account it is about.",
            ['cheque' => $cheque->id],
        );
    }

    private function carried(Cheque $cheque): Money
    {
        return Money::ofMinor($cheque->base_amount, $this->entity->baseCurrency());
    }

    private function assertCurrency(MoneyAccount $account, Money $money): void
    {
        if (! $money->currency->is($account->holds())) {
            throw new CurrencyMismatch("The account of the cheque holds {$account->currency}, not {$money->currency->code}.", ['expected' => $account->currency, 'actual' => $money->currency->code]);
        }
    }

    private function assertFee(Cheque $cheque, MoneyAccount $account, Money $fee): void
    {
        if (! $fee->isPositive() || ! $fee->currency->is($account->holds())) {
            throw new InvalidCheque("The bank charge must be above zero and in {$account->currency}, [{$fee}] given.", ['cheque' => $cheque->id]);
        }
    }

    /**
     * The same party cannot have two cheques of one number and bank under way,
     * and neither can one of our bank accounts.
     */
    private function liveKey(ChequeRequest $request, Payment $payment, ?MoneyAccount $drawnOn): string
    {
        return hash('sha256', json_encode($drawnOn === null
            ? [$payment->party_type, $payment->party_id, mb_strtolower(trim($request->bank ?? '')), $request->number]
            : [$drawnOn->id, $request->number], JSON_THROW_ON_ERROR));
    }

    private function duplicate(?string $key, string $number, bool $lock = false): ?InvalidCheque
    {
        $other = Cheque::query()
            ->where('entity_id', $this->entity->id)
            ->where('live_key', $key ?? '')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();

        return $other === null ? null : new InvalidCheque("Cheque [{$number}] was already entered.", ['cheque' => $other->id]);
    }

    /**
     * A retry gets the first cheque back, unless it is about another one.
     */
    private function same(Payment $payment, ChequeRequest $request, ?MoneyAccount $drawnOn): Cheque
    {
        $cheque = Cheque::query()->where('payment_id', $payment->id)->lockForUpdate()->first();
        $dueOn = $request->dueOn ?? $payment->paid_on;

        if ($cheque === null || [$cheque->number, $cheque->bank, $cheque->due_on->format('Y-m-d')] !== [$request->number, $request->bank, $dueOn->format('Y-m-d')]
            || ($drawnOn !== null && $cheque->money_account_id !== $drawnOn->id)) {
            throw new IdempotencyConflict('The idempotency key was already used for something else than this cheque.', ['payment' => $payment->id]);
        }

        return $cheque;
    }

    private function journal(Cheque $cheque, CarbonImmutable $date, string $memo): JournalBuilder
    {
        return (new JournalBuilder($this->ledger, (string) config('accounting.finance.journals.treasury')))->on($date)->memo($memo)->source($cheque);
    }
}
