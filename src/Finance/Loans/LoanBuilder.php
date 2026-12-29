<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Loans;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Finance\DescribesOperation;
use MohamedMoussaSoli\Accounting\Finance\Models\Loan;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\PaymentDeduction;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

final class LoanBuilder
{
    use DescribesOperation;

    private ExchangeRate|string|null $rate = null;

    private ?PaymentDeduction $fee = null;

    private Account|string|null $account = null;

    private Account|string|null $accruedAccount = null;

    private Account|string|null $interestAccount = null;

    /** @var array<string, string|array<string, int|string>> */
    private array $dimensions = [];

    public function __construct(
        private readonly Loans $loans,
        private readonly LoanKind $kind,
        private readonly string $name,
        private readonly Money $amount,
        private readonly LoanTerms $terms,
    ) {}

    /**
     * Where it is kept, instead of the usual roles.
     *
     * @param  Account|string|null  $account  the principal: an account, or the name of an account role
     * @param  Account|string|null  $accrued  interest that waits to be paid
     * @param  Account|string|null  $interest  what the interest costs or earns
     */
    public function accounts(Account|string|null $account = null, Account|string|null $accrued = null, Account|string|null $interest = null): self
    {
        [$this->account, $this->accruedAccount, $this->interestAccount] = [$account, $accrued, $interest];

        return $this;
    }

    /**
     * Base currency units per one unit of a foreign loan, instead of the stored
     * rate of the day.
     */
    public function rate(ExchangeRate|string|null $rate): self
    {
        $this->rate = $rate;

        return $this;
    }

    /**
     * What the bank kept for itself, or what sending the money cost.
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
     * @param  array<string, string|array<string, int|string>>  $dimensions  of its interest, see JournalBuilder::debit()
     */
    public function dimensions(array $dimensions): self
    {
        $this->dimensions = $dimensions;

        return $this;
    }

    /**
     * Posts the money that comes in, or goes out when it is lent.
     *
     * @param  MoneyAccount|Account|string  $account  or the name of an account role. It holds the currency of the loan, or the base currency
     */
    public function through(MoneyAccount|Account|string $account): Loan
    {
        return $this->loans->open($this->request($account));
    }

    /**
     * The principal is in the books already, through the opening balances or a
     * bill. The terms are about what is left of it on that day.
     */
    public function register(): Loan
    {
        return $this->loans->open($this->request(null));
    }

    private function request(MoneyAccount|Account|string|null $through): LoanRequest
    {
        return new LoanRequest(
            kind: $this->kind,
            name: $this->name,
            amount: $this->amount,
            terms: $this->terms,
            through: $through,
            rate: $this->rate,
            fee: $this->fee,
            account: $this->account ?? $this->kind->principalRole(),
            accruedAccount: $this->accruedAccount ?? $this->kind->accruedRole(),
            interestAccount: $this->interestAccount ?? $this->kind->interestRole(),
            dimensions: $this->dimensions,
            operation: $this->operation(),
        );
    }
}
