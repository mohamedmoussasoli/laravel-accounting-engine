<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Custody;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidCustody;
use MohamedMoussaSoli\Accounting\Finance\DescribesOperation;
use MohamedMoussaSoli\Accounting\Finance\Models\Custody;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

final class CustodyBuilder
{
    use DescribesOperation;

    private MoneyAccount|Account|string|null $from = null;

    private ?CarbonImmutable $dueOn = null;

    private ExchangeRate|string|null $rate = null;

    public function __construct(
        private readonly Custodies $custodies,
        private readonly Model $employee,
        private readonly Money $amount,
    ) {}

    /**
     * @param  MoneyAccount|Account|string  $account  or the name of an account role
     */
    public function from(MoneyAccount|Account|string $account): self
    {
        $this->from = $account;

        return $this;
    }

    /**
     * When it should be settled, or else the day it was given.
     */
    public function due(DateTimeInterface|string $date): self
    {
        $this->dueOn = LedgerDate::parse($date);

        return $this;
    }

    /**
     * Base currency units per one unit of its currency, instead of the stored
     * rate of the day.
     */
    public function rate(ExchangeRate|string|null $rate): self
    {
        $this->rate = $rate;

        return $this;
    }

    public function post(): Custody
    {
        return $this->custodies->post(new CustodyRequest(
            employee: $this->employee,
            amount: $this->amount,
            from: $this->from ?? throw new InvalidCustody('A custody needs a cash box or a bank account to come from.'),
            dueOn: $this->dueOn,
            rate: $this->rate,
            operation: $this->operation(),
        ));
    }
}
