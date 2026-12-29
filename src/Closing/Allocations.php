<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Approvals\Approvals;
use MohamedMoussaSoli\Accounting\Closing\Models\Allocation;
use MohamedMoussaSoli\Accounting\Closing\Models\AllocationAccount;
use MohamedMoussaSoli\Accounting\Closing\Models\AllocationTarget;
use MohamedMoussaSoli\Accounting\Contracts\ActorResolver;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidAllocation;
use MohamedMoussaSoli\Accounting\Ledger\Balances\Activity;
use MohamedMoussaSoli\Accounting\Ledger\ChartOfAccounts;
use MohamedMoussaSoli\Accounting\Ledger\Dimensions;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryStatus;
use MohamedMoussaSoli\Accounting\Ledger\Ledger;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\Dimension;
use MohamedMoussaSoli\Accounting\Ledger\Models\DimensionValue;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;

/**
 * Moves shared costs, such as the rent of the head office, to the cost centers
 * that use them. The accounts keep their totals: only the centers change.
 */
final readonly class Allocations
{
    public function __construct(
        private Entity $entity,
        private Ledger $ledger,
        private ChartOfAccounts $accounts,
        private Dimensions $dimensions,
        private Activity $activity,
        private Approvals $approvals,
        private Sequences $sequences,
        private FeatureManager $features,
        private AuditLog $audit,
        private ActorResolver $actors,
    ) {}

    /**
     * @param  string  $name  its own within the entity
     * @param  list<Account|string>  $accounts  accounts or their codes. A group stands for everything below it
     * @param  Dimension|string  $dimension  such as 'cost_center'
     * @param  DimensionValue|string|null  $from  where the costs were posted, with everything below it. null takes the costs without a value
     * @param  array<string, int|string>  $to  ratios by value code: ['A' => 60, 'B' => 40]
     */
    public function create(string $name, array $accounts, Dimension|string $dimension, DimensionValue|string|null $from, array $to): Allocation
    {
        $this->features->ensure('allocations');

        if (trim($name) === '' || mb_strlen($name) > 191) {
            throw new InvalidAllocation('An allocation needs a name of 1 to 191 characters.');
        }

        $accounts = array_map(fn (Account|string $account): Account => $this->accounts->resolve($account), $accounts);

        if ($accounts === []) {
            throw new InvalidAllocation("The allocation [{$name}] needs at least one account.", ['name' => $name]);
        }

        foreach ($accounts as $account) {
            if (! $account->type->isProfitOrLoss()) {
                throw new InvalidAllocation("The allocation [{$name}] is about costs and revenue, which [{$account->code}] is not.", ['name' => $name, 'account' => $account->code]);
            }
        }

        $dimension = $this->dimensions->resolve($dimension);
        $from = $from === null ? null : $this->dimensions->value($dimension, $from);
        $targets = $this->targets($name, $dimension, $from, $to);

        try {
            return DB::transaction(function () use ($name, $accounts, $dimension, $from, $targets): Allocation {
                $this->sequences->lockLedger($this->entity);

                $allocation = Allocation::query()->create([
                    'entity_id' => $this->entity->id,
                    'name' => $name,
                    'dimension_id' => $dimension->id,
                    'from_value_id' => $from?->id,
                    'planned_by' => $this->actors->actorId(),
                ]);

                foreach (array_unique(array_map(fn (Account $account): int => $account->id, $accounts)) as $accountId) {
                    AllocationAccount::query()->create(['allocation_id' => $allocation->id, 'account_id' => $accountId]);
                }

                $this->storeTargets($allocation, $targets);
                $this->audit->record($this->entity->id, 'allocation.created', $allocation, ['name' => $name, 'to' => $this->ratios($targets)]);

                return $allocation;
            });
        } catch (UniqueConstraintViolationException) {
            throw new InvalidAllocation("There already is an allocation [{$name}].", ['name' => $name]);
        }
    }

    /**
     * Uses other ratios from now on. Entries that were posted stay.
     *
     * @param  array<string, int|string>  $to  ratios by value code
     */
    public function change(Allocation $allocation, array $to): Allocation
    {
        $this->features->ensure('allocations');
        $this->assertOwn($allocation);
        $allocation->loadMissing(['dimension', 'fromValue']);
        $targets = $this->targets($allocation->name, $allocation->dimension, $allocation->fromValue, $to);

        return DB::transaction(function () use ($allocation, $targets): Allocation {
            $this->sequences->lockLedger($this->entity);
            $allocation = $this->sequences->lockRow($allocation);

            AllocationTarget::query()->where('allocation_id', $allocation->id)->delete();
            $this->storeTargets($allocation, $targets);
            $allocation->update(['planned_by' => $this->actors->actorId()]);
            $this->audit->record($this->entity->id, 'allocation.changed', $allocation, ['name' => $allocation->name, 'to' => $this->ratios($targets)]);

            return $allocation;
        });
    }

    /**
     * What post() would move now, without doing it.
     *
     * @return list<SharedCost>
     */
    public function preview(Allocation $allocation, DateTimeInterface|string $from, DateTimeInterface|string $to): array
    {
        $this->assertOwn($allocation);
        $allocation->loadMissing(['dimension', 'fromValue']);
        [$from, $to] = [LedgerDate::parse($from), LedgerDate::parse($to)];

        if ($from->isAfter($to)) {
            throw new InvalidAllocation('An allocation cannot start after it ends.', ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')]);
        }

        $ids = [];

        foreach ($allocation->accounts()->with('account')->get() as $row) {
            array_push($ids, ...$this->accounts->branch($row->account));
        }

        $accounts = Account::query()->whereIn('id', $ids)->orderBy('code')->get();
        $byValue = $this->activity->byValue($from, $to, $ids, $allocation->dimension);

        return $allocation->fromValue === null
            ? $this->unassigned($accounts->all(), $this->activity->byAccount($from, $to, $ids), $byValue)
            : $this->assigned($accounts->all(), $this->dimensions->branch($allocation->fromValue), $byValue);
    }

    /**
     * Moves what was posted between two days, on the last of them. Doing it
     * again only moves what has been added since.
     *
     * @param  array<string, int|string>|null  $ratios  of this time only, such as the hours of the month, by value code
     * @param  bool  $adjusting  posts to the adjusting period on the last day of the year
     * @param  array<string, string|array<string, int|string>>  $dimensions  other dimensions that the accounts ask for
     * @return JournalEntry|null null when there is nothing to move. It may be waiting for approval
     */
    public function post(
        Allocation $allocation,
        DateTimeInterface|string $from,
        DateTimeInterface|string $to,
        ?array $ratios = null,
        bool $adjusting = false,
        bool $allowSoftClosed = false,
        array $dimensions = [],
    ): ?JournalEntry {
        $this->features->ensure('allocations');
        $this->assertOwn($allocation);
        $to = LedgerDate::parse($to);

        return DB::transaction(function () use ($allocation, $from, $to, $ratios, $adjusting, $allowSoftClosed, $dimensions): ?JournalEntry {
            $this->ledger->lockComplete();
            $allocation = $this->sequences->lockRow($allocation);
            $this->assertNothingWaits($allocation);

            $costs = $this->preview($allocation, $from, $to);

            if ($costs === []) {
                return null;
            }

            $ratios = $this->ratios($ratios === null
                ? $allocation->targets()->with('value')->get()->map(fn (AllocationTarget $target): array => [$target->value, $target->ratio])->all()
                : $this->targets($allocation->name, $allocation->dimension, $allocation->fromValue, $ratios));

            return $this->approvals->post($this->entry($allocation, $costs, $ratios, $to, $adjusting, $allowSoftClosed, $dimensions));
        });
    }

    /**
     * @return Builder<Allocation>
     */
    public function query(): Builder
    {
        return Allocation::query()->where('entity_id', $this->entity->id);
    }

    /**
     * @param  non-empty-list<SharedCost>  $costs
     * @param  array<string, string>  $ratios
     * @param  array<string, string|array<string, int|string>>  $dimensions
     */
    private function entry(Allocation $allocation, array $costs, array $ratios, CarbonImmutable $on, bool $adjusting, bool $allowSoftClosed, array $dimensions): JournalBuilder
    {
        $entry = (new JournalBuilder($this->ledger, (string) config('accounting.closing.journals.allocations')))->on($on)->memo($allocation->name)->source($allocation);

        if ($adjusting) {
            $entry->adjusting();
        }

        if ($allowSoftClosed) {
            $entry->allowSoftClosed();
        }

        $move = fn (Account $account, Money $amount, array $to) => $amount->isPositive()
            ? $entry->debit($account, $amount, dimensions: $to + $dimensions)
            : $entry->credit($account, $amount->abs(), dimensions: $to + $dimensions);
        $code = $allocation->dimension->code;
        /** @var array<int, array{Account, Money}> $totals */
        $totals = [];

        foreach ($costs as $cost) {
            $move($cost->account, $cost->amount->negated(), $cost->value === null ? [] : [$code => $cost->value->code]);
            $totals[$cost->account->id] = [$cost->account, ($totals[$cost->account->id][1] ?? Money::zero($cost->amount->currency))->plus($cost->amount)];
        }

        foreach ($totals as [$account, $total]) {
            // Two places can hold opposite amounts, which leaves nothing to share.
            if (! $total->isZero()) {
                $move($account, $total, [$code => $ratios]);
            }
        }

        return $entry;
    }

    /**
     * @param  array<int, Account>  $accounts
     * @param  list<int>  $valueIds
     * @param  array<int, array<int, Money>>  $byValue
     * @return list<SharedCost>
     */
    private function assigned(array $accounts, array $valueIds, array $byValue): array
    {
        $values = DimensionValue::query()->whereIn('id', $valueIds)->orderBy('code')->get();
        $costs = [];

        foreach ($accounts as $account) {
            foreach ($values as $value) {
                $amount = $byValue[$account->id][$value->id] ?? null;

                if ($amount !== null && ! $amount->isZero()) {
                    $costs[] = new SharedCost($account, $value, $amount);
                }
            }
        }

        return $costs;
    }

    /**
     * @param  array<int, Account>  $accounts
     * @param  array<int, Money>  $byAccount
     * @param  array<int, array<int, Money>>  $byValue
     * @return list<SharedCost>
     */
    private function unassigned(array $accounts, array $byAccount, array $byValue): array
    {
        $costs = [];

        foreach ($accounts as $account) {
            $amount = array_reduce(
                $byValue[$account->id] ?? [],
                fn (Money $left, Money $assigned): Money => $left->minus($assigned),
                $byAccount[$account->id] ?? Money::zero($this->entity->baseCurrency()),
            );

            if (! $amount->isZero()) {
                $costs[] = new SharedCost($account, null, $amount);
            }
        }

        return $costs;
    }

    /**
     * @param  array<string, int|string>  $to
     * @return list<array{DimensionValue, string}>
     */
    private function targets(string $name, Dimension $dimension, ?DimensionValue $from, array $to): array
    {
        if ($to === []) {
            throw new InvalidAllocation("The allocation [{$name}] needs at least one value to go to.", ['name' => $name]);
        }

        // Refuses ratios that are no numbers, negative, or all zero.
        Money::zero($this->entity->baseCurrency())->allocate($to);
        $source = $from === null ? [] : $this->dimensions->branch($from);
        $targets = [];

        foreach ($to as $code => $ratio) {
            $value = $this->dimensions->value($dimension, (string) $code);

            $problem = match (true) {
                $value->is_group => 'is a group',
                in_array($value->id, $source, true) => 'is where the costs come from',
                default => null,
            };

            if ($problem !== null) {
                throw new InvalidAllocation("The allocation [{$name}] cannot go to [{$value->code}], which {$problem}.", ['name' => $name, 'value' => $value->code]);
            }

            $targets[] = [$value, (string) $ratio];
        }

        return $targets;
    }

    /**
     * @param  array<int, array{DimensionValue, string}>  $targets
     * @return array<string, string>
     */
    private function ratios(array $targets): array
    {
        return array_combine(array_map(fn (array $target): string => $target[0]->code, $targets), array_column($targets, 1));
    }

    /**
     * @param  list<array{DimensionValue, string}>  $targets
     */
    private function storeTargets(Allocation $allocation, array $targets): void
    {
        foreach ($targets as [$value, $ratio]) {
            AllocationTarget::query()->create(['allocation_id' => $allocation->id, 'value_id' => $value->id, 'ratio' => $ratio]);
        }
    }

    /**
     * What waits is not in the ledger, so it would be moved a second time.
     */
    private function assertNothingWaits(Allocation $allocation): void
    {
        $waiting = JournalEntry::query()
            ->where('entity_id', $this->entity->id)
            ->where('source_type', $allocation->getMorphClass())
            ->where('source_id', (string) $allocation->id)
            ->where('status', '!=', EntryStatus::Posted)
            ->first();

        if ($waiting !== null) {
            throw new InvalidAllocation("An entry of the allocation [{$allocation->name}] is still waiting. Post or delete it first.", ['name' => $allocation->name, 'entry' => $waiting->id]);
        }
    }

    private function assertOwn(Allocation $allocation): void
    {
        if ($allocation->entity_id !== $this->entity->id) {
            throw new EntityMismatch("The allocation does not belong to entity [{$this->entity->code}].", ['entity' => $this->entity->code, 'allocation' => $allocation->id]);
        }
    }
}
