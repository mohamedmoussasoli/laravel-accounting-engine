<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Balances;

use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\ChartOfAccounts;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

final readonly class Balances
{
    public function __construct(private Entity $entity, private ChartOfAccounts $accounts, private LedgerTotals $totals) {}

    /**
     * A group account includes everything below it.
     */
    public function of(Account $account, ?CarbonImmutable $asOf = null, bool $includeAdjusting = true): Balance
    {
        $account = $this->accounts->resolve($account);
        $base = BigInteger::zero();
        $byCurrency = [];

        foreach ($this->totals->until($asOf, $this->accounts->branch($account), $includeAdjusting) as $currencies) {
            foreach ($currencies as $currency => $totals) {
                $base = $base->plus($totals->baseNet());
                $byCurrency[$currency] = ($byCurrency[$currency] ?? BigInteger::zero())->plus($totals->net());
            }
        }

        $signed = fn (BigInteger $net): BigInteger => $account->normal_side === Side::Debit ? $net : $net->negated();
        ksort($byCurrency);

        $held = [];

        foreach ($byCurrency as $currency => $net) {
            $held[$currency] = Money::ofMinor($signed($net), $currency);
        }

        return new Balance(Money::ofMinor($signed($base), $this->entity->baseCurrency()), $held);
    }
}
