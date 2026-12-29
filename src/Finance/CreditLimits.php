<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Exceptions\CreditLimitExceeded;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDocument;
use MohamedMoussaSoli\Accounting\Finance\Models\CreditLimit;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Subledger\Models\OpenItem;

/**
 * How much each customer may owe, in the base currency. Customers without a
 * limit may owe anything.
 */
final readonly class CreditLimits
{
    public function __construct(private Entity $entity, private AccountRoles $roles, private AuditLog $audit) {}

    /**
     * @param  Money|null  $limit  null removes it
     */
    public function set(Model $customer, ?Money $limit): void
    {
        if ($customer->getKey() === null || $limit?->isNegative()) {
            throw new InvalidDocument('A credit limit needs a saved customer and an amount that is not negative.');
        }

        if ($limit !== null && ! $limit->currency->is($this->entity->baseCurrency())) {
            throw new CurrencyMismatch("Credit limits are in {$this->entity->base_currency}.", ['expected' => $this->entity->base_currency, 'actual' => $limit->currency->code]);
        }

        $key = ['entity_id' => $this->entity->id, 'party_type' => $customer->getMorphClass(), 'party_id' => (string) $customer->getKey()];

        DB::transaction(function () use ($key, $limit): void {
            $limit === null
                ? CreditLimit::query()->where($key)->delete()
                : CreditLimit::query()->updateOrCreate($key, ['base_amount' => $limit->minor]);

            $this->audit->record($this->entity->id, 'credit_limit.set', $this->entity, ['party_type' => $key['party_type'], 'party_id' => $key['party_id'], 'limit' => $limit === null ? null : (string) $limit]);
        });
    }

    public function of(Model $customer): ?Money
    {
        $limit = CreditLimit::query()
            ->where('entity_id', $this->entity->id)
            ->where('party_type', $customer->getMorphClass())
            ->where('party_id', (string) $customer->getKey())
            ->first();

        return $limit === null ? null : Money::ofMinor($limit->base_amount, $this->entity->baseCurrency());
    }

    /**
     * What a customer owes now, less credits and advances.
     */
    public function used(Model $customer): Money
    {
        $sums = OpenItem::query()->toBase()
            ->where('entity_id', $this->entity->id)
            ->where('party_type', $customer->getMorphClass())
            ->where('party_id', (string) $customer->getKey())
            ->whereIn('account_id', [...$this->roles->accounts('accounts_receivable'), ...$this->roles->accounts('customer_advances')])
            ->groupBy('side')
            ->selectRaw('side, SUM(open_base) as base')
            ->pluck('base', 'side');

        $sum = fn (Side $side): Money => Money::ofMinor((string) ($sums[$side->value] ?? '0'), $this->entity->baseCurrency());

        return $sum(Side::Debit)->minus($sum(Side::Credit));
    }

    public function assertRoomFor(Model $customer, Money $amount): void
    {
        $limit = $this->of($customer);

        if ($limit !== null && $this->used($customer)->plus($amount)->compareTo($limit) > 0) {
            throw new CreditLimitExceeded(
                "The customer would owe {$this->used($customer)->plus($amount)}, above the limit of {$limit}.",
                ['limit' => (string) $limit, 'used' => (string) $this->used($customer), 'amount' => (string) $amount],
            );
        }
    }
}
