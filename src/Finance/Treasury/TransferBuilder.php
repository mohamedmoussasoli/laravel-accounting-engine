<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Treasury;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidTransfer;
use MohamedMoussaSoli\Accounting\Finance\DescribesOperation;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\Models\Transfer;
use MohamedMoussaSoli\Accounting\Finance\PaymentDeduction;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

final class TransferBuilder
{
    use DescribesOperation;

    private MoneyAccount|Account|string|null $from = null;

    private MoneyAccount|Account|string|null $to = null;

    private ?Money $received = null;

    private ExchangeRate|string|null $rate = null;

    private ?PaymentDeduction $fee = null;

    private bool $inTransit = false;

    public function __construct(private readonly Transfers $transfers, private readonly Money $amount) {}

    /**
     * @param  MoneyAccount|Account|string  $account  or the name of an account role
     */
    public function from(MoneyAccount|Account|string $account): self
    {
        $this->from = $account;

        return $this;
    }

    /**
     * @param  MoneyAccount|Account|string  $account  or the name of an account role
     */
    public function to(MoneyAccount|Account|string $account): self
    {
        $this->to = $account;

        return $this;
    }

    /**
     * What really arrived. In another currency it shows the price the bank
     * gave; the difference from the rate of the day is an exchange gain or
     * loss. In the same currency, what is missing is a bank charge.
     */
    public function receiving(Money $amount): self
    {
        $this->received = $amount;

        return $this;
    }

    /**
     * Base currency units per one unit of the foreign currency that is sent, or
     * else of the one that is received, instead of the stored rate of the day.
     */
    public function rate(ExchangeRate|string|null $rate): self
    {
        $this->rate = $rate;

        return $this;
    }

    /**
     * What the sender paid on top of the amount.
     *
     * @param  Account|string  $account  an account, or the name of an account role
     * @param  array<string, string|array<string, int|string>>  $dimensions
     */
    public function fee(Money $amount, Account|string $account = 'bank_charges', array $dimensions = []): self
    {
        $this->fee = new PaymentDeduction($account, $amount, null, $dimensions);

        return $this;
    }

    /**
     * It takes days: the money waits on the cash_in_transit role until
     * Transfers::arrive().
     */
    public function inTransit(): self
    {
        $this->inTransit = true;

        return $this;
    }

    public function post(): Transfer
    {
        return $this->transfers->post(new TransferRequest(
            amount: $this->amount,
            from: $this->from ?? throw new InvalidTransfer('A transfer needs an account to take the money from.'),
            to: $this->to ?? throw new InvalidTransfer('A transfer needs an account to bring the money to.'),
            received: $this->received,
            rate: $this->rate,
            fee: $this->fee,
            inTransit: $this->inTransit,
            operation: $this->operation(),
        ));
    }
}
