<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Custody;

use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Finance\DescribesOperation;
use MohamedMoussaSoli\Accounting\Finance\Models\Custody;
use MohamedMoussaSoli\Accounting\Finance\Models\CustodySettlement;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

final class CustodySettlementBuilder
{
    use DescribesOperation;

    /** @var list<Spending> */
    private array $spendings = [];

    private ?Money $returned = null;

    private bool $reimburses = false;

    private MoneyAccount|Account|string|null $through = null;

    private ExchangeRate|string|null $rate = null;

    public function __construct(private readonly Custodies $custodies, private readonly Custody $custody) {}

    /**
     * What the money went to: an expense, a tax, a supplier or a deduction from
     * the salary.
     *
     * @param  Account|string  $account  an account, or the name of an account role
     * @param  array<string, string|array<string, int|string>>  $dimensions
     * @param  Model|null  $party  whose account it is, when the account needs one
     */
    public function spend(Account|string $account, Money $amount, ?string $description = null, array $dimensions = [], ?Model $party = null): self
    {
        $this->spendings[] = new Spending($account, $amount, $description, $dimensions, $party);

        return $this;
    }

    /**
     * What came back unspent.
     */
    public function returning(Money $amount): self
    {
        $this->returned = $amount;

        return $this;
    }

    /**
     * Pays back whatever the employee spent on top. Without it, spending more
     * than is left is refused.
     */
    public function reimburse(): self
    {
        $this->reimburses = true;

        return $this;
    }

    /**
     * Where money comes back to or is paid back from, when that is not where
     * the custody came from.
     *
     * @param  MoneyAccount|Account|string  $account  or the name of an account role
     */
    public function through(MoneyAccount|Account|string $account): self
    {
        $this->through = $account;

        return $this;
    }

    /**
     * What a reimbursement is worth: base currency units per one unit of its
     * currency, instead of the stored rate of the day.
     */
    public function rate(ExchangeRate|string|null $rate): self
    {
        $this->rate = $rate;

        return $this;
    }

    public function post(): CustodySettlement
    {
        return $this->custodies->postSettlement(new CustodySettlementRequest(
            custody: $this->custody,
            spendings: $this->spendings,
            returned: $this->returned,
            reimburses: $this->reimburses,
            through: $this->through,
            rate: $this->rate,
            operation: $this->operation(),
        ));
    }
}
