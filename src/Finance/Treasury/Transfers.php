<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Treasury;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidTransfer;
use MohamedMoussaSoli\Accounting\Finance\BaseRates;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\Models\Transfer;
use MohamedMoussaSoli\Accounting\Finance\Numbering;
use MohamedMoussaSoli\Accounting\Finance\Once;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Ledger;
use MohamedMoussaSoli\Accounting\Ledger\Periods;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;

/**
 * Money between the cash boxes and bank accounts of one entity, also between
 * two currencies.
 */
final readonly class Transfers
{
    public function __construct(
        private Entity $entity,
        private Ledger $ledger,
        private MoneyAccounts $accounts,
        private Periods $periods,
        private BaseRates $rates,
        private Numbering $numbers,
        private Once $once,
        private Sequences $sequences,
        private FeatureManager $features,
        private AuditLog $audit,
    ) {}

    public function send(Money $amount): TransferBuilder
    {
        return new TransferBuilder($this, $amount);
    }

    public function post(TransferRequest $request): Transfer
    {
        return $this->once->run(Transfer::class, $request->operation->idempotencyKey, $request->fingerprint(), fn (): Transfer => $this->write($request));
    }

    /**
     * Brings in money that was sent earlier. A change in the rate since then
     * is an exchange gain or loss.
     *
     * @param  Money|null  $received  what really arrived, or null for all of it at the rate of the day
     * @param  ExchangeRate|string|null  $rate  base currency units per one unit of what arrived
     */
    public function arrive(Transfer $transfer, DateTimeInterface|string $on, ?Money $received = null, ExchangeRate|string|null $rate = null): Transfer
    {
        $date = LedgerDate::parse($on);

        return DB::transaction(function () use ($transfer, $date, $received, $rate): Transfer {
            $transfer = $this->current($transfer);

            if ($transfer->arrived_on !== null) {
                throw new InvalidTransfer("Transfer [{$transfer->number}] has already arrived.", ['transfer' => $transfer->id]);
            }

            $this->assertNotBefore($transfer, $date, $transfer->sent_on);

            if ($rate !== null && $transfer->from->currency === $transfer->to->currency) {
                throw new InvalidTransfer('The transfer cannot arrive: nothing is exchanged, so there is no rate.', ['transfer' => $transfer->id]);
            }

            $received ??= $transfer->from->currency === $transfer->to->currency
                ? $transfer->sentMoney()
                : $this->rates->between($transfer->from->holds(), $transfer->to->holds(), $rate, $date)->convert($transfer->sentMoney());

            $carried = Money::ofMinor($transfer->base_amount, $this->entity->baseCurrency());
            $entry = $this->journal($transfer, $date, $transfer->memo ?? "Arrival of {$transfer->number}");
            $this->bringIn($entry, $transfer->to, $transfer->sentMoney(), $received, $carried, $this->value($transfer->to, $transfer->sentMoney(), $received, $carried, $rate, $date), $transfer->reference);
            $entry->credit(AccountRoles::CASH_IN_TRANSIT, $transfer->sentMoney(), base: $carried, reference: $transfer->reference);

            $transfer->update(['arrived_on' => $date, 'received' => $received->minor, 'arrival_entry_id' => $entry->post()->id]);
            $this->audit->record($this->entity->id, 'transfer.arrived', $transfer, ['number' => $transfer->number, 'received' => (string) $received]);

            return $transfer;
        });
    }

    /**
     * Takes back a transfer that did not happen.
     */
    public function void(Transfer $transfer, DateTimeInterface|string|null $on = null): Transfer
    {
        return DB::transaction(function () use ($transfer, $on): Transfer {
            $transfer = $this->current($transfer);
            $last = $transfer->arrived_on ?? $transfer->sent_on;
            $date = $on === null ? $this->periods->openDay($last) : LedgerDate::parse($on);
            $this->assertNotBefore($transfer, $date, $last);
            $transfer->update(['voided_on' => $date]);

            if ($transfer->arrivalEntry !== null) {
                $this->ledger->reverse($transfer->arrivalEntry, $date, "Void of {$transfer->number}");
            }

            $this->ledger->reverse($transfer->entry, $date, "Void of {$transfer->number}");
            $this->audit->record($this->entity->id, 'transfer.voided', $transfer, ['number' => $transfer->number]);

            return $transfer;
        });
    }

    private function write(TransferRequest $request): Transfer
    {
        $this->features->ensure('treasury');
        [$from, $to] = [$this->accounts->get($request->from), $this->accounts->get($request->to)];
        [$operation, $amount] = [$request->operation, $request->amount];
        $this->assertSound($request, $from, $to);

        [$ofFrom, $ofTo] = $from->currency === $this->entity->base_currency ? [null, $request->rate] : [$request->rate, null];
        $rate = $this->rates->of($from->holds(), $ofFrom, $operation->date);
        $sent = $rate->convert($amount);

        $transfer = Transfer::query()->create([
            'entity_id' => $this->entity->id,
            'number' => $this->numbers->next('transfer', $operation->date),
            'from_id' => $from->id,
            'to_id' => $to->id,
            'amount' => $amount->minor,
            'base_amount' => $sent->minor,
            'fee' => $request->fee === null ? 0 : $request->fee->amount->minor,
            'sent_on' => $operation->date,
        ] + $operation->columns($request->fingerprint()));

        $entry = $this->journal($transfer, $operation->date, $operation->memoFor($transfer->number));
        $received = null;

        if ($request->inTransit) {
            $entry->debit(AccountRoles::CASH_IN_TRANSIT, $amount, base: $sent, reference: $operation->reference);
        } else {
            $received = $request->received ?? ($from->currency === $to->currency ? $amount : $this->rates->between($from->holds(), $to->holds(), $request->rate, $operation->date)->convert($amount));
            // An amount that was worked out here is worth exactly what was sent.
            $value = $request->received === null ? $sent : $this->value($to, $amount, $received, $sent, $ofTo, $operation->date);
            $this->bringIn($entry, $to, $amount, $received, $sent, $value, $operation->reference);
        }

        $entry->credit($from->account, $amount, base: $sent, reference: $operation->reference);

        if ($request->fee !== null) {
            $fee = $rate->convert($request->fee->amount);
            $entry->debit($request->fee->account, $request->fee->amount, base: $fee, dimensions: $request->fee->dimensions, reference: $operation->reference)
                ->credit($from->account, $request->fee->amount, base: $fee, description: 'Transfer fee', reference: $operation->reference);
        }

        $transfer->update([
            'received' => $received?->minor,
            'arrived_on' => $received === null ? null : $operation->date,
            'entry_id' => $entry->post()->id,
        ]);
        $this->audit->record($this->entity->id, 'transfer.sent', $transfer, ['number' => $transfer->number, 'amount' => (string) $amount]);

        return $transfer;
    }

    /**
     * What arrived, with the charge or the exchange difference that explains
     * why it is not worth what was sent.
     */
    private function bringIn(JournalBuilder $entry, MoneyAccount $to, Money $amount, Money $received, Money $sent, Money $value, ?string $reference): void
    {
        $entry->debit($to->account, $received, base: $value, reference: $reference);
        $missing = $sent->minus($value);

        if ($received->currency->is($amount->currency)) {
            if (! $received->equals($amount)) {
                $entry->debit('bank_charges', $amount->minus($received), base: $missing, reference: $reference);
            }
        } elseif ($missing->isPositive()) {
            $entry->debit(AccountRoles::EXCHANGE_LOSS, $missing);
        } elseif ($missing->isNegative()) {
            $entry->credit(AccountRoles::EXCHANGE_GAIN, $missing->abs());
        }
    }

    /**
     * What the money that arrived is worth in the base currency.
     */
    private function value(MoneyAccount $to, Money $amount, Money $received, Money $sent, ExchangeRate|string|null $rate, CarbonImmutable $date): Money
    {
        if (! $received->currency->is($to->holds()) || ! $received->isPositive()) {
            throw new InvalidTransfer("What arrived must be above zero and in {$to->currency}, [{$received}] given.", ['currency' => $to->currency]);
        }

        if (! $received->currency->is($amount->currency)) {
            return $this->rates->of($to->holds(), $rate, $date)->convert($received);
        }

        if ($received->compareTo($amount) > 0) {
            throw new InvalidTransfer("More arrived than was sent: {$received} of {$amount}.", ['sent' => (string) $amount, 'received' => (string) $received]);
        }

        return $sent->allocate([$received->minor, $amount->minus($received)->minor])[0];
    }

    private function assertSound(TransferRequest $request, MoneyAccount $from, MoneyAccount $to): void
    {
        foreach ([$request->amount, $request->fee?->amount] as $money) {
            if ($money !== null && ! $money->currency->is($from->holds())) {
                throw new CurrencyMismatch("What is sent must be in {$from->currency}, not {$money->currency->code}.", ['expected' => $from->currency, 'actual' => $money->currency->code]);
            }

            if ($money !== null && ! $money->isPositive()) {
                throw new InvalidTransfer("Every amount of a transfer must be above zero, [{$money}] given.");
            }
        }

        $problem = match (true) {
            $from->is($to) => 'both accounts are the same',
            $request->inTransit && $request->received !== null => 'say what was received when it arrives',
            $request->rate !== null && [$from->currency, $to->currency] === [$this->entity->base_currency, $this->entity->base_currency] => 'nothing is exchanged, so there is no rate',
            default => null,
        };

        if ($problem !== null) {
            throw new InvalidTransfer("The transfer cannot be made: {$problem}.");
        }
    }

    private function assertNotBefore(Transfer $transfer, CarbonImmutable $date, CarbonImmutable $earliest): void
    {
        if ($date->isBefore($earliest)) {
            throw new InvalidTransfer("Transfer [{$transfer->number}] was still moving on {$earliest->format('Y-m-d')}.", ['transfer' => $transfer->id, 'date' => $date->format('Y-m-d')]);
        }
    }

    private function journal(Transfer $transfer, CarbonImmutable $date, string $memo): JournalBuilder
    {
        return (new JournalBuilder($this->ledger, (string) config('accounting.finance.journals.treasury')))->on($date)->memo($memo)->source($transfer);
    }

    /**
     * Read again under the ledger lock, and still valid.
     */
    private function current(Transfer $transfer): Transfer
    {
        if ($transfer->entity_id !== $this->entity->id) {
            throw new EntityMismatch("The transfer does not belong to entity [{$this->entity->code}].", ['entity' => $this->entity->code, 'transfer' => $transfer->id]);
        }

        $this->sequences->lockLedger($this->entity);
        $transfer = $this->sequences->lockRow($transfer);

        return $transfer->isVoided()
            ? throw new InvalidTransfer("Transfer [{$transfer->number}] is void.", ['transfer' => $transfer->id])
            : $transfer;
    }
}
