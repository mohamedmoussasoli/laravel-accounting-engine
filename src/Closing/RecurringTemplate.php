<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Closing\Models\RecurringEntry;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Exceptions\AccountNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidRecurringEntry;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\ChartOfAccounts;
use MohamedMoussaSoli\Accounting\Ledger\Dimensions;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Journals;
use MohamedMoussaSoli\Accounting\Ledger\Ledger;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Posting\EntryRequest;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;
use MohamedMoussaSoli\Accounting\Ledger\Posting\LineInput;
use MohamedMoussaSoli\Accounting\Subledger\Party;

/**
 * Keeps an entry as data, and makes it again for another day.
 */
final readonly class RecurringTemplate
{
    public function __construct(
        private Ledger $ledger,
        private ChartOfAccounts $accounts,
        private AccountRoles $roles,
        private Journals $journals,
        private Dimensions $dimensions,
        private FeatureManager $features,
    ) {}

    /**
     * Finds now what would otherwise only fail on the first day.
     *
     * @return array<string, mixed>
     */
    public function store(EntryRequest $request): array
    {
        $this->assertRepeatable($request);

        return [
            'journal' => $this->journals->get($request->journal)->code,
            'memo' => $request->memo,
            'rate_type' => $request->rateType,
            'allow_control_accounts' => $request->allowControlAccounts,
            'lines' => array_map(fn (LineInput $line): array => $this->line($line, $request->date), $request->lines),
        ];
    }

    public function entry(RecurringEntry $recurring, CarbonImmutable $day): JournalBuilder
    {
        $entry = (new JournalBuilder($this->ledger, $recurring->journal))
            ->on($day)
            ->memo($recurring->memo ?? $recurring->name)
            ->source($recurring)
            ->idempotencyKey("recurring:{$recurring->id}:{$day->format('Y-m-d')}");

        if ($recurring->rate_type !== null) {
            $entry->rateType($recurring->rate_type);
        }

        if ($recurring->allow_control_accounts) {
            $entry->allowControlAccounts();
        }

        foreach ($recurring->lines as $line) {
            $add = Side::from($line['side']) === Side::Debit ? $entry->debit(...) : $entry->credit(...);

            $add(
                $line['role'] ?? $this->account((int) $line['account_id'], $recurring),
                Money::of($line['amount'], $line['currency']),
                party: $line['party'] === null ? null : (new Party(...$line['party']))->reference(),
                description: $line['description'],
                dimensions: $line['dimensions'],
                dueOn: $line['due_days'] === null ? null : $day->addDays($line['due_days']),
                reference: $line['reference'],
                context: $line['context'],
            );
        }

        return $entry;
    }

    /**
     * Rates change from one day to the next, so only an entry that balances in
     * every currency by itself will always balance.
     */
    private function assertRepeatable(EntryRequest $request): void
    {
        /** @var array<string, Money> $sums */
        $sums = [];

        foreach ($request->lines as $line) {
            $code = $line->money->currency->code;
            $sums[$code] = ($sums[$code] ?? Money::zero($code))->plus($line->side === Side::Debit ? $line->money : $line->money->negated());
        }

        $fixed = array_filter($request->lines, fn (LineInput $line): bool => $line->rate !== null || $line->base !== null);
        $empty = array_filter($request->lines, fn (LineInput $line): bool => ! $line->money->isPositive());

        $problem = match (true) {
            count($request->lines) < 2 => 'it needs at least two lines',
            $request->type !== EntryType::Standard || $request->balanceWith !== null => 'opening balances are entered once',
            $request->source !== null || $request->idempotencyKey !== null => 'every day gets a source and a key of its own',
            $request->adjusting || $request->allowSoftClosed => 'it only posts to open, ordinary periods',
            $fixed !== [] => 'leave out rates and base amounts, every day has its own rate',
            $empty !== [] => 'every amount must be above zero',
            array_filter($sums, fn (Money $sum): bool => ! $sum->isZero()) !== [] => 'it must balance in every currency',
            default => null,
        };

        if ($problem !== null) {
            throw new InvalidRecurringEntry("The entry cannot come back: {$problem}.");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function line(LineInput $line, CarbonImmutable $date): array
    {
        $account = is_string($line->account) ? $this->roles->resolve($line->account, $line->context) : $this->accounts->resolve($line->account);

        if ($account->is_group) {
            throw new InvalidRecurringEntry("The entry cannot come back: [{$account->code}] is a group account.", ['account' => $account->code]);
        }

        if ($line->party !== null && $line->party->getKey() === null) {
            throw new InvalidRecurringEntry('The entry cannot come back: save its party first.');
        }

        if ($line->dimensions !== []) {
            $this->features->ensure('dimensions');
            $this->dimensions->split($line->dimensions, $line->money, $line->money);
        }

        return [
            'side' => $line->side->value,
            'role' => is_string($line->account) ? $line->account : null,
            'account_id' => is_string($line->account) ? null : $account->id,
            'amount' => $line->money->amount(),
            'currency' => $line->money->currency->code,
            'party' => $line->party === null ? null : [$line->party->getMorphClass(), (string) $line->party->getKey()],
            'description' => $line->description,
            'dimensions' => $line->dimensions,
            'due_days' => $line->dueOn === null ? null : (int) $date->diffInDays($line->dueOn),
            'reference' => $line->reference,
            'context' => $line->context,
        ];
    }

    private function account(int $id, RecurringEntry $recurring): Account
    {
        return Account::query()->find($id) ?? throw new AccountNotFound(
            "An account of the recurring entry [{$recurring->name}] no longer exists. Change the entry.",
            ['recurring_entry' => $recurring->id, 'account' => $id],
        );
    }
}
