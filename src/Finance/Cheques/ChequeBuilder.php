<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Cheques;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidCheque;
use MohamedMoussaSoli\Accounting\Finance\Models\Cheque;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\PaymentBuilder;
use MohamedMoussaSoli\Accounting\Finance\PaymentKind;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * A payment by cheque: what is printed on the cheque, and what it settles.
 */
final class ChequeBuilder
{
    private ?string $number = null;

    private ?string $bank = null;

    private ?CarbonImmutable $dueOn = null;

    private MoneyAccount|Account|string|null $drawnOn = null;

    public function __construct(
        private readonly Cheques $cheques,
        private readonly PaymentKind $kind,
        private readonly PaymentBuilder $payment,
    ) {}

    public function number(string $number): self
    {
        $this->number = trim($number);

        return $this;
    }

    /**
     * The bank an incoming cheque is drawn on.
     */
    public function bank(?string $bank): self
    {
        $this->bank = $bank;

        return $this;
    }

    /**
     * The date written on the cheque, or else the day it changed hands.
     */
    public function due(DateTimeInterface|string $date): self
    {
        $this->dueOn = LedgerDate::parse($date);

        return $this;
    }

    /**
     * The bank account an outgoing cheque is drawn on.
     *
     * @param  MoneyAccount|Account|string  $account  or the name of an account role
     */
    public function from(MoneyAccount|Account|string $account): self
    {
        $this->drawnOn = $account;

        return $this;
    }

    /**
     * The day it changed hands.
     */
    public function on(DateTimeInterface|string $date): self
    {
        $this->payment->on($date);

        return $this;
    }

    /**
     * @see PaymentBuilder::rate()
     */
    public function rate(ExchangeRate|string|null $rate): self
    {
        $this->payment->rate($rate);

        return $this;
    }

    /**
     * @see PaymentBuilder::against()
     */
    public function against(Model $target, ?Money $amount = null, ?Money $paying = null): self
    {
        $this->payment->against($target, $amount, $paying);

        return $this;
    }

    /**
     * @see PaymentBuilder::settleOldest()
     */
    public function settleOldest(): self
    {
        $this->payment->settleOldest();

        return $this;
    }

    /**
     * @see PaymentBuilder::deduct()
     *
     * @param  array<string, string|array<string, int|string>>  $dimensions
     */
    public function deduct(Account|string $account, Money $amount, ?string $description = null, array $dimensions = []): self
    {
        $this->payment->deduct($account, $amount, $description, $dimensions);

        return $this;
    }

    public function memo(?string $memo): self
    {
        $this->payment->memo($memo);

        return $this;
    }

    public function source(Model $source): self
    {
        $this->payment->source($source);

        return $this;
    }

    public function idempotencyKey(string $key): self
    {
        $this->payment->idempotencyKey($key);

        return $this;
    }

    public function post(): Cheque
    {
        return $this->cheques->post(new ChequeRequest(
            kind: $this->kind,
            payment: $this->payment,
            number: in_array($this->number, [null, ''], true) ? throw new InvalidCheque('A cheque needs its number.') : $this->number,
            bank: $this->bank,
            dueOn: $this->dueOn,
            drawnOn: $this->drawnOn,
        ));
    }
}
