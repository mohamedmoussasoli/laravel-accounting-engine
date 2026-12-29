<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Balances;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Models\Dimension;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Ledger\Models\LineDimension;

/**
 * What went through some accounts between two days, in the base currency, as
 * debits less credits. Closing a year is no activity, so it is left out.
 */
final readonly class Activity
{
    public function __construct(private Entity $entity) {}

    /**
     * @param  list<int>  $accountIds
     * @return array<int, Money> by account id
     */
    public function byAccount(CarbonImmutable $from, CarbonImmutable $to, array $accountIds): array
    {
        return $this->net($this->lines($from, $to, $accountIds));
    }

    /**
     * Only what was posted to the dimension.
     *
     * @param  list<int>  $accountIds
     * @return array<int, array<int, Money>> by account id, then dimension value id
     */
    public function byValue(CarbonImmutable $from, CarbonImmutable $to, array $accountIds, Dimension $dimension): array
    {
        $rows = $this->shares($from, $to, $accountIds)->where('dimension_id', $dimension->id)->groupBy('account_id', 'value_id')->addSelect('account_id', 'value_id')->get();
        $activity = [];

        foreach ($rows as $row) {
            $activity[(int) $row->account_id][(int) $row->value_id] = $this->money($row->net);
        }

        return $activity;
    }

    /**
     * @param  list<int>  $accountIds
     * @param  list<int>|null  $valueIds  only what was posted to these dimension values
     * @return array<string, Money> by day, as Y-m-d
     */
    public function byDay(CarbonImmutable $from, CarbonImmutable $to, array $accountIds, ?array $valueIds = null): array
    {
        $query = $valueIds === null
            ? $this->lines($from, $to, $accountIds)->selectRaw('SUM(base_debit) - SUM(base_credit) as net')
            : $this->shares($from, $to, $accountIds)->whereIn('value_id', $valueIds);
        $entries = (new JournalEntry)->getTable();

        $rows = $query->join("{$entries} as entry", 'entry.id', '=', (new JournalLine)->getTable().'.entry_id')->groupBy('entry_date')->addSelect('entry_date')->get();

        return $rows->mapWithKeys(fn (object $row): array => [substr((string) $row->entry_date, 0, 10) => $this->money($row->net)])->all();
    }

    /**
     * @param  list<int>  $accountIds
     * @return array<string, array<int, Money>> by day, as Y-m-d, then account id
     */
    public function byDayAndAccount(CarbonImmutable $from, CarbonImmutable $to, array $accountIds): array
    {
        $entries = (new JournalEntry)->getTable();
        $rows = $this->lines($from, $to, $accountIds)
            ->join("{$entries} as entry", 'entry.id', '=', (new JournalLine)->getTable().'.entry_id')
            ->groupBy('entry_date', 'account_id')
            ->select('entry_date', 'account_id')
            ->selectRaw('SUM(base_debit) - SUM(base_credit) as net')
            ->orderBy('entry_date')
            ->get();
        $activity = [];

        foreach ($rows as $row) {
            $activity[substr((string) $row->entry_date, 0, 10)][(int) $row->account_id] = $this->money($row->net);
        }

        return $activity;
    }

    /**
     * Only what revaluing foreign money did, and its reversal on the next day.
     *
     * @param  list<int>  $accountIds
     * @return array<int, Money> by account id
     */
    public function ofRevaluation(CarbonImmutable $from, CarbonImmutable $to, array $accountIds): array
    {
        $revaluations = JournalEntry::query()->where('entity_id', $this->entity->id)->where('type', EntryType::Revaluation)->select('id');
        $entries = $this->entries($from, $to)->where(fn (Builder $query) => $query->where('type', EntryType::Revaluation)->orWhereIn('reversal_of_id', $revaluations));

        return $this->net($this->lines($from, $to, $accountIds)->whereIn('entry_id', $entries->select('id')));
    }

    /**
     * Only what entries posted that also moved one of the other accounts.
     *
     * @param  list<int>  $accountIds
     * @param  list<int>  $others
     * @return array<int, Money> by account id
     */
    public function togetherWith(CarbonImmutable $from, CarbonImmutable $to, array $accountIds, array $others): array
    {
        return $this->net($this->lines($from, $to, $accountIds)->whereIn('entry_id', $this->lines($from, $to, $others)->select('entry_id')));
    }

    /**
     * Everything that was posted by entries that moved one of the accounts.
     *
     * @param  list<int>  $accountIds
     * @return list<EntryActivity>
     */
    public function ofEntries(CarbonImmutable $from, CarbonImmutable $to, array $accountIds): array
    {
        $rows = JournalLine::query()->toBase()
            ->whereIn('entry_id', $this->lines($from, $to, $accountIds)->select('entry_id'))
            ->groupBy('entry_id', 'account_id', 'currency')
            ->select('entry_id', 'account_id', 'currency')
            ->selectRaw('SUM(base_debit) - SUM(base_credit) as net, SUM(debit) + SUM(credit) as moved')
            ->get();

        return array_values($rows->map(fn (object $row): EntryActivity => new EntryActivity(
            (int) $row->entry_id,
            (int) $row->account_id,
            $row->currency,
            $this->money($row->net),
            (int) $row->moved === 0,
        ))->all());
    }

    /**
     * @return array<int, Money> by account id
     */
    private function net(QueryBuilder $lines): array
    {
        $rows = $lines->groupBy('account_id')->select('account_id')->selectRaw('SUM(base_debit) - SUM(base_credit) as net')->get();

        return $rows->mapWithKeys(fn (object $row): array => [(int) $row->account_id => $this->money($row->net)])->all();
    }

    /**
     * @param  list<int>  $accountIds
     */
    private function lines(CarbonImmutable $from, CarbonImmutable $to, array $accountIds): QueryBuilder
    {
        return JournalLine::query()->toBase()->whereIn('entry_id', $this->entries($from, $to)->select('id'))->whereIn('account_id', $accountIds);
    }

    /**
     * Every share of a value is on the side of its line.
     *
     * @param  list<int>  $accountIds
     */
    private function shares(CarbonImmutable $from, CarbonImmutable $to, array $accountIds): QueryBuilder
    {
        $lines = (new JournalLine)->getTable();

        return LineDimension::query()->toBase()
            ->join($lines, "{$lines}.id", '=', 'line_id')
            ->whereIn("{$lines}.entry_id", $this->entries($from, $to)->select('id'))
            ->whereIn('account_id', $accountIds)
            ->selectRaw('SUM(CASE WHEN credit > 0 OR base_credit > 0 THEN -base_amount ELSE base_amount END) as net');
    }

    /**
     * @return Builder<JournalEntry>
     */
    private function entries(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        $closings = JournalEntry::query()->where('entity_id', $this->entity->id)->where('type', EntryType::Closing)->select('id');

        return JournalEntry::query()
            ->posted()
            ->where('entity_id', $this->entity->id)
            ->where('type', '!=', EntryType::Closing)
            ->where(fn (Builder $query) => $query->whereNull('reversal_of_id')->orWhereNotIn('reversal_of_id', $closings))
            ->whereBetween('entry_date', [$from->format('Y-m-d'), $to->format('Y-m-d')]);
    }

    private function money(int|string $net): Money
    {
        return Money::ofMinor($net, $this->entity->baseCurrency());
    }
}
