<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidPayment;
use MohamedMoussaSoli\Accounting\Finance\Models\Payment;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * Describes a payment. Nothing is stored before post().
 */
final class PaymentBuilder
{
    private ?CarbonImmutable $date = null;

    private Account|string|null $account = null;

    private ExchangeRate|string|null $rate = null;

    private ?string $reference = null;

    private ?string $memo = null;

    private ?Model $source = null;

    private ?string $idempotencyKey = null;

    private bool $settlesOldest = false;

    /** @var list<PaymentAllocation> */
    private array $allocations = [];

    /** @var list<PaymentDeduction> */
    private array $deductions = [];

    public function __construct(
        private readonly Payments $payments,
        private readonly PaymentKind $kind,
        private readonly Model $party,
        private readonly Money $amount,
    ) {}

    public function on(DateTimeInterface|string $date): self
    {
        $this->date = LedgerDate::parse($date);

        return $this;
    }

    /**
     * The cash or bank account the money moved through.
     *
     * @param  Account|string  $account  an account, or the name of an account role
     */
    public function through(Account|string $account): self
    {
        $this->account = $account;

        return $this;
    }

    /**
     * Base currency units per one unit of the payment's currency, instead of
     * the stored rate of the day.
     */
    public function rate(ExchangeRate|string|null $rate): self
    {
        $this->rate = $rate;

        return $this;
    }

    /**
     * What it settles. Without an amount, as much as is open and paid for.
     *
     * @param  Model  $target  an open item, a journal entry, or any document that has entries
     * @param  Money|null  $amount  in the currency of the target
     * @param  Money|null  $paying  what the payer and you agreed it takes from the payment, when that is in another currency; otherwise the rate of the day decides
     */
    public function against(Model $target, ?Money $amount = null, ?Money $paying = null): self
    {
        $this->allocations[] = new PaymentAllocation($target, $amount, $paying);

        return $this;
    }

    /**
     * Uses what is left for the oldest open items in the same currency.
     */
    public function settleOldest(): self
    {
        $this->settlesOldest = true;

        return $this;
    }

    /**
     * Something that was settled without reaching the bank, such as bank
     * charges, withheld tax or a discount.
     *
     * @param  Account|string  $account  an account, or the name of an account role
     * @param  array<string, string|array<string, int|string>>  $dimensions
     */
    public function deduct(Account|string $account, Money $amount, ?string $description = null, array $dimensions = []): self
    {
        $this->deductions[] = new PaymentDeduction($account, $amount, $description, $dimensions);

        return $this;
    }

    /**
     * The number people know it by, such as a transfer or a cheque number.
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
     * The payment's own record in the host application.
     */
    public function source(Model $source): self
    {
        $this->source = $source;

        return $this;
    }

    /**
     * Posting twice with the same key returns the first payment.
     */
    public function idempotencyKey(string $key): self
    {
        $this->idempotencyKey = $key;

        return $this;
    }

    public function post(): Payment
    {
        return $this->payments->post(new PaymentRequest(
            kind: $this->kind,
            party: $this->party,
            amount: $this->amount,
            date: $this->date ?? throw new InvalidPayment('A payment needs a date.'),
            account: $this->account ?? throw new InvalidPayment('A payment needs a cash or bank account.'),
            rate: $this->rate,
            allocations: $this->allocations,
            settlesOldest: $this->settlesOldest,
            deductions: $this->deductions,
            reference: $this->reference,
            memo: $this->memo,
            source: $this->source,
            idempotencyKey: $this->idempotencyKey,
        ));
    }
}
