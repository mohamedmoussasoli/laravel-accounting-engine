<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Consolidation;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Consolidation\Models\GroupMember;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Rates\RateFinder;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidConsolidation;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Balances\Activity;
use MohamedMoussaSoli\Accounting\Ledger\Balances\LedgerTotals;
use MohamedMoussaSoli\Accounting\Ledger\ChartOfAccounts;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * Turns the books of one company into its part of the group, in the currency
 * and the chart of the parent. Every amount here is debits less credits.
 *
 * What a company owns and owes is translated at the rate of the last day, its
 * profit at the average of each month, and what its owners put in or took out
 * at the rate of that day. The difference this makes goes to equity.
 */
final class Translator
{
    /** @var array<string, Account> by code */
    private array $chart = [];

    /** @var array<int, Money> by account id of the parent */
    private array $amounts = [];

    public function __construct(
        private readonly Entity $parent,
        ChartOfAccounts $accounts,
        private readonly AccountRoles $roles,
        private readonly RateFinder $rates,
        private readonly CarbonImmutable $from,
        private readonly CarbonImmutable $to,
    ) {
        foreach ($accounts->tree() as ['account' => $account]) {
            $this->chart[$account->code] = $account;
        }
    }

    /**
     * Books that belong to the group from the first day: those of the parent,
     * and those with eliminations. Profit of earlier years counts as retained,
     * whether these years are closed or not.
     *
     * @param  array<array-key, string>  $mapping
     */
    public function own(Entity $entity, array $mapping): GroupPart
    {
        $this->amounts = [];
        [$accounts, $results] = $this->accountsOf($entity);

        foreach ($this->balances($entity, $this->to) as $id => $amount) {
            if (! isset($results[$id])) {
                $this->add($this->mapped($entity, $accounts[$id], $mapping, $amount), $amount);
            }
        }

        foreach ((new Activity($entity))->byAccount($this->from, $this->to, array_keys($results)) as $id => $amount) {
            $this->add($this->mapped($entity, $accounts[$id], $mapping, $amount), $amount);
        }

        $this->addTo(AccountRoles::RETAINED_EARNINGS, $this->sum($this->amounts)->negated());

        return new GroupPart($entity, $this->amounts, $this->zero());
    }

    public function subsidiary(GroupMember $member, CarbonImmutable $acquiredOn): GroupPart
    {
        $this->amounts = [];
        $entity = $member->entity;
        [$accounts, $results] = $this->accountsOf($entity);
        $closing = $this->rate($entity, $this->to, config('accounting.consolidation.closing_rate'));
        $bought = $this->rate($entity, $acquiredOn, config('accounting.consolidation.closing_rate'));
        $isWorth = fn (int $id): bool => in_array($accounts[$id]->type, [AccountType::Asset, AccountType::Liability], true);
        $map = fn (int $id, Money $amount): ?Account => $this->mapped($entity, $accounts[$id], $member->accounts, $amount);

        foreach ($this->balances($entity, $this->to) as $id => $amount) {
            if ($isWorth($id)) {
                $this->add($map($id, $amount), $closing->convert($amount));
            }
        }

        $netAssets = $this->sum($this->amounts);
        $atPurchase = array_filter($this->balances($entity, $acquiredOn), $isWorth, ARRAY_FILTER_USE_KEY);
        $equity = [$bought->convert($this->total($atPurchase, $entity))->negated()];
        $after = $acquiredOn->addDay();
        $profit = $this->zero();

        foreach ($this->monthly($entity, $after->max($this->from), $this->to, array_keys($results)) as [$id, $amount, $rate]) {
            $amount = $rate->convert($amount);
            $this->add($map($id, $amount), $amount);
            $profit = $profit->plus($amount);
        }

        $retained = $this->zero();

        foreach ($this->monthly($entity, $after, $this->from->subDay(), array_keys($results)) as [, $amount, $rate]) {
            $retained = $retained->plus($rate->convert($amount));
        }

        $this->addTo(AccountRoles::RETAINED_EARNINGS, $this->share($member, $retained));
        $equity[] = $retained;
        $others = array_keys(array_filter($accounts, fn (Account $account): bool => $account->type === AccountType::Equity));

        foreach ($this->daily($entity, $after, $this->to, $others) as $day => $byAccount) {
            $rate = $this->rate($entity, CarbonImmutable::parse($day), config('accounting.consolidation.closing_rate'));

            foreach ($byAccount as $id => $amount) {
                $equity[] = $amount = $rate->convert($amount);
                $this->add($map($id, $amount), $this->share($member, $amount));
            }
        }

        $translation = $this->sum([$netAssets, $profit, ...$equity])->negated();
        $this->addTo(AccountRoles::TRANSLATION_RESERVE, $this->share($member, $translation));
        $this->settlePurchase($member, $equity[0], $bought, $closing);

        // Whatever is not the group's belongs to the other owners.
        $this->addTo(AccountRoles::NON_CONTROLLING, $this->sum($this->amounts)->negated());

        return new GroupPart($entity, $this->amounts, $this->share($member, $profit)->minus($profit));
    }

