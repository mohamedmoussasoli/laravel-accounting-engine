<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Rates\RateFinder;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidExchangeRate;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Dimensions;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Journals;
use MohamedMoussaSoli\Accounting\Ledger\Ledger;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Posting\PreparedEntry;
use MohamedMoussaSoli\Accounting\Ledger\Posting\PreparedLine;

/**
 * Shows foreign money, and what is owed in it, at the rate of the last day of a
 * period. Only monetary accounts take part: an advance or a machine keeps the
 * value of the day it was bought.
 *
 * The entry is reversed on the next day, so that what is settled later is still
 * compared with its original value.
 */
final readonly class Revaluation
{
    public function __construct(
        private Entity $entity,
        private Ledger $ledger,
        private Holdings $holdings,
        private AccountRoles $roles,
        private Journals $journals,
        private Dimensions $dimensions,
        private RateFinder $rates,
        private FeatureManager $features,
    ) {}

    /**
     * What post() would do now, without doing it.
     *
     * @param  array<string, string>  $rates  base currency units per one unit, by currency, instead of the stored ones
     * @param  string|null  $rateType  which stored rates to use, instead of the one in the config
     * @return list<RevaluedBalance>
     */
    public function preview(DateTimeInterface|string $on, array $rates = [], ?string $rateType = null): array
    {
        $on = LedgerDate::parse($on);
        $base = $this->entity->baseCurrency();
        $known = $this->given($rates, $on);
        $rateType ??= config('accounting.closing.rate_type');
        $changed = [];

        $accounts = Account::query()->where('entity_id', $this->entity->id)->where('is_monetary', true)->where('is_group', false)->get();

        foreach ($this->holdings->until($on, $accounts) as $holding) {
            if ($holding->currency->is($base)) {
                continue;
            }

            $amount = Money::ofMinor($holding->totals->net(), $holding->currency);
            $booked = Money::ofMinor($holding->totals->baseNet(), $base);
            // Without any money left, what remains in the books is a difference.
            $rate = $amount->isZero() ? null : $known[$holding->currency->code] ??= $this->rates->find($this->entity, $holding->currency, $base, $on, $rateType);
            $balance = new RevaluedBalance($holding->account, $amount, $booked, $rate?->convert($amount) ?? Money::zero($base), $rate, $holding->partyType, $holding->partyId);

            if (! $balance->difference()->isZero()) {
                $changed[] = $balance;
            }
        }

        return $changed;
    }

    /**
     * Doing it again posts only what has changed since, so it is safe to repeat
     * after a late entry or a corrected rate.
     *
     * @param  array<string, string>  $rates  base currency units per one unit, by currency, instead of the stored ones
     * @param  string|null  $rateType  which stored rates to use, instead of the one in the config
     * @param  bool  $adjusting  posts to the adjusting period on the last day of the year
     * @param  array<string, string|array<string, int|string>>  $dimensions  of the gain or loss, see JournalBuilder::debit()
     * @return JournalEntry|null null when every balance is right already. Its reversal is on the next day
     */
    public function post(
        DateTimeInterface|string $on,
        array $rates = [],
        ?string $rateType = null,
        bool $adjusting = false,
        bool $allowSoftClosed = false,
        array $dimensions = [],
    ): ?JournalEntry {
        $this->features->ensure('fx_revaluation');
        $on = LedgerDate::parse($on);

        return DB::transaction(function () use ($on, $rates, $rateType, $adjusting, $allowSoftClosed, $dimensions): ?JournalEntry {
            $this->ledger->lockComplete();
            $balances = $this->preview($on, $rates, $rateType);

            if ($balances === []) {
                return null;
            }

            $entry = $this->ledger->postPrepared(new PreparedEntry(
                entity: $this->entity,
                journal: $this->journals->get((string) config('accounting.closing.journals.revaluation')),
                date: $on,
                lines: $this->lines($balances, $on, $dimensions),
                memo: "Exchange rates of {$on->format('Y-m-d')}",
                type: EntryType::Revaluation,
                adjusting: $adjusting,
                allowSoftClosed: $allowSoftClosed,
                allowControlAccounts: true,
            ));

            $this->ledger->reverse($entry, $on->addDay(), allowSoftClosed: $allowSoftClosed);

            return $entry;
        });
    }

    /**
     * @param  list<RevaluedBalance>  $balances
     * @param  array<string, string|array<string, int|string>>  $dimensions
     * @return list<PreparedLine>
     */
    private function lines(array $balances, CarbonImmutable $on, array $dimensions): array
    {
        $lines = [];
        $gain = $loss = Money::zero($this->entity->baseCurrency());

        foreach ($balances as $balance) {
            $difference = $balance->difference();
            $isGain = $difference->isPositive();

            $lines[] = PreparedLine::valued(
                $isGain ? Side::Debit : Side::Credit,
                $balance->account,
                Money::zero($balance->amount->currency),
                $difference->abs(),
                $on,
                $balance->partyType,
                $balance->partyId,
                $balance->rate === null ? null : "{$balance->amount} at {$balance->rate->toDecimal()}",
            );

            [$gain, $loss] = $isGain ? [$gain->plus($difference), $loss] : [$gain, $loss->minus($difference)];
        }

        if ($dimensions !== []) {
            $this->features->ensure('dimensions');
        }

        foreach ([[Side::Credit, AccountRoles::UNREALIZED_GAIN, $gain], [Side::Debit, AccountRoles::UNREALIZED_LOSS, $loss]] as [$side, $role, $total]) {
            if (! $total->isZero()) {
                $lines[] = PreparedLine::valued($side, $this->roles->resolve($role), $total, $total, $on, shares: $this->dimensions->split($dimensions, $total, $total));
            }
        }

        return $lines;
    }

    /**
     * @param  array<string, string>  $rates
     * @return array<string, ExchangeRate>
     */
    private function given(array $rates, CarbonImmutable $on): array
    {
        $base = $this->entity->baseCurrency();
        $given = [];

        foreach ($rates as $code => $rate) {
            $currency = Currency::of($code);

            if ($currency->is($base)) {
                throw new InvalidExchangeRate("Money in the base currency {$base->code} needs no rate.", ['currency' => $base->code]);
            }

            $given[$currency->code] = ExchangeRate::of($currency, $base, $rate, $on);
        }

        return $given;
    }
}
