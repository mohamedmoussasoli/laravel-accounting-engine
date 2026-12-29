<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Loans;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Closing\ScheduledFailure;
use MohamedMoussaSoli\Accounting\Closing\ScheduledRun;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\AccountingException;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidLoan;
use MohamedMoussaSoli\Accounting\Finance\BaseRates;
use MohamedMoussaSoli\Accounting\Finance\Models\Loan;
use MohamedMoussaSoli\Accounting\Finance\Models\LoanInstallment;
use MohamedMoussaSoli\Accounting\Finance\Models\LoanMovement;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\Numbering;
use MohamedMoussaSoli\Accounting\Finance\Once;
use MohamedMoussaSoli\Accounting\Finance\PaymentDeduction;
use MohamedMoussaSoli\Accounting\Finance\Treasury\MoneyAccounts;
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
 * Money that is borrowed or lent, and paid back in installments.
 *
 * Everything that happens to a loan comes in order, and only the last thing
 * that happened can be taken back. A foreign loan keeps the value it came in
 * with, so what the rate did since then is a gain or a loss when it is paid.
 */
final readonly class Loans
{
    public function __construct(
        private Entity $entity,
        private Ledger $ledger,
        private ChartOfAccounts $accounts,
        private AccountRoles $roles,
        private Dimensions $dimensions,
        private MoneyAccounts $moneyAccounts,
        private Periods $periods,
        private BaseRates $rates,
        private Numbering $numbers,
        private Once $once,
        private Sequences $sequences,
        private FeatureManager $features,
        private AuditLog $audit,
    ) {}

    /**
     * @param  string  $name  its own within the entity
     */
    public function borrow(string $name, Money $amount, LoanTerms $terms): LoanBuilder
    {
        return new LoanBuilder($this, LoanKind::Borrowed, $name, $amount, $terms);
    }

    /**
     * @param  string  $name  its own within the entity
     */
    public function lend(string $name, Money $amount, LoanTerms $terms): LoanBuilder
    {
        return new LoanBuilder($this, LoanKind::Lent, $name, $amount, $terms);
    }

    public function open(LoanRequest $request): Loan
    {
        try {
            return $this->once->run(LoanMovement::class, $request->operation->idempotencyKey, $request->fingerprint(), fn (): LoanMovement => $this->write($request))
                ->loan()->firstOrFail();
        } catch (UniqueConstraintViolationException) {
            throw new InvalidLoan("There already is a loan [{$request->name}].", ['name' => $request->name]);
        }
    }

    /**
     * Money that is paid back. For a loan you gave, that is money you get.
     */
    public function pay(Loan $loan): LoanPaymentBuilder
    {
        return new LoanPaymentBuilder($this, $loan);
    }

    public function post(LoanPaymentRequest $request): LoanMovement
    {
        return $this->once->run(LoanMovement::class, $request->operation->idempotencyKey, $request->fingerprint(), fn (): LoanMovement => $this->writePayment($request));
    }

    /**
     * Another plan for what is left, for example because the interest of the
     * bank changed. Interest up to that day is still due, with the first
     * installment.
     */
    public function reschedule(Loan $loan, LoanTerms $terms, DateTimeInterface|string $on): Loan
    {
        $this->features->ensure('loans');
        $date = LedgerDate::parse($on);

        return DB::transaction(function () use ($loan, $terms, $date): Loan {
            $loan = $this->current($loan);
            $this->assertInOrder($loan, $date);
            $state = $this->stateOf($loan);

            if (! $state->principal->isPositive()) {
                throw $this->refused($loan, 'its principal is paid back already');
            }

            $movement = $this->record($loan, LoanMovementKind::Rescheduling, $date, null, ['former_terms' => $this->termsOf($loan)]);
            $this->plan($loan, $terms, $terms->plan($state->principal, $date), $state->interestBefore($date), $movement);
            $this->audit->record($this->entity->id, 'loan.rescheduled', $loan, ['number' => $loan->number]);

            return $loan;
        });
    }

    /**
     * Posts the interest of every month that has ended and was not paid yet. A
     * loan that fails waits for the next run and does not hold up the others.
     *
     * @param  DateTimeInterface|string|null  $until  the last day to post, or null for today
     */
    public function accrue(DateTimeInterface|string|null $until = null): ScheduledRun
    {
        $this->features->ensure('loans');
        $until = $until === null ? LedgerDate::today() : LedgerDate::parse($until);
        [$entries, $failures] = [[], []];

        foreach ($this->query()->unsettled()->lazyById(100) as $loan) {
            $due = $this->nextInterest($loan, $until);

            while ($due !== null) {
                try {
                    [$entry, $due] = DB::transaction(function () use ($loan, $until): array {
                        $loan = $this->current($loan);
                        $due = $this->nextInterest($loan, $until);

                        return $due === null ? [null, null] : [$this->postInterest($loan, ...$due), $this->nextInterest($loan, $until)];
                    });
                } catch (AccountingException $exception) {
                    $failures[] = new ScheduledFailure($loan, $due[0], $exception);

                    break;
                }

                if ($entry !== null) {
                    $entries[] = $entry;
                }
            }
        }

        return new ScheduledRun($entries, $failures);
    }

    /**
     * Takes back the last thing that happened to a loan. Do it again for the
     * one before.
     *
     * @param  DateTimeInterface|string|null  $on  the day itself when null, or the first open one after it
     */
    public function undo(Loan $loan, DateTimeInterface|string|null $on = null): Loan
    {
        return DB::transaction(function () use ($loan, $on): Loan {
            $loan = $this->current($loan, settled: true);
            $last = $loan->movements()->whereNull('undone_on')->reorder('number', 'desc')->with('entry')->first();

            if ($last === null) {
                throw $this->refused($loan, 'nothing is left to take back');
            }

            $date = $on === null ? $this->periods->openDay($last->happened_on) : LedgerDate::parse($on);

            if ($date->isBefore($last->happened_on)) {
                throw $this->refused($loan, "it only happened on {$last->happened_on->format('Y-m-d')}");
            }

            $last->update(['undone_on' => $date]);

            if ($last->entry !== null) {
                $this->ledger->reverse($last->entry, $date, "{$loan->name}, taken back");
            }

            LoanInstallment::query()->where('loan_id', $loan->id)->where('planned_by', $last->number)->delete();
            LoanInstallment::query()->where('loan_id', $loan->id)->where('replaced_by', $last->number)->update(['replaced_by' => null]);

            $loan->update(($last->former_terms ?? []) + [
                'settled_on' => $last->kind === LoanMovementKind::Opening ? $date : null,
                'movement_count' => $loan->movement_count + 1,
            ]);
            $this->audit->record($this->entity->id, 'loan.undone', $loan, ['number' => $loan->number, 'kind' => $last->kind->value, 'on' => $last->happened_on->format('Y-m-d')]);

            return $loan;
        });
    }

    /**
     * What it still owes, and when.
     */
    public function state(Loan $loan): LoanState
    {
        $this->assertOwn($loan);

        return $this->stateOf($loan);
    }

    /**
     * Every loan that is not paid back yet.
     *
     * @param  DateTimeInterface|string|null  $on  what is overdue on this day, and what is due in the year after it, or null for today
     */
    public function report(DateTimeInterface|string|null $on = null): LoanReport
    {
        $on = $on === null ? LedgerDate::today() : LedgerDate::parse($on);
        $rows = [];

        foreach ($this->query()->unsettled()->lazyById(100) as $loan) {
            $rows[] = new LoanReportRow($loan, $this->stateOf($loan), $on);
        }

        return new LoanReport($on, $rows);
    }

    /**
     * @return Builder<Loan>
     */
    public function query(): Builder
    {
        return Loan::query()->where('entity_id', $this->entity->id);
    }

    private function write(LoanRequest $request): LoanMovement
    {
        $this->features->ensure('loans');
        [$operation, $amount] = [$request->operation, $request->amount];

        $problem = match (true) {
            trim($request->name) === '' || mb_strlen($request->name) > 191 => 'its name must have 1 to 191 characters',
            ! $amount->isPositive() => 'its amount must be above zero',
            $request->through === null && $request->fee !== null => 'a fee needs an account that pays it',
            default => null,
        };

        if ($problem !== null) {
            throw new InvalidLoan("The loan [{$request->name}] cannot be opened: {$problem}.", ['name' => $request->name]);
        }

        $plan = $request->terms->plan($amount, $operation->date);

        $loan = Loan::query()->create([
            'entity_id' => $this->entity->id,
            'number' => $this->numbers->next('loan', $operation->date),
            'name' => $request->name,
            'kind' => $request->kind,
            'account_id' => $this->postable($request->account)->id,
            'accrued_account_id' => $this->postable($request->accruedAccount)->id,
            'interest_account_id' => $this->postable($request->interestAccount)->id,
            'currency' => $amount->currency->code,
            'amount' => $amount->minor,
            'method' => $request->terms->method,
            'percent' => $request->terms->percent,
            'every' => $request->terms->every,
            'dimensions' => $this->sound($request->dimensions),
            'movement_count' => 0,
        ]);

        $rate = $this->rates->of($amount->currency, $request->rate, $operation->date);
        $base = $rate->convert($amount);
        $entry = null;

        if ($request->through !== null) {
            $entry = $this->entry($loan, $operation->date, $operation->memoFor("{$loan->number} {$loan->name}"));
            $this->moveMoney($entry, $loan, $request->through, $amount, $rate, $loan->kind->side()->opposite(), $operation->reference);
            $this->line($entry, $loan->kind->side(), $loan->account, $amount, $base);
            $this->charge($entry, $loan, $request->through, $request->fee, $rate, $operation->reference);
            $entry = $entry->post();
        }

        $movement = $this->record($loan, LoanMovementKind::Opening, $operation->date, $entry, [
            'principal' => $amount->minor,
            'base_principal' => $base->minor,
        ] + $operation->columns($request->fingerprint()));

        $this->plan($loan, $request->terms, $plan, Money::zero($amount->currency), $movement);
        $this->audit->record($this->entity->id, 'loan.opened', $loan, ['number' => $loan->number, 'amount' => (string) $amount]);

        return $movement;
    }

    private function writePayment(LoanPaymentRequest $request): LoanMovement
    {
        $loan = $this->current($request->loan);
        $operation = $request->operation;
        $this->assertInOrder($loan, $operation->date);
        $state = $this->stateOf($loan);
        [$principal, $planned, $interest] = $this->parts($request, $loan, $state);
        $total = $principal->plus($interest);

        if (! $total->isPositive()) {
            throw $this->refused($loan, 'nothing would be paid');
        }

        $isAll = $request->mode === LoanPaymentMode::All;
        $accrued = $isAll || $planned->compareTo($state->accrued) > 0 ? $state->accrued : $planned;
        $rate = $this->rates->of($total->currency, $request->rate, $operation->date);
        [$basePrincipal, $baseAccrued] = [$this->share($state->principal, $state->basePrincipal, $principal), $this->share($state->accrued, $state->baseAccrued, $accrued)];

        // Interest that is not in the books yet, or a little that was too much.
        $new = $interest->minus($accrued);
        $baseNew = $rate->convert($new);

        $entry = $this->entry($loan, $operation->date, $operation->memoFor("{$loan->number} {$loan->name}"));
        $back = $loan->kind->side()->opposite();
        $this->line($entry, $back, $loan->account, $principal, $basePrincipal);
        $this->line($entry, $back, $loan->accruedAccount, $accrued, $baseAccrued);
        $this->line($entry, $back, $loan->interestAccount, $new, $baseNew, $loan->dimensions);
        $this->moveMoney($entry, $loan, $request->through, $total, $rate, $loan->kind->side(), $operation->reference);

        $difference = $basePrincipal->plus($baseAccrued)->plus($baseNew)->minus($rate->convert($total));
        $isGain = $difference->isPositive() === ($loan->kind === LoanKind::Borrowed);
        $this->line($entry, $loan->kind->side(), $isGain ? AccountRoles::EXCHANGE_GAIN : AccountRoles::EXCHANGE_LOSS, $difference, $difference);
        $this->charge($entry, $loan, $request->through, $request->fee, $rate, $operation->reference);

        $movement = $this->record($loan, LoanMovementKind::Payment, $operation->date, $entry->post(), [
            'principal' => -$principal->minor,
            'base_principal' => -$basePrincipal->minor,
            'accrued' => -$accrued->minor,
            'base_accrued' => -$baseAccrued->minor,
            'interest' => $planned->minor,
            'former_terms' => $request->then === null ? null : $this->termsOf($loan),
        ] + $operation->columns($request->fingerprint()));

        if ($request->mode === LoanPaymentMode::Early) {
            $left = $state->principal->minus($principal);
            $terms = $request->then ?? LoanTerms::again($loan->method, $loan->percent, $loan->every);
            /** @var non-empty-list<CarbonImmutable> $days */
            $days = array_map(fn (LoanDue $due): CarbonImmutable => $due->dueOn, $state->dues);

            $this->plan($loan, $terms, $request->then === null ? $terms->spread($left, $operation->date, $days) : $terms->plan($left, $operation->date), $state->interestBefore($operation->date), $movement);
        } elseif ($isAll) {
            $this->endPlan($loan, $movement);
        }

        if ($this->stateOf($loan)->dues === []) {
            $loan->update(['settled_on' => $operation->date]);
        }

        $this->audit->record($this->entity->id, 'loan.paid', $loan, ['number' => $loan->number, 'principal' => (string) $principal, 'interest' => (string) $interest]);

        return $movement;
    }

    /**
     * @return array{Money, Money, Money} principal, what it pays of the interest in the plan, and the interest that is really paid
     */
    private function parts(LoanPaymentRequest $request, Loan $loan, LoanState $state): array
    {
        [$date, $amount, $zero] = [$request->operation->date, $request->amount, Money::zero($loan->currency)];

        foreach ([$amount, $request->interest] as $money) {
            if ($money !== null && (! $money->currency->is($zero->currency) || $money->isNegative())) {
                throw $this->refused($loan, "what is paid must be in {$loan->currency} and not negative, [{$money}] given");
            }
        }

        if ($request->mode === LoanPaymentMode::All) {
            return $amount !== null
                ? throw $this->refused($loan, 'everything has no other amount')
                : [$state->principal, $zero, $request->interest ?? $state->interestBefore($date)];
        }

        if ($request->mode === LoanPaymentMode::Early) {
            /** @var Money $amount */
            $problem = match (true) {
                $request->interest !== null => 'its interest is paid with the next installment',
                ! $state->dues[0]->dueOn->isAfter($date) => 'an installment is due. Pay that first',
                $amount->compareTo($state->principal) >= 0 => "that is all of the {$state->principal} that is left. Pay everything instead",
                $request->then === null && $loan->method === LoanMethod::Custom => 'its plan was given. Say what comes then',
                default => null,
            };

            return $problem === null ? [$amount, $zero, $zero] : throw $this->refused($loan, $problem);
        }

        if ($amount === null) {
            return [$state->dues[0]->principal, $state->dues[0]->interest, $request->interest ?? $state->dues[0]->interest];
        }

        if ($request->interest !== null) {
            throw $this->refused($loan, 'the interest of the bank goes with a whole installment');
        }

        return $this->fill($loan, $state, $amount, $date);
    }

    /**
     * @return array{Money, Money, Money}
     */
    private function fill(Loan $loan, LoanState $state, Money $amount, CarbonImmutable $date): array
    {
        $principal = $interest = Money::zero($amount->currency);
        $left = $amount;

        foreach ($state->dues as $due) {
            $part = $left->compareTo($due->interest) > 0 ? $due->interest : $left;
            [$interest, $left] = [$interest->plus($part), $left->minus($part)];
            $part = $left->compareTo($due->principal) > 0 ? $due->principal : $left;
            [$principal, $left] = [$principal->plus($part), $left->minus($part)];

            if (! $due->dueOn->isBefore($date)) {
                break;
            }
        }

        return $left->isZero() ? [$principal, $interest, $interest] : throw $this->refused(
            $loan,
            "only {$amount->minus($left)} is due with the next installment. Pay the rest of the principal early",
        );
    }

    /**
     * The next month end on which interest has to be posted.
     *
     * @return array{CarbonImmutable, Money}|null
     */
    private function nextInterest(Loan $loan, CarbonImmutable $until): ?array
    {
        $state = $this->stateOf($loan);
        $last = $state->dues[count($state->dues) - 1] ?? null;
        $day = $this->last($loan)->happened_on->endOfMonth()->startOfDay();

        while ($last !== null && ! $day->isAfter($until)) {
            $amount = $state->interestBefore($day->addDay())->minus($state->accrued);

            if ($amount->isPositive()) {
                return [$day, $amount];
            }

            if ($day->isAfter($last->dueOn)) {
                return null;
            }

            $day = $day->addDay()->endOfMonth()->startOfDay();
        }

        return null;
    }

    private function postInterest(Loan $loan, CarbonImmutable $day, Money $amount): JournalEntry
    {
        $base = $this->rates->of($amount->currency, null, $day)->convert($amount);
        $entry = $this->entry($loan, $day, "{$loan->name}, interest");
        $this->line($entry, $loan->kind->side()->opposite(), $loan->interestAccount, $amount, $base, $loan->dimensions);
        $this->line($entry, $loan->kind->side(), $loan->accruedAccount, $amount, $base);
        $entry = $entry->post();

        $this->record($loan, LoanMovementKind::Interest, $day, $entry, ['accrued' => $amount->minor, 'base_accrued' => $base->minor]);

        return $entry;
    }

    /**
     * What comes into or goes out of the bank account, in the currency that it
     * holds.
     */
    private function moveMoney(JournalBuilder $entry, Loan $loan, MoneyAccount|Account|string $through, Money $amount, ExchangeRate $rate, Side $side, ?string $reference): void
    {
        $account = $this->moneyAccounts->get($through);
        $account->loadMissing('account');
        $base = $rate->convert($amount);

        if (! in_array($account->currency, [$loan->currency, $this->entity->base_currency], true)) {
            throw new CurrencyMismatch(
                "Account [{$account->account->code}] holds {$account->currency}, not {$loan->currency}. Transfer the money first.",
                ['account' => $account->account->code, 'expected' => $loan->currency, 'actual' => $account->currency],
            );
        }

        $this->line($entry, $side, $account->account, $account->currency === $loan->currency ? $amount : $base, $base, reference: $reference);
    }

    private function charge(JournalBuilder $entry, Loan $loan, MoneyAccount|Account|string $through, ?PaymentDeduction $fee, ExchangeRate $rate, ?string $reference): void
    {
        if ($fee === null) {
            return;
        }

        if (! $fee->amount->isPositive() || $fee->amount->currency->code !== $loan->currency) {
            throw $this->refused($loan, "a fee must be above zero and in {$loan->currency}, [{$fee->amount}] given");
        }

        $this->line($entry, Side::Debit, $fee->account, $fee->amount, $rate->convert($fee->amount), $fee->dimensions, $reference);
        $this->moveMoney($entry, $loan, $through, $fee->amount, $rate, Side::Credit, $reference);
    }

    /**
     * Adds a line for a signed amount, and none for zero.
     *
     * @param  array<string, string|array<string, int|string>>  $dimensions
     */
    private function line(JournalBuilder $entry, Side $side, Account|string $account, Money $amount, Money $base, array $dimensions = [], ?string $reference = null): void
    {
        if ($amount->isZero()) {
            return;
        }

        $base = $amount->currency->is($base->currency) ? null : $base->abs();

        ($side === Side::Debit) === $amount->isPositive()
            ? $entry->debit($account, $amount->abs(), base: $base, dimensions: $dimensions, reference: $reference)
            : $entry->credit($account, $amount->abs(), base: $base, dimensions: $dimensions, reference: $reference);
    }

    /**
     * What a part of an amount is worth in the books.
     */
    private function share(Money $whole, Money $base, Money $part): Money
    {
        return $whole->isZero() ? $base : $base->allocate([$part->minor, $whole->minus($part)->minor])[0];
    }

    /**
     * @param  non-empty-list<PlannedInstallment>  $plan
     */
    private function plan(Loan $loan, LoanTerms $terms, array $plan, Money $carried, LoanMovement $movement): void
    {
        $this->endPlan($loan, $movement);
        $loan->update(['method' => $terms->method, 'percent' => $terms->percent, 'every' => $terms->every]);

        $rows = array_map(fn (PlannedInstallment $installment, int $index): array => [
            'loan_id' => $loan->id,
            'starts_on' => $installment->startsOn->format('Y-m-d'),
            'due_on' => $installment->dueOn->format('Y-m-d'),
            'principal' => $installment->principal->minor,
            'interest' => $installment->interest->minor,
            'carried' => $index === 0 ? $carried->minor : 0,
            'planned_by' => $movement->number,
        ], $plan, array_keys($plan));

        foreach (array_chunk($rows, 100) as $chunk) {
            LoanInstallment::query()->insert($chunk);
        }
    }

    private function endPlan(Loan $loan, LoanMovement $movement): void
    {
        $loan->installments()->reorder()->update(['replaced_by' => $movement->number]);
    }

    /**
     * @return array{method: string, percent: string|null, every: int}
     */
    private function termsOf(Loan $loan): array
    {
        return ['method' => $loan->method->value, 'percent' => $loan->percent, 'every' => $loan->every];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function record(Loan $loan, LoanMovementKind $kind, CarbonImmutable $date, ?JournalEntry $entry, array $values): LoanMovement
    {
        $loan->update(['movement_count' => $loan->movement_count + 1]);

        return $loan->movements()->create($values + [
            'entity_id' => $this->entity->id,
            'number' => $loan->movement_count,
            'kind' => $kind,
            'happened_on' => $date,
            'principal' => 0,
            'base_principal' => 0,
            'accrued' => 0,
            'base_accrued' => 0,
            'interest' => 0,
            'entry_id' => $entry?->id,
        ]);
    }

    private function stateOf(Loan $loan): LoanState
    {
        return LoanState::of(
            $loan->movements()->whereNull('undone_on')->get(),
            array_values($loan->installments()->get()->all()),
            $loan->money()->currency,
            $this->entity->baseCurrency(),
        );
    }

    private function last(Loan $loan): LoanMovement
    {
        return $loan->movements()->whereNull('undone_on')->reorder('number', 'desc')->firstOrFail();
    }

    private function assertInOrder(Loan $loan, CarbonImmutable $date): void
    {
        $last = $this->last($loan)->happened_on;

        if ($date->isBefore($last)) {
            throw $this->refused($loan, "something already happened to it on {$last->format('Y-m-d')}. Take that back first");
        }
    }

    /**
     * @param  array<string, string|array<string, int|string>>  $dimensions
     * @return array<string, string|array<string, int|string>>
     */
    private function sound(array $dimensions): array
    {
        if ($dimensions !== []) {
            $this->features->ensure('dimensions');
            $this->dimensions->split($dimensions, Money::zero($this->entity->baseCurrency()), Money::zero($this->entity->baseCurrency()));
        }

        return $dimensions;
    }

    private function postable(Account|string $account): Account
    {
        $account = is_string($account) ? $this->roles->resolve($account) : $this->accounts->resolve($account);

        return $account->is_group || $account->is_control
            ? throw new InvalidLoan("Account [{$account->code}] is a group or a control account, which a loan cannot use.", ['account' => $account->code])
            : $account;
    }

    private function entry(Loan $loan, CarbonImmutable $day, string $memo): JournalBuilder
    {
        $loan->loadMissing(['account', 'accruedAccount', 'interestAccount']);

        return (new JournalBuilder($this->ledger, (string) config('accounting.finance.journals.loans')))->on($day)->memo($memo)->source($loan);
    }

    /**
     * Read again under the ledger lock, and not paid back yet.
     */
    private function current(Loan $loan, bool $settled = false): Loan
    {
        $this->assertOwn($loan);
        $this->sequences->lockLedger($this->entity);
        $loan = $this->sequences->lockRow($loan);

        return $loan->settled_on !== null && ! $settled
            ? throw $this->refused($loan, "nothing is left of it since {$loan->settled_on->format('Y-m-d')}")
            : $loan;
    }

    private function assertOwn(Loan $loan): void
    {
        if ($loan->entity_id !== $this->entity->id) {
            throw new EntityMismatch("The loan does not belong to entity [{$this->entity->code}].", ['entity' => $this->entity->code, 'loan' => $loan->id]);
        }
    }

    private function refused(Loan $loan, string $problem): InvalidLoan
    {
        return new InvalidLoan("Loan [{$loan->number}] cannot be changed: {$problem}.", ['loan' => $loan->id]);
    }
}
