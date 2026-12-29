<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Assets;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use MohamedMoussaSoli\Accounting\Closing\Spread;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Finance\DescribesOperation;
use MohamedMoussaSoli\Accounting\Finance\Models\Asset;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

final class AssetBuilder
{
    use DescribesOperation;

    private ExchangeRate|string|null $rate = null;

    private ?Money $base = null;

    private ?string $number = null;

    private ?string $category = null;

    private Account|string $account = AccountRoles::FIXED_ASSETS;

    private Account|string $depreciationAccount = AccountRoles::ACCUMULATED_DEPRECIATION;

    private Account|string $expenseAccount = AccountRoles::DEPRECIATION_EXPENSE;

    private DepreciationMethod $method = DepreciationMethod::None;

    private Spread $spread = Spread::Monthly;

    private ?int $life = null;

    private ?string $percent = null;

    private ?Money $residual = null;

    private ?CarbonImmutable $startsOn = null;

    private ?Money $depreciated = null;

    private int $unitsUsed = 0;

    /** @var array<string, string|array<string, int|string>> */
    private array $dimensions = [];

    public function __construct(private readonly Assets $assets, private readonly string $name, private readonly Money $cost) {}

    /**
     * The number on its tag, instead of the next one.
     */
    public function number(string $number): self
    {
        $this->number = $number;

        return $this;
    }

    public function category(?string $category): self
    {
        $this->category = $category;

        return $this;
    }

    /**
     * Where it is kept, instead of the usual roles.
     *
     * @param  Account|string  $account  its cost: an account, or the name of an account role
     * @param  Account|string  $depreciation  where the depreciation adds up
     * @param  Account|string  $expense  what the depreciation costs
     */
    public function accounts(
        Account|string $account = AccountRoles::FIXED_ASSETS,
        Account|string $depreciation = AccountRoles::ACCUMULATED_DEPRECIATION,
        Account|string $expense = AccountRoles::DEPRECIATION_EXPENSE,
    ): self {
        [$this->account, $this->depreciationAccount, $this->expenseAccount] = [$account, $depreciation, $expense];

        return $this;
    }

    /**
     * Base currency units per one unit of the foreign currency it was bought
     * in, instead of the stored rate of the day. It keeps that value.
     */
    public function rate(ExchangeRate|string|null $rate): self
    {
        $this->rate = $rate;

        return $this;
    }

    /**
     * What it cost in the base currency, when that is known, instead of a rate.
     */
    public function worth(Money $base): self
    {
        $this->base = $base;

        return $this;
    }

    /**
     * @param  int  $months  that are left from the first day it is depreciated
     */
    public function straightLine(int $months): self
    {
        return $this->depreciate(DepreciationMethod::StraightLine, $months);
    }

    /**
     * @param  string  $percent  a year, of what is left: '25'
     * @param  int  $months  that are left from the first day it is depreciated
     */
    public function decliningBalance(string $percent, int $months): self
    {
        return $this->depreciate(DepreciationMethod::DecliningBalance, $months, $percent);
    }

    /**
     * @param  int  $units  it makes in its whole life, see Assets::produce()
     */
    public function byUnits(int $units): self
    {
        return $this->depreciate(DepreciationMethod::Units, $units);
    }

    /**
     * Counts the days of a month, for an asset that starts or ends in the
     * middle of it. Otherwise the first month counts whole, and the one it is
     * disposed of in not at all, unless that is on its last day.
     */
    public function byDay(): self
    {
        $this->spread = Spread::Daily;

        return $this;
    }

    /**
     * What it will still be worth at the end, in the base currency.
     */
    public function residual(Money $residual): self
    {
        $this->residual = $residual;

        return $this;
    }

    /**
     * The first day it is depreciated, instead of the day it was bought.
     */
    public function startingOn(DateTimeInterface|string $date): self
    {
        $this->startsOn = LedgerDate::parse($date);

        return $this;
    }

    /**
     * What was depreciated before it came into these books, in the base
     * currency. The opening balances have it already.
     *
     * @param  int  $units  it made until then
     */
    public function alreadyDepreciated(Money $amount, int $units = 0): self
    {
        [$this->depreciated, $this->unitsUsed] = [$amount, $units];

        return $this;
    }

    /**
     * @param  array<string, string|array<string, int|string>>  $dimensions  of its depreciation, see JournalBuilder::debit()
     */
    public function dimensions(array $dimensions): self
    {
        $this->dimensions = $dimensions;

        return $this;
    }

    /**
     * Posts the purchase.
     *
     * @param  Account|string  $account  what it was paid from: an account, or the name of an account role
     */
    public function payFrom(Account|string $account): Asset
    {
        return $this->assets->add($this->request($account));
    }

    /**
     * Its cost is in the books already, through a bill or the opening balances.
     */
    public function register(): Asset
    {
        return $this->assets->add($this->request(null));
    }

    private function depreciate(DepreciationMethod $method, int $life, ?string $percent = null): self
    {
        [$this->method, $this->life, $this->percent] = [$method, $life, $percent];

        return $this;
    }

    private function request(Account|string|null $payFrom): AssetRequest
    {
        $operation = $this->operation();

        return new AssetRequest(
            name: $this->name,
            cost: $this->cost,
            rate: $this->rate,
            base: $this->base,
            payFrom: $payFrom,
            number: $this->number,
            category: $this->category,
            account: $this->account,
            depreciationAccount: $this->depreciationAccount,
            expenseAccount: $this->expenseAccount,
            method: $this->method,
            spread: $this->spread,
            life: $this->life,
            percent: $this->percent,
            residual: $this->residual,
            startsOn: $this->startsOn ?? $operation->date,
            depreciated: $this->depreciated,
            unitsUsed: $this->unitsUsed,
            dimensions: $this->dimensions,
            operation: $operation,
        );
    }
}
