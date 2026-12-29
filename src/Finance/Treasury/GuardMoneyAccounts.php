<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Treasury;

use MohamedMoussaSoli\Accounting\Accounting;
use MohamedMoussaSoli\Accounting\Contracts\PostingHook;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Exceptions\AccountInUse;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InsufficientFunds;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidReversal;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\OwnsEntries;
use MohamedMoussaSoli\Accounting\Ledger\Balances\LedgerTotals;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;

/**
 * Keeps cash boxes and bank accounts right, whoever posts to them: one
 * currency, and never further below zero than allowed, on any day.
 */
final readonly class GuardMoneyAccounts implements PostingHook
{
    public function __construct(private Accounting $accounting) {}

    public function posted(Entity $entity, JournalEntry $entry): void
    {
        $this->assertReleased($entry);

        $accounts = MoneyAccount::query()
            ->with('account')
            ->where('entity_id', $entity->id)
            ->whereIn('account_id', JournalLine::query()->where('entry_id', $entry->id)->select('account_id'))
            ->orderBy('id')
            ->get();

        foreach ($accounts as $account) {
            $lines = JournalLine::query()->where('entry_id', $entry->id)->where('account_id', $account->account_id)->get();
            $other = $lines->firstWhere('currency', '!=', $account->currency);

            if ($other !== null) {
                throw new CurrencyMismatch(
                    "Account [{$account->account->code}] only holds {$account->currency}, not {$other->currency}.",
                    ['account' => $account->account->code, 'expected' => $account->currency, 'actual' => $other->currency],
                );
            }

            if ($account->overdraft !== null
                && $lines->sum('debit') < $lines->sum('credit')
                && $this->accounting->for($entity)->features()->enabled('treasury')) {
                $this->assertFunds($entity, $entry, $account, $account->overdraft);
            }
        }
    }

    /**
     * An account that holds money keeps the settings that made it fit for it.
     */
    public function updating(Account $account): void
    {
        $fixed = ['type', 'is_group', 'is_control'];
        $money = $account->isDirty([...$fixed, 'currency']) ? MoneyAccount::query()->where('account_id', $account->id)->first() : null;

        if ($money !== null && ($account->isDirty($fixed) || $account->currency !== $money->currency)) {
            throw $this->inUse($account);
        }
    }

    public function deleting(Account $account): void
    {
        if (MoneyAccount::query()->where('account_id', $account->id)->exists()) {
            throw $this->inUse($account);
        }
    }

    private function inUse(Account $account): AccountInUse
    {
        return new AccountInUse("Account [{$account->code}] is a cash box or a bank account.", ['account' => $account->code]);
    }

    /**
     * Money that is taken out on an earlier day is also missing on every day
     * after it.
     */
    private function assertFunds(Entity $entity, JournalEntry $entry, MoneyAccount $account, int $overdraft): void
    {
        $day = $entry->entry_date->format('Y-m-d');

        $later = JournalEntry::query()->posted()
            ->join((new JournalLine)->getTable().' as line', 'line.entry_id', '=', $entry->qualifyColumn('id'))
            ->where('line.account_id', $account->account_id)
            ->where('entry_date', '>', $day)
            ->groupBy('entry_date')
            ->orderBy('entry_date')
            ->toBase()
            ->selectRaw('entry_date, SUM(line.debit) as debit, SUM(line.credit) as credit')
            ->get();

        // Counted back from what it holds now, which is never out of date.
        $balance = (new LedgerTotals($entity))->current($account->account_id, $account->currency)->net()->toInt()
            - (int) $later->sum('debit') + (int) $later->sum('credit');
        $lowest = $balance;

        foreach ($later as $movement) {
            $balance += (int) $movement->debit - (int) $movement->credit;

            if ($balance < $lowest) {
                [$lowest, $day] = [$balance, substr((string) $movement->entry_date, 0, 10)];
            }
        }

        if ($lowest < -$overdraft) {
            $lowest = Money::ofMinor($lowest, $account->currency);

            throw new InsufficientFunds(
                "Account [{$account->account->code}] would hold {$lowest} on {$day}.",
                ['account' => $account->account->code, 'balance' => (string) $lowest, 'day' => $day, 'overdraft' => (string) Money::ofMinor($overdraft, $account->currency)],
            );
        }
    }

    /**
     * An entry of a transfer, a cheque and the like is reversed through it.
     */
    private function assertReleased(JournalEntry $entry): void
    {
        $original = $entry->reversalOf;
        $owner = $original?->source;

        if ($original !== null && $owner instanceof OwnsEntries && $owner->standsOn($original)) {
            $number = (string) $owner->getAttribute('number');

            throw new InvalidReversal(
                "Entry [{$original->number}] belongs to [{$number}], which still stands. Take that back instead.",
                ['entry' => $original->id, 'owner' => $number],
            );
        }
    }
}
