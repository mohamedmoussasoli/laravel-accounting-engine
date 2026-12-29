<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Liquidity;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use MohamedMoussaSoli\Accounting\Closing\Frequency;
use MohamedMoussaSoli\Accounting\Closing\Models\RecurringEntry;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDate;
use MohamedMoussaSoli\Accounting\Finance\BaseRates;
use MohamedMoussaSoli\Accounting\Finance\Cheques\ChequeStatus;
use MohamedMoussaSoli\Accounting\Finance\Loans\LoanKind;
use MohamedMoussaSoli\Accounting\Finance\Loans\Loans;
use MohamedMoussaSoli\Accounting\Finance\Models\Cheque;
use MohamedMoussaSoli\Accounting\Finance\Treasury\MoneyAccounts;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Subledger\Models\OpenItem;

/**
 * Adds up what the books already know about money that has yet to move.
 */
final readonly class Liquidity
{
    private const int MOST_PERIODS = 400;

    public function __construct(private Entity $entity, private AccountRoles $roles, private MoneyAccounts $accounts, private Loans $loans, private BaseRates $rates) {}

    /**
     * Foreign money counts at the rate of the first day.
     *
     * @param  DateTimeInterface|string|null  $on  the day it starts from, or null for today. Invoices, cheques and loans count as they are now
     */
    public function forecast(DateTimeInterface|string $until, Frequency $by = Frequency::Weekly, DateTimeInterface|string|null $on = null): LiquidityForecast
    {
        $on = LedgerDate::parse($on ?? now());
        $until = LedgerDate::parse($until);

        if ($on->isAfter($until)) {
            throw new InvalidDate('A report cannot start after it ends.', ['from' => $on->format('Y-m-d'), 'to' => $until->format('Y-m-d')]);
        }

        $opening = $balance = $this->opening($on);
        $expected = $this->expected($on, $until);
        $periods = [];

        for ($start = $on, $number = 1; ! $start->isAfter($until); $start = $by->after($on, $number++)) {
            if ($number > self::MOST_PERIODS) {
                throw new InvalidDate('A forecast has at most '.self::MOST_PERIODS.' periods. Make them longer.', ['from' => $on->format('Y-m-d'), 'to' => $until->format('Y-m-d')]);
            }

            $end = $by->after($on, $number)->subDay()->min($until);
            $due = array_filter($expected, fn (ExpectedMoney $money): bool => ! $money->dueOn->isAfter($end) && ($number === 1 || ! $money->dueOn->isBefore($start)));
            $periods[] = $period = new LiquidityPeriod($start, $end, $balance, array_values($due));
            $balance = $period->closing();
        }

        return new LiquidityForecast($this->entity->baseCurrency(), $on, $opening, $periods);
    }

    private function opening(CarbonImmutable $on): Money
    {
        $sum = Money::zero($this->entity->baseCurrency());

        foreach ($this->accounts->all() as $account) {
            $sum = $sum->plus($this->value($this->accounts->balance($account, $on), $on));
        }

        return $sum;
    }

    /**
     * @return list<ExpectedMoney> in the order it is due
     */
    private function expected(CarbonImmutable $on, CarbonImmutable $until): array
    {
        $expected = [...$this->openItems($on), ...$this->cheques($on), ...$this->installments($on), ...$this->recurring($on, $until)];
        usort($expected, fn (ExpectedMoney $a, ExpectedMoney $b): int => $a->dueOn <=> $b->dueOn);

        return $expected;
    }

    /**
     * Invoices and bills, less what was paid on account. Advances are left out,
     * because goods settle them and not money.
     *
     * @return list<ExpectedMoney>
     */
    private function openItems(CarbonImmutable $on): array
    {
        $known = $this->roles->all();
        $expected = [];

        foreach (['accounts_receivable' => LiquiditySource::Receivables, 'accounts_payable' => LiquiditySource::Payables] as $role => $source) {
            $accounts = isset($known[$role]) ? $this->roles->accounts($role) : [];

            foreach (OpenItem::query()->open()->where('entity_id', $this->entity->id)->whereIn('account_id', $accounts)->orderBy('id')->lazy() as $item) {
                $money = $item->side === Side::Debit ? $item->openMoney() : $item->openMoney()->negated();
                $expected[] = $this->money($source, (string) $item->reference, $item->due_on, $money, $on);
            }
        }

        return $expected;
    }

    /**
     * @return list<ExpectedMoney>
     */
    private function cheques(CarbonImmutable $on): array
    {
        $cheques = Cheque::query()->open()->with('payment')->where('entity_id', $this->entity->id)->orderBy('id')->get();

        return array_values($cheques->map(fn (Cheque $cheque): ExpectedMoney => $this->money(
            LiquiditySource::Cheques,
            $cheque->number,
            $cheque->due_on,
            $cheque->status === ChequeStatus::Issued ? $cheque->money()->negated() : $cheque->money(),
            $on,
        ))->all());
    }

    /**
     * @return list<ExpectedMoney>
     */
    private function installments(CarbonImmutable $on): array
    {
        $expected = [];

        foreach ($this->loans->query()->unsettled()->orderBy('id')->get() as $loan) {
            foreach ($this->loans->state($loan)->dues as $due) {
                $money = $loan->kind === LoanKind::Lent ? $due->total() : $due->total()->negated();
                $expected[] = $this->money(LiquiditySource::Loans, $loan->name, $due->dueOn, $money, $on);
            }
        }

        return $expected;
    }

    /**
     * @return list<ExpectedMoney>
     */
    private function recurring(CarbonImmutable $on, CarbonImmutable $until): array
    {
        $accounts = $this->accounts->all()->pluck('account_id')->all();
        $expected = [];

        foreach (RecurringEntry::query()->due($until)->where('entity_id', $this->entity->id)->orderBy('id')->get() as $entry) {
            $amounts = [];

            foreach ($entry->lines as $line) {
                $account = $line['account_id'] ?? $this->roles->resolve((string) $line['role'], $line['context'])->id;

                if (in_array($account, $accounts, true)) {
                    $money = Money::of($line['amount'], $line['currency']);
                    $amounts[$line['currency']] = ($amounts[$line['currency']] ?? Money::zero($line['currency']))->plus($line['side'] === Side::Debit->value ? $money : $money->negated());
                }
            }

            $last = $entry->ends_on?->min($until) ?? $until;

            for ($step = $entry->passed; ! ($day = $entry->frequency->after($entry->starts_on, $step * $entry->every))->isAfter($last); $step++) {
                foreach ($amounts as $money) {
                    $expected[] = $this->money(LiquiditySource::Recurring, $entry->name, $day, $money, $on);
                }
            }
        }

        return array_values(array_filter($expected, fn (ExpectedMoney $money): bool => ! $money->money->isZero()));
    }

    private function money(LiquiditySource $source, string $name, CarbonImmutable $dueOn, Money $money, CarbonImmutable $on): ExpectedMoney
    {
        return new ExpectedMoney($source, $name, $dueOn, $money, $this->value($money, $on));
    }

    private function value(Money $money, CarbonImmutable $on): Money
    {
        return $this->rates->of($money->currency, null, $on)->convert($money);
    }
}
