<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Treasury;

use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidMoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\Models\BankStatement;
use MohamedMoussaSoli\Accounting\Finance\Models\Cheque;
use MohamedMoussaSoli\Accounting\Finance\Models\Custody;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\Models\Transfer;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Balances\LedgerTotals;
use MohamedMoussaSoli\Accounting\Ledger\ChartOfAccounts;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;

/**
 * The cash boxes and bank accounts of an entity. Each keeps one currency on a
 * ledger account of its own, whoever posts to it.
 */
final readonly class MoneyAccounts
{
    public function __construct(
        private Entity $entity,
        private ChartOfAccounts $accounts,
        private AccountRoles $roles,
        private LedgerTotals $totals,
        private Sequences $sequences,
        private FeatureManager $features,
        private AuditLog $audit,
    ) {}

    /**
     * A cash box, which can never hold less than nothing.
     *
     * @param  Account|string  $account  an account, or the name of an account role
     * @param  Currency|string|null  $currency  the base currency when null
     */
    public function openCash(Account|string $account, Currency|string|null $currency = null): MoneyAccount
    {
        return $this->open(MoneyAccountKind::Cash, $account, $currency, ['overdraft' => 0]);
    }

    /**
     * @param  Account|string  $account  an account, or the name of an account role
     * @param  Currency|string|null  $currency  the base currency when null
     * @param  Money|null  $overdraft  how far below zero it may go, or null for no limit
     */
    public function openBank(
        Account|string $account,
        Currency|string|null $currency = null,
        ?string $bank = null,
        ?string $number = null,
        ?Money $overdraft = null,
    ): MoneyAccount {
        return $this->open(MoneyAccountKind::Bank, $account, $currency, ['bank' => $bank, 'number' => $number, 'overdraft' => $overdraft]);
    }

    /**
     * How far below zero it may go from now on.
     *
     * @param  Money|null  $overdraft  null for no limit
     */
    public function limitOverdraft(MoneyAccount|Account|string $account, ?Money $overdraft): MoneyAccount
    {
        return DB::transaction(function () use ($account, $overdraft): MoneyAccount {
            $this->sequences->lockLedger($this->entity);
            $account = $this->get($account);
            $account->update(['overdraft' => $this->overdraft($overdraft, $account->holds())]);
            $this->audit->record($this->entity->id, 'money_account.limited', $account, ['overdraft' => $overdraft === null ? null : (string) $overdraft]);

            return $account;
        });
    }

    /**
     * Forgets that an account is a cash box or a bank account, such as after a
     * mistake. The ledger account stays.
     */
    public function remove(MoneyAccount|Account|string $account): void
    {
        DB::transaction(function () use ($account): void {
            $this->sequences->lockLedger($this->entity);
            $account = $this->get($account);

            $isUsed = Transfer::query()->where('from_id', $account->id)->orWhere('to_id', $account->id)->exists()
                || Cheque::query()->where('money_account_id', $account->id)->exists()
                || Custody::query()->where('money_account_id', $account->id)->exists()
                || BankStatement::query()->where('money_account_id', $account->id)->exists();

            if ($isUsed) {
                throw new InvalidMoneyAccount("Account [{$account->account->code}] has transfers, cheques, custodies or statements.", ['account' => $account->account->code]);
            }

            $account->delete();
            $this->audit->record($this->entity->id, 'money_account.removed', $account, ['account' => $account->account->code]);
        });
    }

    /**
     * @param  MoneyAccount|Account|string  $account  or the name of an account role
     */
    public function get(MoneyAccount|Account|string $account): MoneyAccount
    {
        if ($account instanceof MoneyAccount) {
            return $account->entity_id === $this->entity->id ? $account : throw new EntityMismatch(
                "The cash or bank account does not belong to entity [{$this->entity->code}].",
                ['entity' => $this->entity->code, 'money_account' => $account->id],
            );
        }

        $account = $this->ledgerAccount($account);

        return MoneyAccount::query()->where('account_id', $account->id)->first() ?? throw new InvalidMoneyAccount(
            "Account [{$account->code}] is not a cash box or a bank account. Open it as one first.",
            ['entity' => $this->entity->code, 'account' => $account->code],
        );
    }

    /**
     * @return Collection<int, MoneyAccount>
     */
    public function all(?MoneyAccountKind $kind = null): Collection
    {
        return MoneyAccount::query()
            ->with('account')
            ->where('entity_id', $this->entity->id)
            ->when($kind, fn ($query) => $query->where('kind', $kind))
            ->get()
            ->sortBy('account.code')
            ->values();
    }

    /**
     * What it holds in its own currency, below zero when it is overdrawn.
     *
     * @param  DateTimeInterface|string|null  $asOf  the last day included, or null for everything posted
     */
    public function balance(MoneyAccount|Account|string $account, DateTimeInterface|string|null $asOf = null): Money
    {
        $account = $this->get($account);
        $totals = $this->totals->until($asOf === null ? null : LedgerDate::parse($asOf), [$account->account_id]);

        return Money::ofMinor(($totals[$account->account_id][$account->currency] ?? null)?->net() ?? 0, $account->holds());
    }

    /**
     * @param  array{bank?: string|null, number?: string|null, overdraft: Money|int|null}  $details
     */
    private function open(MoneyAccountKind $kind, Account|string $account, Currency|string|null $currency, array $details): MoneyAccount
    {
        $this->features->ensure('treasury');
        $currency = $currency === null ? $this->entity->baseCurrency() : Currency::of($currency);
        $overdraft = $details['overdraft'] instanceof Money ? $this->overdraft($details['overdraft'], $currency) : $details['overdraft'];

        return DB::transaction(function () use ($kind, $account, $currency, $details, $overdraft): MoneyAccount {
            $this->sequences->lockLedger($this->entity);
            $account = $this->ledgerAccount($account);
            $this->assertUsable($account, $currency);

            $opened = MoneyAccount::query()->create([
                'entity_id' => $this->entity->id,
                'account_id' => $account->id,
                'kind' => $kind,
                'currency' => $currency->code,
                'overdraft' => $overdraft,
            ] + $details);

            $this->audit->record($this->entity->id, 'money_account.opened', $opened, ['account' => $account->code, 'currency' => $currency->code]);

            return $opened;
        });
    }

    private function assertUsable(Account $account, Currency $currency): void
    {
        $problem = match (true) {
            $account->is_group => 'it is a group account',
            $account->is_control => 'it is a control account',
            ! in_array($account->type, [AccountType::Asset, AccountType::Liability], true) => 'it is not an asset or a liability',
            MoneyAccount::query()->where('account_id', $account->id)->exists() => 'it already is one',
            default => null,
        };

        if ($problem !== null) {
            throw new InvalidMoneyAccount("Account [{$account->code}] cannot be a cash box or a bank account: {$problem}.", ['account' => $account->code]);
        }

        $other = $account->currency ?? JournalLine::query()->where('account_id', $account->id)->where('currency', '!=', $currency->code)->value('currency');

        if ($other !== null && $other !== $currency->code) {
            throw new CurrencyMismatch("Account [{$account->code}] already holds {$other}, not {$currency->code}.", ['account' => $account->code, 'expected' => $currency->code, 'actual' => $other]);
        }
    }

    private function overdraft(?Money $overdraft, Currency $currency): ?int
    {
        if ($overdraft !== null && (! $overdraft->currency->is($currency) || $overdraft->isNegative())) {
            throw new InvalidMoneyAccount("An overdraft limit must be in {$currency->code} and not negative, [{$overdraft}] given.", ['currency' => $currency->code]);
        }

        return $overdraft?->minor;
    }

    private function ledgerAccount(Account|string $account): Account
    {
        return is_string($account) ? $this->roles->resolve($account) : $this->accounts->resolve($account);
    }
}
