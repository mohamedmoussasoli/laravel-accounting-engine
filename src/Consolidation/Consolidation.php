<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Consolidation;

use Brick\Math\BigDecimal;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Consolidation\Models\GroupMember;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\RateFinder;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidConsolidation;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDate;
use MohamedMoussaSoli\Accounting\Finance\Percent;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\ChartOfAccounts;

/**
 * Adds the books of several companies up as if they were one. Nothing is posted
 * anywhere: the statements are worked out from the books each time.
 */
final readonly class Consolidation
{
    public function __construct(
        private Entity $parent,
        private ChartOfAccounts $accounts,
        private AccountRoles $roles,
        private RateFinder $rates,
        private FeatureManager $features,
        private AuditLog $audit,
    ) {}

    /**
     * Adds a company, or corrects what is known about it. What it owned at the
     * end of the day it was acquired is what the group paid for; what it earns
     * after that day is profit of the group. Its share does not change over time.
     *
     * @param  Money|null  $cost  what the group paid, as it is on the investments_in_subsidiaries role of the parent
     * @param  string  $percent  the share of the group, also when it owns it through another member
     * @param  array<array-key, string>  $accounts  codes of the parent's accounts, by the company's own codes, where they differ
     */
    public function include(Entity|string $company, DateTimeInterface|string $acquiredOn, ?Money $cost = null, string $percent = '100', array $accounts = []): GroupMember
    {
        $cost ??= Money::zero($this->parent->baseCurrency());
        $entity = $this->entity($company);

        if (! Percent::isBetween($percent, 0, 100, orLowest: false)) {
            throw $this->refused($entity, 'the share of the group must be above 0 and at most 100 percent');
        }

        if (! $cost->currency->is($this->parent->baseCurrency()) || $cost->isNegative()) {
            throw $this->refused($entity, "its cost must be in {$this->parent->base_currency} and not negative");
        }

        return $this->save($entity, [
            'percent' => (string) BigDecimal::of($percent)->strippedOfTrailingZeros(),
            'acquired_on' => LedgerDate::parse($acquiredOn),
            'cost' => $cost->minor,
            'accounts' => $accounts,
        ]);
    }

    /**
     * Adds books that only hold what the group takes out by hand, such as the
     * profit in goods that one company still has from another. They are the
     * books of an entity like any other, with the currency of the parent.
     *
     * @param  array<array-key, string>  $accounts  see include()
     */
    public function eliminateWith(Entity|string $books, array $accounts = []): GroupMember
    {
        $entity = $this->entity($books);

        if (! $entity->baseCurrency()->is($this->parent->baseCurrency())) {
            throw $this->refused($entity, "books with eliminations must be in {$this->parent->base_currency}");
        }

        return $this->save($entity, ['percent' => '100', 'acquired_on' => null, 'cost' => 0, 'accounts' => $accounts]);
    }

    public function remove(Entity|string $company): void
    {
        $entity = $this->entity($company);

        DB::transaction(function () use ($entity): void {
            $member = $this->query()->where('entity_id', $entity->id)->first() ?? throw $this->refused($entity, 'it is not part of the group');
            $member->delete();
            $this->audit->record($this->parent->id, 'group.member_removed', $member, ['entity' => $entity->code]);
        });
    }

    /**
     * @return Collection<int, GroupMember>
     */
    public function members(): Collection
    {
        return $this->query()->with('entity')->orderBy('id')->get();
    }

    /**
     * The statements of the group, in the parent's base currency and chart.
     */
    public function report(DateTimeInterface|string $from, DateTimeInterface|string $to): ConsolidatedReport
    {
        $this->features->ensure('consolidation');
        $from = LedgerDate::parse($from);
        $to = LedgerDate::parse($to);

        if ($from->isAfter($to)) {
            throw new InvalidDate('A report cannot start after it ends.', ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')]);
        }

        return DB::transaction(function () use ($from, $to): ConsolidatedReport {
            $translator = new Translator($this->parent, $this->accounts, $this->roles, $this->rates, $from, $to);
            $parts = [$translator->own($this->parent, [])];

            foreach ($this->members() as $member) {
                if ($member->acquired_on === null) {
                    $parts[] = $translator->own($member->entity, $member->accounts);
                } elseif (! $member->acquired_on->isAfter($to)) {
                    $parts[] = $translator->subsidiary($member, $member->acquired_on);
                }
            }

            return (new GroupStatements($this->parent, $this->accounts, $this->roles, $from, $to))->of($parts);
        });
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function save(Entity $entity, array $details): GroupMember
    {
        $this->features->ensure('consolidation');

        if ($entity->id === $this->parent->id) {
            throw $this->refused($entity, 'it is the parent');
        }

        return DB::transaction(function () use ($entity, $details): GroupMember {
            $member = GroupMember::query()->updateOrCreate(['parent_id' => $this->parent->id, 'entity_id' => $entity->id], $details);

            $this->audit->record($this->parent->id, 'group.member_set', $member, [
                'entity' => $entity->code,
                'percent' => $member->percent,
                'acquired_on' => $member->acquired_on?->format('Y-m-d'),
                'cost' => $member->cost,
                'accounts' => $member->accounts,
            ]);

            return $member;
        });
    }

    /**
     * @return Builder<GroupMember>
     */
    private function query(): Builder
    {
        return GroupMember::query()->where('parent_id', $this->parent->id);
    }

    private function entity(Entity|string $entity): Entity
    {
        return $entity instanceof Entity ? $entity : Entity::query()->where('code', $entity)->first()
            ?? throw new InvalidConsolidation("There is no entity [{$entity}].", ['entity' => $entity]);
    }

    private function refused(Entity $entity, string $why): InvalidConsolidation
    {
        return new InvalidConsolidation("Entity [{$entity->code}] cannot be in the group of [{$this->parent->code}]: {$why}.", ['entity' => $entity->code, 'parent' => $this->parent->code]);
    }
}