    /**
     * Compares the price with what was bought. More is goodwill, which is part
     * of the foreign company and so follows its currency; less is a gain.
     */
    private function settlePurchase(GroupMember $member, Money $equity, ExchangeRate $bought, ExchangeRate $closing): void
    {
        $cost = Money::ofMinor($member->cost, $this->parent->baseCurrency());
        $paidMore = $cost->plus($this->share($member, $equity));
        $this->addTo(AccountRoles::INVESTMENTS, $cost->negated());

        if ($paidMore->isNegative()) {
            $this->addTo(AccountRoles::RETAINED_EARNINGS, $paidMore);

            return;
        }

        $goodwill = $bought->inverse()->through($closing)->convert($paidMore);
        $this->addTo(AccountRoles::GOODWILL, $goodwill);
        $this->addTo(AccountRoles::TRANSLATION_RESERVE, $paidMore->minus($goodwill));
    }

    /**
     * @param  list<int>  $accountIds
     * @return iterable<array{int, Money, ExchangeRate}> an account id, what it got in a month, and the average rate of that month
     */
    private function monthly(Entity $entity, CarbonImmutable $from, CarbonImmutable $to, array $accountIds): iterable
    {
        $months = [];

        foreach ($this->daily($entity, $from, $to, $accountIds) as $day => $byAccount) {
            foreach ($byAccount as $id => $amount) {
                $month = substr($day, 0, 7);
                $months[$month][$id] = isset($months[$month][$id]) ? $months[$month][$id]->plus($amount) : $amount;
            }
        }

        foreach ($months as $month => $byAccount) {
            $rate = $this->rate($entity, CarbonImmutable::parse("{$month}-01")->endOfMonth()->startOfDay(), config('accounting.consolidation.average_rate'));

            foreach ($byAccount as $id => $amount) {
                yield [$id, $amount, $rate];
            }
        }
    }

    /**
     * @param  list<int>  $accountIds
     * @return array<string, array<int, Money>>
     */
    private function daily(Entity $entity, CarbonImmutable $from, CarbonImmutable $to, array $accountIds): array
    {
        return $from->isAfter($to) ? [] : (new Activity($entity))->byDayAndAccount($from, $to, $accountIds);
    }

    /**
     * @return array{array<int, Account>, array<int, Account>} every account by id, and those of the income statement
     */
    private function accountsOf(Entity $entity): array
    {
        $accounts = Account::query()->where('entity_id', $entity->id)->where('is_group', false)->get()->keyBy('id')->all();

        return [$accounts, array_filter($accounts, fn (Account $account): bool => $account->type->isProfitOrLoss())];
    }

    /**
     * @return array<int, Money> by account id, in the company's own currency
     */
    private function balances(Entity $entity, CarbonImmutable $on): array
    {
        $currency = $entity->baseCurrency();

        return array_map(
            fn (array $totals): Money => array_reduce($totals, fn (Money $sum, $total): Money => $sum->plus(Money::ofMinor($total->baseNet(), $currency)), Money::zero($currency)),
            (new LedgerTotals($entity))->until($on),
        );
    }

    /**
     * The account of the parent that stands for one of the company. Only an
     * account with something on it needs one.
     *
     * @param  array<array-key, string>  $mapping
     */
    private function mapped(Entity $entity, Account $account, array $mapping, Money $amount): ?Account
    {
        if ($amount->isZero()) {
            return null;
        }

        $code = $mapping[$account->code] ?? $account->code;
        $target = $this->chart[$code] ?? null;

        if ($target === null || $target->is_group || $target->type !== $account->type) {
            throw new InvalidConsolidation(
                "Account [{$account->code}] of [{$entity->code}] needs an account of [{$this->parent->code}] that is no group and also of the type {$account->type->value}, but [{$code}] is not. Say which one when you include the company.",
                ['entity' => $entity->code, 'account' => $account->code, 'parent' => $this->parent->code],
            );
        }

        return $target;
    }

    private function rate(Entity $entity, CarbonImmutable $on, ?string $type): ExchangeRate
    {
        return $this->rates->find($this->parent, $entity->baseCurrency(), $this->parent->baseCurrency(), $on, $type);
    }

    private function share(GroupMember $member, Money $amount): Money
    {
        return Money::rounded(BigDecimal::of($member->percent)->multipliedBy($amount->decimal())->toBigRational()->dividedBy(100), $amount->currency);
    }

    private function add(?Account $account, Money $amount): void
    {
        if ($account !== null) {
            $this->amounts[$account->id] = ($this->amounts[$account->id] ?? $this->zero())->plus($amount);
        }
    }

    /**
     * A role is only needed when something goes there.
     */
    private function addTo(string $role, Money $amount): void
    {
        if (! $amount->isZero()) {
            $this->add($this->roles->resolve($role), $amount);
        }
    }

    /**
     * @param  array<array-key, Money>  $amounts
     */
    private function sum(array $amounts): Money
    {
        return array_reduce($amounts, fn (Money $sum, Money $amount): Money => $sum->plus($amount), $this->zero());
    }

    /**
     * @param  array<array-key, Money>  $amounts
     */
    private function total(array $amounts, Entity $entity): Money
    {
        return array_reduce($amounts, fn (Money $sum, Money $amount): Money => $sum->plus($amount), Money::zero($entity->baseCurrency()));
    }

    private function zero(): Money
    {
        return Money::zero($this->parent->baseCurrency());
    }
}
