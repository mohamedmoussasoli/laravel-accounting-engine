<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

final readonly class PaymentRequest
{
    /**
     * @param  list<PaymentAllocation>  $allocations
     * @param  list<PaymentDeduction>  $deductions
     */
    public function __construct(
        public PaymentKind $kind,
        public Model $party,
        public Money $amount,
        public CarbonImmutable $date,
        public Account|string $account,
        public ExchangeRate|string|null $rate,
        public array $allocations,
        public bool $settlesOldest,
        public array $deductions,
        public ?string $reference,
        public ?string $memo,
        public ?Model $source,
        public ?string $idempotencyKey,
    ) {}

    /**
     * Recognises the same request again.
     */
    public function fingerprint(): string
    {
        $key = fn (Model $model): array => [$model->getMorphClass(), (string) $model->getKey()];
        $account = fn (Account|string $account): string => is_string($account) ? "role:{$account}" : "account:{$account->id}";
        $money = fn (?Money $money): ?string => $money === null ? null : (string) $money;

        return hash('sha256', json_encode([
            $this->kind->value,
            $key($this->party),
            (string) $this->amount,
            $this->date->format('Y-m-d'),
            $account($this->account),
            $this->rate instanceof ExchangeRate ? $this->rate->toDecimal() : $this->rate,
            array_map(fn (PaymentAllocation $allocation): array => [$key($allocation->target), $money($allocation->amount), $money($allocation->paying)], $this->allocations),
            $this->settlesOldest,
            array_map(fn (PaymentDeduction $deduction): array => [$account($deduction->account), $money($deduction->amount), $deduction->dimensions], $this->deductions),
        ], JSON_THROW_ON_ERROR));
    }
}
