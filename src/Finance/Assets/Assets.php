<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Assets;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Closing\ScheduledFailure;
use MohamedMoussaSoli\Accounting\Closing\ScheduledRun;
use MohamedMoussaSoli\Accounting\Closing\Spread;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\AccountingException;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidAsset;
use MohamedMoussaSoli\Accounting\Finance\BaseRates;
use MohamedMoussaSoli\Accounting\Finance\Models\Asset;
use MohamedMoussaSoli\Accounting\Finance\Models\AssetMovement;
use MohamedMoussaSoli\Accounting\Finance\Numbering;
use MohamedMoussaSoli\Accounting\Finance\Once;
use MohamedMoussaSoli\Accounting\Finance\Percent;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\ChartOfAccounts;
use MohamedMoussaSoli\Accounting\Ledger\Dimensions;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Ledger;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Periods;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;

/**
 * Fixed assets, from the day they are bought to the day they go.
 *
 * An asset keeps the value of the day it was bought, whatever the exchange rate
 * does later. Everything that happens to it comes in order: what changes its
 * value first posts the depreciation up to that day, and only the last thing
 * that happened can be taken back.
 */
final readonly class Assets
{
    private const int MAX_MONTHS = 1200;

    public function __construct(
        private Entity $entity,
        private Ledger $ledger,
        private ChartOfAccounts $accounts,
        private AccountRoles $roles,
        private Dimensions $dimensions,
        private Periods $periods,
        private BaseRates $rates,
        private Numbering $numbers,
        private Once $once,
        private Sequences $sequences,
        private FeatureManager $features,
        private AuditLog $audit,
    ) {}

    /**
     * Starts a new asset. Without a method of depreciation it keeps its value,
     * as land does.
     */
    public function acquire(string $name, Money $cost): AssetBuilder
    {
        return new AssetBuilder($this, $name, $cost);
    }

    public function add(AssetRequest $request): Asset
    {
        try {
            return $this->once->run(Asset::class, $request->operation->idempotencyKey, $request->fingerprint(), fn (): Asset => $this->write($request));
        } catch (UniqueConstraintViolationException) {
            throw $this->invalid($request->name, "there already is one with number [{$request->number}]");
        }
    }

    /**
     * A part or an improvement that is worth more than a repair. It is spread
     * over the life that is left.
     *
     * @param  Account|string|null  $payFrom  an account or the name of an account role, or null when it is in the books already
     * @param  ExchangeRate|string|null  $rate  base currency units per one unit of a foreign cost
     */
    public function improve(Asset $asset, Money $cost, DateTimeInterface|string $on, Account|string|null $payFrom = null, ExchangeRate|string|null $rate = null): Asset
    {
        $this->features->ensure('fixed_assets');

        return $this->move($asset, $on, function (Asset $asset, AssetValue $value, CarbonImmutable $date) use ($cost, $payFrom, $rate): Asset {
            if (! $cost->isPositive()) {
                throw $this->refused($asset, 'what is added must be above zero');
            }

            if (Depreciation::isOver($asset, $value)) {
                throw $this->refused($asset, 'its life is over. Make that longer first');
            }

            $base = $this->rates->of($cost->currency, $rate, $date)->convert($cost);
            $entry = $payFrom === null ? null : $this->entry($asset, $date, "{$asset->name}, addition")
                ->debit($asset->account, $cost, base: $this->foreign($cost, $base))
                ->credit($payFrom, $cost, base: $this->foreign($cost, $base))
                ->post();

            $this->record($asset, MovementKind::Addition, $date, $entry, $cost, $base);

            return $this->changed($asset, 'improved', ['cost' => (string) $cost]);
        });
    }

    /**
     * Posts every month that has ended. An asset that fails waits for the next
     * run and does not hold up the others.
     *
     * @param  DateTimeInterface|string|null  $until  the last day to post, or null for today
     */
    public function depreciate(DateTimeInterface|string|null $until = null): ScheduledRun
    {
        $this->features->ensure('fixed_assets');
        $until = $until === null ? LedgerDate::today() : LedgerDate::parse($until);
        [$entries, $failures] = [[], []];

        $assets = $this->query()->inUse()->whereNotNull('ends_on')->where('starts_on', '<=', $until->format('Y-m-d'))->lazyById(100);

        foreach ($assets as $asset) {
            $due = Depreciation::next($asset, $this->worth($asset), $until);

            while ($due !== null) {
                try {
                    [$entry, $asset, $next] = DB::transaction(function () use ($asset, $until): array {
                        $asset = $this->current($asset);
                        $entry = $this->charge($asset, $this->worth($asset), $until);

                        return [$entry, $asset, Depreciation::next($asset, $this->worth($asset), $until)];
                    });
                } catch (AccountingException $exception) {
                    $failures[] = new ScheduledFailure($asset, $due->day, $exception);

                    break;
                }

                $due = $next;

                if ($entry !== null) {
                    $entries[] = $entry;
                }
            }
        }

        return new ScheduledRun($entries, $failures);
    }

    /**
     * Posts what an asset costs that is depreciated by what it makes.
     *
     * @param  int  $units  since the last time
     */
    public function produce(Asset $asset, int $units, DateTimeInterface|string $on): Asset
    {
        $this->features->ensure('fixed_assets');

        return $this->move($asset, $on, function (Asset $asset, AssetValue $value, CarbonImmutable $date) use ($units): Asset {
            $left = (int) $asset->life - $value->units;

            $problem = match (true) {
                $asset->method !== DepreciationMethod::Units => 'it is not depreciated by units',
                $units < 1 => 'the units must be above zero',
                $units > $left => "it only has {$left} units left. Make its life longer first",
                default => null,
            };

            if ($problem !== null) {
                throw $this->refused($asset, $problem);
            }

            $amount = Depreciation::left($asset, $value)->allocate([$units, $left - $units])[0];
            $this->post($asset, new DepreciationCharge($date, $amount), $units);

            return $this->changed($asset, 'used', ['units' => $units]);
        });
    }

    /**
     * Another idea of what is still to come. What was depreciated so far stays
     * as it is.
     *
     * @param  int|null  $life  in months from the first day it is depreciated, or in units
     * @param  Money|null  $residual  in the base currency
     * @param  string|null  $percent  a year, of a declining balance
     * @param  Account|string|null  $expenseAccount  an account, or the name of an account role
     * @param  array<string, string|array<string, int|string>>|null  $dimensions
     */
    public function change(
        Asset $asset,
        ?int $life = null,
        ?Money $residual = null,
        ?string $percent = null,
        Account|string|null $expenseAccount = null,
        ?array $dimensions = null,
    ): Asset {
        $this->features->ensure('fixed_assets');

        return DB::transaction(function () use ($asset, $life, $residual, $percent, $expenseAccount, $dimensions): Asset {
            $asset = $this->current($asset);
            $value = $this->worth($asset);

            $problem = match (true) {
                $life !== null && $asset->method === DepreciationMethod::None => 'it is not depreciated',
                $percent !== null && $asset->method !== DepreciationMethod::DecliningBalance => 'only a declining balance has a percentage',
                default => $this->problem($asset->method, $life ?? $asset->life, $percent ?? $asset->percent, $residual ?? $this->base($asset->residual), $value->bookValue(), $value->units),
            };

            $endsOn = $life === null ? $asset->ends_on : $this->endsOn($asset->method, $asset->spread, $asset->starts_on, $life);

            if ($problem === null && $life !== null && $endsOn !== null && Depreciation::nextDay($asset, $value)->isAfter($endsOn)) {
                $problem = 'its life would have ended already';
            }

            if ($problem === null && $life === null && $residual !== null && Depreciation::isOver($asset, $value)) {
                $problem = 'its life is over. Make that longer first';
            }

            if ($problem !== null) {
                throw $this->refused($asset, $problem);
            }

            $asset->update([
                'life' => $life ?? $asset->life,
                'ends_on' => $endsOn,
                'residual' => $residual === null ? $asset->residual : $residual->minor,
                'percent' => $percent ?? $asset->percent,
                'expense_account_id' => $expenseAccount === null ? $asset->expense_account_id : $this->postable($expenseAccount)->id,
                'dimensions' => $dimensions === null ? $asset->dimensions : $this->sound($dimensions),
            ]);

            return $this->changed($asset->unsetRelations(), 'changed', []);
        });
    }

    /**
     * Gives an asset another value. More than it was goes to equity, after
     * making up for what was lost before. Less than it was takes that away
     * again, and the rest is a loss.
     *
     * @param  Money  $worth  what it is worth now, in the base currency
     */
    public function revalue(Asset $asset, Money $worth, DateTimeInterface|string $on): Asset
    {
        $this->features->ensure('fixed_assets');

        return $this->move($asset, $on, function (Asset $asset, AssetValue $value, CarbonImmutable $date) use ($worth): Asset {
            $change = $worth->currency->is($value->cost->currency) ? $worth->minus($value->bookValue()) : null;

            $problem = match (true) {
                $change === null || $worth->isNegative() => "its value must be in {$this->entity->base_currency} and not negative, [{$worth}] given",
                $change->isZero() => 'it is worth that already',
                $worth->compareTo($this->base($asset->residual)) < 0 => 'its value would be below what it is worth at the end. Change that first',
                Depreciation::isOver($asset, $value) => 'its life is over. Make that longer first',
                default => null,
            };

            if ($problem !== null || $change === null) {
                throw $this->refused($asset, (string) $problem);
            }

            // What it lost so far goes off the cost, which then becomes the new value.
            $cost = $worth->minus($value->cost);
            $entry = $this->entry($asset, $date, "{$asset->name}, new value");
            $this->line($entry, Side::Debit, $asset->depreciationAccount, $value->depreciation);
            $this->line($entry, Side::Debit, $asset->account, $cost);

            [$before, $after] = [$value->surplus, $value->surplus->plus($change)];
            $this->line($entry, Side::Credit, AccountRoles::REVALUATION_SURPLUS, $this->above($after)->minus($this->above($before)));
            $this->line($entry, Side::Credit, AccountRoles::IMPAIRMENT_LOSS, $this->above($before->negated())->minus($this->above($after->negated())), $asset->dimensions);

            $this->record($asset, MovementKind::Revaluation, $date, $entry->post(), $cost, $cost, $value->depreciation->negated(), $change);

            return $this->changed($asset, 'revalued', ['worth' => (string) $worth]);
        });
    }

    /**
     * Sells an asset. With an invoice, the price waits on the asset_disposals
     * role: let a line of the invoice go there, so that it comes out at zero.
     *
     * @param  Money  $price  without taxes
     * @param  Account|string  $into  where the money went: an account, or the name of an account role
     * @param  ExchangeRate|string|null  $rate  base currency units per one unit of a foreign price
     */
    public function sell(Asset $asset, Money $price, DateTimeInterface|string $on, Account|string $into = 'asset_disposals', ExchangeRate|string|null $rate = null): Asset
    {
        return $this->remove($asset, $on, 'sold', $price, $into, $rate);
    }

    /**
     * Throws an asset away. What it was still worth is a loss.
     */
    public function scrap(Asset $asset, DateTimeInterface|string $on): Asset
    {
        return $this->remove($asset, $on, 'scrapped');
    }

    /**
     * Takes back the last thing that happened to an asset. Do it again for the
     * one before.
     *
     * @param  DateTimeInterface|string|null  $on  the day itself when null, or the first open one after it
     */
    public function undo(Asset $asset, DateTimeInterface|string|null $on = null): Asset
    {
        return DB::transaction(function () use ($asset, $on): Asset {
            $asset = $this->current($asset, disposed: true);
            $last = $asset->movements()->whereNull('undone_on')->reorder('number', 'desc')->with('entry')->first();

            if ($last === null) {
                throw $this->refused($asset, 'nothing is left to take back');
            }

            $date = $on === null ? $this->periods->openDay($last->happened_on) : LedgerDate::parse($on);

            if ($date->isBefore($last->happened_on)) {
                throw $this->refused($asset, "it only happened on {$last->happened_on->format('Y-m-d')}");
            }

            $last->update(['undone_on' => $date]);

            if ($last->entry !== null) {
                $this->ledger->reverse($last->entry, $date, "{$asset->name}, taken back");
            }

            $isGone = $asset->movements()->whereNull('undone_on')->doesntExist();
            $asset->update(['disposed_on' => $isGone ? $date : null, 'movement_count' => $asset->movement_count + 1]);

            return $this->changed($asset, 'undone', ['kind' => $last->kind->value, 'on' => $last->happened_on->format('Y-m-d')]);
        });
    }

    /**
     * @param  DateTimeInterface|string|null  $asOf  the last day included, or null for everything that happened
     */
    public function value(Asset $asset, DateTimeInterface|string|null $asOf = null): AssetValue
    {
        $this->assertOwn($asset);

        return $this->worth($asset, $asOf === null ? null : LedgerDate::parse($asOf));
    }

    /**
     * What is still to be posted, up to the end of its life.
     *
     * @return list<DepreciationCharge>
     */
    public function schedule(Asset $asset): array
    {
        $this->assertOwn($asset);

        if ($asset->ends_on === null || $asset->disposed_on !== null) {
            return [];
        }

        $value = $this->worth($asset);
        $charges = [];

        while (($charge = Depreciation::next($asset, $value, $asset->ends_on)) !== null) {
            $charges[] = $charge;
            $value = $value->after($charge);
        }

        return $charges;
    }

    /**
     * Every asset on one day, and what it is worth.
     *
     * @param  DateTimeInterface|string|null  $asOf  the last day included, or null for today
     */
    public function register(DateTimeInterface|string|null $asOf = null): AssetRegister
    {
        $asOf = $asOf === null ? LedgerDate::today() : LedgerDate::parse($asOf);
        $rows = [];

        foreach ($this->query()->with(['movements' => fn ($movements) => $this->standing($movements->getQuery(), $asOf)])->lazyById(100) as $asset) {
            $value = AssetValue::of($asset->movements, $this->entity->baseCurrency());

            if (! $value->cost->isZero() || ! $value->depreciation->isZero()) {
                $rows[] = new AssetRegisterRow($asset, $value);
            }
        }

        return new AssetRegister($this->entity->baseCurrency(), $asOf, $rows);
    }

    /**
     * @return Builder<Asset>
     */
    public function query(): Builder
    {
        return Asset::query()->where('entity_id', $this->entity->id);
    }

    private function write(AssetRequest $request): Asset
    {
        $this->features->ensure('fixed_assets');
        $operation = $request->operation;

        if (! $request->cost->isPositive()) {
            throw $this->invalid($request->name, 'its cost must be above zero');
        }

        $base = $this->baseValue($request);
        $depreciated = $request->depreciated ?? $this->base(0);
        $residual = $request->residual ?? $this->base(0);

        $problem = match (true) {
            trim($request->name) === '' || mb_strlen($request->name) > 191 => 'its name must have 1 to 191 characters',
            $request->number !== null && (trim($request->number) === '' || mb_strlen($request->number) > 100) => 'its number must have 1 to 100 characters',
            ! $depreciated->currency->is($base->currency) || $depreciated->isNegative() || $depreciated->compareTo($base) > 0 => "what was depreciated before must be in {$base->currency->code}, and not more than its cost",
            $request->payFrom !== null && ! $depreciated->isZero() => 'what is bought now was not depreciated before. Register it instead',
            $request->unitsUsed < 0 || ($request->unitsUsed > 0 && $request->method !== DepreciationMethod::Units) => 'the units it made are wrong',
            $request->startsOn->isBefore($operation->date) => 'it cannot be depreciated before it is there',
            default => $this->problem($request->method, $request->life, $request->percent, $residual, $base->minus($depreciated), $request->unitsUsed),
        };

        if ($problem !== null) {
            throw $this->invalid($request->name, $problem);
        }

        $asset = Asset::query()->create([
            'entity_id' => $this->entity->id,
            'number' => $request->number ?? $this->nextNumber($operation->date),
            'name' => $request->name,
            'category' => $request->category,
            'account_id' => $this->postable($request->account)->id,
            'depreciation_account_id' => $this->postable($request->depreciationAccount)->id,
            'expense_account_id' => $this->postable($request->expenseAccount)->id,
            'method' => $request->method,
            'spread' => $request->spread,
            'life' => $request->life,
            'percent' => $request->percent,
            'residual' => $residual->minor,
            'starts_on' => $request->startsOn,
            'ends_on' => $request->life === null ? null : $this->endsOn($request->method, $request->spread, $request->startsOn, $request->life),
            'dimensions' => $this->sound($request->dimensions),
            'movement_count' => 0,
        ] + $operation->columns($request->fingerprint()));

        $entry = $request->payFrom === null ? null : $this->entry($asset, $operation->date, $operation->memoFor("{$asset->number} {$asset->name}"))
            ->debit($asset->account, $request->cost, base: $this->foreign($request->cost, $base), reference: $operation->reference)
            ->credit($request->payFrom, $request->cost, base: $this->foreign($request->cost, $base), reference: $operation->reference)
            ->post();

        $this->record($asset, MovementKind::Addition, $operation->date, $entry, $request->cost, $base, $depreciated, units: $request->unitsUsed);

        return $this->changed($asset, 'added', ['cost' => (string) $request->cost]);
    }

    private function remove(Asset $asset, DateTimeInterface|string $on, string $event, ?Money $price = null, Account|string|null $into = null, ExchangeRate|string|null $rate = null): Asset
    {
        return $this->move($asset, $on, function (Asset $asset, AssetValue $value, CarbonImmutable $date) use ($event, $price, $into, $rate): Asset {
            if ($price !== null && ! $price->isPositive()) {
                throw $this->refused($asset, 'its price must be above zero');
            }

            $entry = $this->entry($asset, $date, "{$asset->name}, {$event}");
            $result = $value->bookValue()->negated();

            if ($price !== null && $into !== null) {
                $proceeds = $this->rates->of($price->currency, $rate, $date)->convert($price);
                $entry->debit($into, $price, base: $this->foreign($price, $proceeds));
                $result = $result->plus($proceeds);
            }

            $this->line($entry, Side::Debit, $asset->depreciationAccount, $value->depreciation);

            foreach ($this->standing($asset->movements()->getQuery())->get()->groupBy('currency') as $currency => $movements) {
                $this->line($entry, Side::Credit, $asset->account, Money::ofMinor((int) $movements->sum('amount'), (string) $currency), base: $this->base((int) $movements->sum('cost')));
            }

            $this->line($entry, Side::Credit, AccountRoles::ASSET_DISPOSAL_GAIN, $this->above($result), $asset->dimensions);
            $this->line($entry, Side::Debit, AccountRoles::ASSET_DISPOSAL_LOSS, $this->above($result->negated()), $asset->dimensions);

            // What it gained in equity over the years was never part of a profit.
            $surplus = $this->above($value->surplus);
            $this->line($entry, Side::Debit, AccountRoles::REVALUATION_SURPLUS, $surplus);
            $this->line($entry, Side::Credit, AccountRoles::RETAINED_EARNINGS, $surplus);

            $this->record($asset, MovementKind::Disposal, $date, $entry->post(), $value->cost->negated(), $value->cost->negated(), $value->depreciation->negated(), $value->surplus->negated());
            $asset->update(['disposed_on' => $date]);

            return $this->changed($asset, $event, $price === null ? [] : ['price' => (string) $price]);
        });
    }

    /**
     * Does something to an asset under the ledger lock, after its depreciation
     * up to that day.
     *
     * @param  callable(Asset, AssetValue, CarbonImmutable): Asset  $change
     */
    private function move(Asset $asset, DateTimeInterface|string $on, callable $change): Asset
    {
        $date = LedgerDate::parse($on);

        return DB::transaction(function () use ($asset, $date, $change): Asset {
            $asset = $this->current($asset);
            $last = $this->standing($asset->movements()->getQuery())->reorder('number', 'desc')->firstOrFail();

            if ($date->isBefore($last->happened_on)) {
                throw $this->refused($asset, "something already happened to it on {$last->happened_on->format('Y-m-d')}. Take that back first");
            }

            while ($this->charge($asset, $this->worth($asset), $date, broken: true) !== null) {
                continue;
            }

            return $change($asset, $this->worth($asset), $date);
        });
    }

    /**
     * Posts the next month that is due, if there is one.
     */
    private function charge(Asset $asset, AssetValue $value, CarbonImmutable $until, bool $broken = false): ?JournalEntry
    {
        $charge = Depreciation::next($asset, $value, $until, $broken);

        return $charge === null ? null : $this->post($asset, $charge);
    }

    private function post(Asset $asset, DepreciationCharge $charge, int $units = 0): ?JournalEntry
    {
        $entry = $charge->amount->isZero() ? null : $this->entry($asset, $charge->day, "{$asset->name}, depreciation")
            ->debit($asset->expenseAccount, $charge->amount, dimensions: $asset->dimensions)
            ->credit($asset->depreciationAccount, $charge->amount)
            ->post();

        $this->record($asset, MovementKind::Depreciation, $charge->day, $entry, $this->base(0), $this->base(0), $charge->amount, units: $units);

        return $entry;
    }

    private function record(
        Asset $asset,
        MovementKind $kind,
        CarbonImmutable $date,
        ?JournalEntry $entry,
        Money $amount,
        Money $cost,
        ?Money $depreciation = null,
        ?Money $surplus = null,
        int $units = 0,
    ): void {
        $asset->update(['movement_count' => $asset->movement_count + 1]);

        $asset->movements()->create([
            'number' => $asset->movement_count,
            'kind' => $kind,
            'happened_on' => $date,
            'currency' => $amount->currency->code,
            'amount' => $amount->minor,
            'cost' => $cost->minor,
            'depreciation' => $depreciation === null ? 0 : $depreciation->minor,
            'surplus' => $surplus === null ? 0 : $surplus->minor,
            'units' => $units,
            'entry_id' => $entry?->id,
        ]);
    }

    /**
     * Adds a line for a signed amount, and none for zero.
     *
     * @param  array<string, string|array<string, int|string>>  $dimensions
     */
    private function line(JournalBuilder $entry, Side $side, Account|string $account, Money $amount, array $dimensions = [], ?Money $base = null): void
    {
        if ($amount->isZero()) {
            return;
        }

        $base = $base === null ? null : $this->foreign($amount, $base->abs());

        ($side === Side::Debit) === $amount->isPositive()
            ? $entry->debit($account, $amount->abs(), base: $base, dimensions: $dimensions)
            : $entry->credit($account, $amount->abs(), base: $base, dimensions: $dimensions);
    }

    /**
     * Only money in another currency needs a value next to it.
     */
    private function foreign(Money $amount, Money $base): ?Money
    {
        return $amount->currency->is($base->currency) ? null : $base;
    }

    private function above(Money $amount): Money
    {
        return $amount->isPositive() ? $amount : Money::zero($amount->currency);
    }

    private function base(int $minor): Money
    {
        return Money::ofMinor($minor, $this->entity->baseCurrency());
    }

    private function baseValue(AssetRequest $request): Money
    {
        $currency = $this->entity->baseCurrency();
        [$cost, $base] = [$request->cost, $request->base];

        $problem = match (true) {
            $base === null => null,
            $request->rate !== null => 'give either a rate or what it cost in the base currency, not both',
            $cost->currency->is($currency) || ! $base->currency->is($currency) || ! $base->isPositive() => "only a foreign cost is worth something else, above zero and in {$currency->code}",
            default => null,
        };

        if ($problem !== null) {
            throw $this->invalid($request->name, $problem);
        }

        return $base ?? $this->rates->of($cost->currency, $request->rate, $request->operation->date)->convert($cost);
    }

    /**
     * What is wrong with the way an asset is to be depreciated.
     */
    private function problem(DepreciationMethod $method, ?int $life, ?string $percent, Money $residual, Money $bookValue, int $unitsUsed): ?string
    {
        return match (true) {
            ! $residual->currency->is($bookValue->currency) || $residual->isNegative() || $residual->compareTo($bookValue) > 0 => "what it is worth at the end must be in {$bookValue->currency->code}, and not more than it is worth now",
            $method === DepreciationMethod::Units && $life <= $unitsUsed => 'it has no units left to make',
            $method->followsTime() && ($life < 1 || $life > self::MAX_MONTHS) => 'its life must be 1 to '.self::MAX_MONTHS.' months',
            $method === DepreciationMethod::DecliningBalance && ! Percent::isBetween((string) $percent, 0, 100, orLowest: false) => 'the percentage must be above 0 and at most 100',
            default => null,
        };
    }

    private function endsOn(DepreciationMethod $method, Spread $spread, CarbonImmutable $startsOn, int $months): ?CarbonImmutable
    {
        return match (true) {
            ! $method->followsTime() => null,
            $spread === Spread::Daily => $startsOn->addMonthsNoOverflow($months)->subDay(),
            default => $startsOn->startOfMonth()->addMonths($months)->subDay(),
        };
    }

    /**
     * People also give numbers themselves, so the next one may be taken.
     */
    private function nextNumber(CarbonImmutable $date): string
    {
        do {
            $number = $this->numbers->next('asset', $date);
        } while ($this->query()->where('number', $number)->exists());

        return $number;
    }

    /**
     * @param  array<string, string|array<string, int|string>>  $dimensions
     * @return array<string, string|array<string, int|string>>
     */
    private function sound(array $dimensions): array
    {
        if ($dimensions !== []) {
            $this->features->ensure('dimensions');
            $this->dimensions->split($dimensions, $this->base(0), $this->base(0));
        }

        return $dimensions;
    }

    private function postable(Account|string $account): Account
    {
        $account = is_string($account) ? $this->roles->resolve($account) : $this->accounts->resolve($account);

        return $account->is_group || $account->is_control
            ? throw new InvalidAsset("Account [{$account->code}] is a group or a control account, which an asset cannot use.", ['account' => $account->code])
            : $account;
    }

    private function entry(Asset $asset, CarbonImmutable $day, string $memo): JournalBuilder
    {
        $asset->loadMissing(['account', 'depreciationAccount', 'expenseAccount']);

        return (new JournalBuilder($this->ledger, (string) config('accounting.finance.journals.assets')))->on($day)->memo($memo)->source($asset);
    }

    private function worth(Asset $asset, ?CarbonImmutable $asOf = null): AssetValue
    {
        return AssetValue::of($this->standing($asset->movements()->getQuery(), $asOf)->get(), $this->entity->baseCurrency());
    }

    /**
     * Without what was taken back by then.
     *
     * @param  Builder<AssetMovement>  $movements
     * @return Builder<AssetMovement>
     */
    private function standing(Builder $movements, ?CarbonImmutable $asOf = null): Builder
    {
        return $asOf === null
            ? $movements->whereNull('undone_on')
            : $movements->where('happened_on', '<=', $asOf->format('Y-m-d'))
                ->where(fn (Builder $query) => $query->whereNull('undone_on')->orWhere('undone_on', '>', $asOf->format('Y-m-d')));
    }

    /**
     * Read again under the ledger lock, and still in use.
     */
    private function current(Asset $asset, bool $disposed = false): Asset
    {
        $this->assertOwn($asset);
        $this->sequences->lockLedger($this->entity);
        $asset = $this->sequences->lockRow($asset);

        return $asset->disposed_on !== null && ! $disposed
            ? throw $this->refused($asset, "it is gone since {$asset->disposed_on->format('Y-m-d')}")
            : $asset;
    }

    private function assertOwn(Asset $asset): void
    {
        if ($asset->entity_id !== $this->entity->id) {
            throw new EntityMismatch("The asset does not belong to entity [{$this->entity->code}].", ['entity' => $this->entity->code, 'asset' => $asset->id]);
        }
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function changed(Asset $asset, string $event, array $details): Asset
    {
        $this->audit->record($this->entity->id, "asset.{$event}", $asset, ['number' => $asset->number] + $details);

        return $asset;
    }

    private function invalid(string $name, string $problem): InvalidAsset
    {
        return new InvalidAsset("The asset [{$name}] cannot be added: {$problem}.", ['name' => $name]);
    }

    private function refused(Asset $asset, string $problem): InvalidAsset
    {
        return new InvalidAsset("Asset [{$asset->number}] cannot be changed: {$problem}.", ['asset' => $asset->id]);
    }
}
