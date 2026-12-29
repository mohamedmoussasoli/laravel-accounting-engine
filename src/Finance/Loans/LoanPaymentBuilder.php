<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Loans;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Finance\DescribesOperation;
use MohamedMoussaSoli\Accounting\Finance\Models\Loan;
use MohamedMoussaSoli\Accounting\Finance\Models\LoanMovement;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\PaymentDeduction;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * Pays the oldest installment that is left, unless it is told otherwise.
 */
final class LoanPaymentBuilder
{
    use DescribesOperation;

    private LoanPaymentMode $mode = LoanPaymentMode::Installment;

    private ?Money $amount = null;

    private ?Money $interest = null;

    private ?LoanTerms $then = null;

    private ExchangeRate|string|null $rate = null;

    private ?PaymentDeduction $fee = null;

    public function __construct(private readonly Loans $loans, private readonly Loan $loan) {}

    /**
     * Pays this much of what is overdue and of the next installment: of each
     * the interest first, and then the principal.
     */
    public function amount(Money $amount): self
    {
        $this->amount = $amount;

        return $this;
    }

    /**
     * The interest the bank really took for the installment, when that is not
     * what the plan says.
     */
    public function interest(Money $interest): self
    {
        $this->interest = $interest;

        return $this;
    }

    /**
     * Pays back a part of the principal before its time. What is left is
     * spread over the same days again, or over new terms.
     */
    public function early(Money $principal, ?LoanTerms $then = null): self
    {
        [$this->mode, $this->amount, $this->then] = [LoanPaymentMode::Early, $principal, $then];

        return $this;
    }

    /**
     * Pays back everything, with the interest up to that day.
     */
    public function everything(): self
    {
        $this->mode = LoanPaymentMode::All;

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
     * What the bank took on top of it, such as a fine.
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
     * @param  MoneyAccount|Account|string  $account  or the name of an account role. It holds the currency of the loan, or the base currency
     */
    public function through(MoneyAccount|Account|string $account): LoanMovement
    {
        return $this->loans->post(new LoanPaymentRequest(
            loan: $this->loan,
            through: $account,
            mode: $this->mode,
            amount: $this->amount,
            interest: $this->interest,
            then: $this->then,
            rate: $this->rate,
            fee: $this->fee,
            operation: $this->operation(),
        ));
    }
}
