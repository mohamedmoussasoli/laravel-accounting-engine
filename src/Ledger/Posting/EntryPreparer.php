<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Posting;

use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Rates\RateFinder;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidEntry;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\ChartOfAccounts;
use MohamedMoussaSoli\Accounting\Ledger\Dimensions;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Journals;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * Finds the accounts of a request and converts its amounts to the base currency.
 */
final readonly class EntryPreparer
{
    public function __construct(
        private Entity $entity,
        private ChartOfAccounts $accounts,
        private AccountRoles $roles,
        private Journals $journals,
        private RateFinder $rates,
        private Dimensions $dimensions,
        private FeatureManager $features,
    ) {}

    public function prepare(EntryRequest $request): PreparedEntry
    {
        if ($request->idempotencyKey !== null && ($request->idempotencyKey === '' || mb_strlen($request->idempotencyKey) > 191)) {
            throw new InvalidEntry('An idempotency key must have 1 to 191 characters.');
        }

        $this->assertSaved($request->source, 'source');

        $lines = array_map(fn (LineInput $line): PreparedLine => $this->line($line, $request), $request->lines);
        $lines = $request->balanceWith === null ? $lines : $this->balanced($lines, $request->balanceWith, $request);

        if (count($lines) < 2) {
            throw new InvalidEntry('An entry needs at least two lines.', ['lines' => count($lines)]);
        }

        return new PreparedEntry(
            entity: $this->entity,
            journal: $this->journals->get($request->journal),
            date: $request->date,
            lines: $lines,
            memo: $request->memo,
            type: $request->type,
            adjusting: $request->adjusting,
            sourceType: $request->source?->getMorphClass(),
            sourceId: $request->source === null ? null : (string) $request->source->getKey(),
            idempotencyKey: $request->idempotencyKey,
            fingerprint: $request->idempotencyKey === null ? null : $request->fingerprint(),
            allowSoftClosed: $request->allowSoftClosed,
            allowControlAccounts: $request->allowControlAccounts,
            sourceEvent: $request->sourceEvent,
        );
    }

    private function line(LineInput $input, EntryRequest $request): PreparedLine
    {
        $isBaseOnly = $input->money->isZero() && $input->base !== null;

        if (! $input->money->isPositive() && ! $isBaseOnly) {
            throw new InvalidEntry("A line amount must be above zero, [{$input->money}] given. Use the other side instead of a negative.");
        }

        $this->assertSaved($input->party, 'party');

        $account = is_string($input->account)
            ? $this->roles->resolve($input->account, $input->context)
            : $this->accounts->resolve($input->account);

        [$base, $rate] = $this->convert($input, $request);

        if ($input->dimensions !== []) {
            $this->features->ensure('dimensions');
        }

        return PreparedLine::converted($input, $account, $base, $rate, $this->dimensions->split($input->dimensions, $input->money, $base));
    }

    /**
     * @return array{Money, ExchangeRate}
     */
    private function convert(LineInput $input, EntryRequest $request): array
    {
        $from = $input->money->currency;
        $to = $this->entity->baseCurrency();

        if ($input->rate !== null && $input->base !== null) {
            throw new InvalidEntry('Give a line either a rate or a base amount, not both.');
        }

        if ($input->base !== null) {
            return $this->fromBaseAmount($input->money, $input->base, $to, $request);
        }

        $rate = match (true) {
            $input->rate instanceof ExchangeRate => $input->rate,
            is_string($input->rate) => ExchangeRate::of($from, $to, $input->rate, $request->date),
            default => $this->rates->find($this->entity, $from, $to, $request->date, $request->rateType),
        };

        if (! $rate->to->is($to)) {
            throw new CurrencyMismatch(
                "The rate converts to {$rate->to->code}, but the base currency is {$to->code}.",
                ['expected' => $to->code, 'actual' => $rate->to->code],
            );
        }

        $base = $rate->convert($input->money);

        if ($from->is($to) && ! $base->equals($input->money)) {
            throw new InvalidEntry('A line in the base currency cannot have a rate other than 1.', ['rate' => $rate->toDecimal()]);
        }

        return [$base, $rate];
    }

    /**
     * @return array{Money, ExchangeRate}
     */
    private function fromBaseAmount(Money $money, Money $base, Currency $baseCurrency, EntryRequest $request): array
    {
        if (! $base->currency->is($baseCurrency)) {
            throw new CurrencyMismatch(
                "The base amount is in {$base->currency->code}, but the base currency is {$baseCurrency->code}.",
                ['expected' => $baseCurrency->code, 'actual' => $base->currency->code],
            );
        }

        if ($base->isNegative() || ($base->isZero() && $money->isZero())) {
            throw new InvalidEntry("A base amount must be above zero, [{$base}] given.");
        }

        if ($money->currency->is($baseCurrency) && ! $base->equals($money)) {
            throw new InvalidEntry('A line in the base currency cannot have a different base amount.', ['amount' => (string) $money, 'base' => (string) $base]);
        }

        return [$base, ExchangeRate::implied($money, $base, $request->date)];
    }

    /**
     * @param  list<PreparedLine>  $lines
     * @return list<PreparedLine>
     */
    private function balanced(array $lines, Account|string $account, EntryRequest $request): array
    {
        $missing = array_reduce(
            $lines,
            fn (Money $sum, PreparedLine $line): Money => $line->side === Side::Debit ? $sum->plus($line->base) : $sum->minus($line->base),
            Money::zero($this->entity->baseCurrency()),
        );

        if ($missing->isZero()) {
            return $lines;
        }

        $side = $missing->isPositive() ? Side::Credit : Side::Debit;

        return [...$lines, $this->line(new LineInput($side, $account, $missing->abs()), $request)];
    }

    private function assertSaved(?Model $model, string $what): void
    {
        if ($model !== null && $model->getKey() === null) {
            throw new InvalidEntry("The {$what} of an entry must be saved first.", ['model' => $model::class]);
        }
    }
}
