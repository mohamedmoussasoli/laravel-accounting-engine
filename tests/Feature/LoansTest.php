<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Exceptions\AccountInUse;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\DimensionNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureInUse;
use MohamedMoussaSoli\Accounting\Exceptions\IdempotencyConflict;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidLoan;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidReversal;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodClosed;
use MohamedMoussaSoli\Accounting\Finance\Loans\LoanDue;
use MohamedMoussaSoli\Accounting\Finance\Loans\LoanMethod;
use MohamedMoussaSoli\Accounting\Finance\Loans\LoanTerms;
use MohamedMoussaSoli\Accounting\Finance\Models\Loan;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Invoice;

beforeEach(function () {
    $this->books = Books::open();
    $this->books->features()->enable('loans');
    $this->books->moneyAccounts()->openBank('main_bank');
    $this->books->accounts()->create('1111', 'Dollars', AccountType::Asset, parent: '1100', monetary: true);
    $this->books->roles()->assign('dollars', '1111');
    $this->books->moneyAccounts()->openBank('dollars', 'USD');
    $this->loans = $this->books->loans();

    // 12 % a year is 1 % a month.
    $this->borrow = fn (string $amount = '1200', ?LoanTerms $terms = null, string $on = '2027-01-01'): Loan => $this->loans
        ->borrow('Bank loan', egp($amount), $terms ?? LoanTerms::equalPrincipal('12', 12))->on($on)->through('main_bank');
    $this->pay = fn (Loan $loan, string $on) => $this->loans->pay($loan)->on($on);
    $this->baseOf = fn (string ...$codes) => array_map(fn (string $code) => $this->books->balance($code)->base->amount(), $codes);
    // Principal and accrued interest.
    $this->owed = fn (Loan $loan) => [$this->loans->state($loan)->principal->amount(), $this->loans->state($loan)->accrued->amount()];
});

afterEach(function () {
    expect($this->books->verifier()->problems())->toBe([]);

    // Whatever happens, the loans say the same as the books.
    $sums = ['2301' => 0, '2130' => 0, '1240' => 0, '1430' => 0];

    foreach ($this->loans->query()->get() as $loan) {
        $state = $this->loans->state($loan);
        [$account, $accrued] = $loan->kind->value === 'borrowed' ? ['2301', '2130'] : ['1240', '1430'];
        $sums[$account] += $state->basePrincipal->minor;
        $sums[$accrued] += $state->baseAccrued->minor;
    }

    expect($sums)->toBe(array_combine(array_keys($sums), array_map(fn (int|string $code) => $this->books->balance((string) $code)->base->minor, array_keys($sums))));
});

/** @return list<array{string, string, string}> */
function dues(array $dues): array
{
    return array_map(fn (LoanDue $due) => [$due->dueOn->format('Y-m-d'), $due->principal->amount(), $due->interest->amount()], $dues);
}

/** The whole plan, without a loan. */
function planOf(LoanTerms $terms, Money $amount, string $start = '2027-01-01'): array
{
    return array_map(
        fn ($part) => [$part->dueOn->format('Y-m-d'), $part->principal->amount(), $part->interest->amount()],
        $terms->plan($amount, CarbonImmutable::parse($start)),
    );
}

it('plans every kind of loan', function (LoanTerms $terms, array $expected) {
    expect(planOf($terms, egp('300')))->toBe($expected);
})->with([
    // 300 × 0.01 ÷ (1 − 1.01⁻³) = 102.01
    'annuity' => [fn () => LoanTerms::annuity('12', 3), [['2027-02-01', '99.01', '3.00'], ['2027-03-01', '100.00', '2.01'], ['2027-04-01', '100.99', '1.01']]],
    'equal principal' => [fn () => LoanTerms::equalPrincipal('12', 3), [['2027-02-01', '100.00', '3.00'], ['2027-03-01', '100.00', '2.00'], ['2027-04-01', '100.00', '1.00']]],
    'bullet' => [fn () => LoanTerms::bullet('12', 2, every: 3), [['2027-04-01', '0.00', '9.00'], ['2027-07-01', '300.00', '9.00']]],
    'flat' => [fn () => LoanTerms::flat('12', 3), [['2027-02-01', '100.00', '3.00'], ['2027-03-01', '100.00', '3.00'], ['2027-04-01', '100.00', '3.00']]],
    'without interest' => [fn () => LoanTerms::annuity('0', 3), [['2027-02-01', '100.00', '0.00'], ['2027-03-01', '100.00', '0.00'], ['2027-04-01', '100.00', '0.00']]],
    'custom' => [fn () => LoanTerms::custom([['2027-02-15', egp('50'), egp('4')], ['2027-06-01', egp('250'), egp('8')]]), [['2027-02-15', '50.00', '4.00'], ['2027-06-01', '250.00', '8.00']]],
]);

it('counts the days of a period that is not whole months', function () {
    // 14 days of 36.5 % are 1.4 %.
    expect(planOf(LoanTerms::equalPrincipal('36.5', 2, firstDueOn: '2027-01-15'), egp('1000')))->toBe([['2027-01-15', '500.00', '14.00'], ['2027-02-15', '500.00', '15.21']])
        // A first period that costs more than an installment.
        ->and(planOf(LoanTerms::annuity('1000', 2, firstDueOn: '2027-07-20'), egp('1000'))[0][1])->toBe('0.00');
});

it('comes back to the last day after a shorter month', function () {
    $plan = planOf(LoanTerms::equalPrincipal('12', 3, firstDueOn: '2027-02-28'), egp('300'), '2027-01-31');
    expect(array_column($plan, 0))->toBe(['2027-02-28', '2027-03-28', '2027-04-28'])->and(array_column($plan, 2))->toBe(['3.00', '2.00', '1.00']);

    $plan = planOf(LoanTerms::equalPrincipal('12', 3, firstDueOn: '2027-01-31'), egp('300'), '2026-12-31');
    expect(array_column($plan, 0))->toBe(['2027-01-31', '2027-02-28', '2027-03-31'])->and(array_column($plan, 2))->toBe(['3.00', '2.00', '1.00']);
});

it('pays back every piaster, whatever the amount', function () {
    foreach (['0.01', '1', '100', '999.99', '1234567.89'] as $amount) {
        foreach ([LoanTerms::annuity('19.75', 37), LoanTerms::equalPrincipal('7', 11), LoanTerms::bullet('3', 5), LoanTerms::flat('9', 24)] as $terms) {
            $sum = array_reduce($terms->plan(egp($amount), CarbonImmutable::parse('2027-01-31')), fn (Money $sum, $part) => $sum->plus($part->principal), egp('0'));
            expect($sum->equals(egp($amount)))->toBeTrue();
        }
    }
});

it('borrows, adds up the interest and pays an installment', function () {
    $loan = $this->loans->borrow('Bank loan', egp('1200'), LoanTerms::equalPrincipal('12', 12))->on('2027-01-01')->reference('C-9')->fee(egp('10'))->through('main_bank');

    expect($loan->number)->toBe('LN-000001')
        ->and($loan->money()->amount())->toBe('1200.00')
        ->and(($this->baseOf)('1110', '2301', '5301'))->toBe(['1190.00', '1200.00', '10.00'])
        ->and($loan->movements()->first()->entry()->first()->memo)->toBe('LN-000001 Bank loan (C-9)');

    $run = $this->loans->accrue('2027-01-31');
    expect($run->entries)->toHaveCount(1)
        ->and($run->entries[0]->entry_date->format('Y-m-d'))->toBe('2027-01-31')
        ->and($run->entries[0]->memo)->toBe('Bank loan, interest')
        ->and($run->entries[0]->source->is($loan))->toBeTrue()
        ->and(($this->baseOf)('5302', '2130'))->toBe(['12.00', '12.00'])
        ->and($this->loans->accrue('2027-01-31')->entries)->toBe([]);

    $payment = ($this->pay)($loan, '2027-02-01')->reference('D-1')->through('main_bank');
    expect(($this->baseOf)('1110', '2301', '2130', '5302'))->toBe(['1078.00', '1100.00', '0.00', '12.00'])
        ->and($payment->entry()->first()->lines()->count())->toBe(3)
        ->and($payment->reference)->toBe('D-1')
        ->and(dues($this->loans->state($loan)->dues)[0])->toBe(['2027-03-01', '100.00', '11.00']);
});

it('pays interest that was not in the books yet', function () {
    $loan = ($this->borrow)();
    ($this->pay)($loan, '2027-02-01')->through('main_bank');

    expect(($this->baseOf)('5302', '2130'))->toBe(['12.00', '0.00'])->and($this->loans->accrue('2027-02-01')->entries)->toBe([]);
});

it('adds up the days of a month that the interest is about', function () {
    $loan = ($this->borrow)('3100', LoanTerms::bullet('12', 3), '2027-01-15');
    $this->loans->accrue('2027-04-30');

    // 17 of the 31 days in January, and nothing after the last installment.
    $accrued = $loan->movements()->where('kind', 'interest')->pluck('accrued')->all();
    expect($accrued[0])->toBe(1700)->and(array_sum($accrued))->toBe(9300)->and($accrued)->toHaveCount(4)
        ->and($this->loans->accrue('2027-12-31')->entries)->toBe([]);
});

it('pays a loan back to the end', function () {
    $loan = ($this->borrow)('1000', LoanTerms::annuity('18', 6));

    foreach (range(2, 7) as $month) {
        $this->loans->accrue("2027-0{$month}-01");
        ($this->pay)($loan, "2027-0{$month}-01")->through('main_bank');
    }

    expect($loan->refresh()->settled_on->format('Y-m-d'))->toBe('2027-07-01')
        ->and(($this->baseOf)('2301', '2130'))->toBe(['0.00', '0.00'])
        ->and($this->books->balance('5302')->base->equals($this->books->balance('1110')->base->negated()))->toBeTrue()
        ->and($this->loans->report('2027-07-01')->rows)->toBe([])
        ->and(fn () => ($this->pay)($loan, '2027-08-01')->through('main_bank'))->toThrow(InvalidLoan::class, 'nothing is left of it since 2027-07-01');
});

it('pays a part of what is due, the interest first', function () {
    $loan = ($this->borrow)();
    ($this->pay)($loan, '2027-02-01')->amount(egp('5'))->through('main_bank');
    expect(dues($this->loans->state($loan)->dues)[0])->toBe(['2027-02-01', '100.00', '7.00']);

    ($this->pay)($loan, '2027-02-01')->amount(egp('57'))->through('main_bank');
    expect(dues($this->loans->state($loan)->dues)[0])->toBe(['2027-02-01', '50.00', '0.00'])
        ->and(($this->owed)($loan))->toBe(['1150.00', '0.00']);

    // Overdue, and the installment after it.
    ($this->pay)($loan, '2027-03-01')->amount(egp('161'))->through('main_bank');
    expect(dues($this->loans->state($loan)->dues)[0])->toBe(['2027-04-01', '100.00', '10.00'])
        ->and(fn () => ($this->pay)($loan, '2027-03-02')->amount(egp('110.01'))->through('main_bank'))->toThrow(InvalidLoan::class, 'only 110.00 EGP is due with the next installment');
});

it('takes the interest that the bank really wanted', function (string $interest, bool $accrue, string $expense) {
    $loan = ($this->borrow)();

    if ($accrue) {
        $this->loans->accrue('2027-01-31');
    }

    ($this->pay)($loan, '2027-02-01')->interest(egp($interest))->through('main_bank');

    // The next installment does not pay for it.
    expect(($this->baseOf)('5302', '2130', '2301'))->toBe([$expense, '0.00', '1100.00'])
        ->and(dues($this->loans->state($loan)->dues)[0])->toBe(['2027-03-01', '100.00', '11.00']);
})->with(['more' => ['12.40', true, '12.40'], 'less' => ['11', true, '11.00'], 'nothing' => ['0', true, '0.00'], 'without accrual' => ['13', false, '13.00']]);

it('spreads what is left again after an early payment', function () {
    $loan = ($this->borrow)();
    ($this->pay)($loan, '2027-02-01')->through('main_bank');
    // Halfway through a month that has 28 days: 14 × 11 ÷ 28.
    ($this->pay)($loan, '2027-02-15')->early(egp('550'))->through('main_bank');
    $dues = dues($this->loans->state($loan)->dues);

    // 550 for 14 days of 365 are 2.53, and 5.50 are left from before.
    expect($dues)->toHaveCount(11)
        ->and($dues[0])->toBe(['2027-03-01', '50.00', '8.03'])
        ->and($dues[1])->toBe(['2027-04-01', '50.00', '5.00'])
        ->and(($this->owed)($loan))->toBe(['550.00', '0.00']);

    $this->loans->accrue('2027-02-28');
    expect(($this->owed)($loan)[1])->toBe('8.03');
    ($this->pay)($loan, '2027-03-01')->through('main_bank');
    expect(($this->owed)($loan))->toBe(['500.00', '0.00']);
});

it('follows new terms after an early payment', function () {
    $loan = ($this->borrow)();
    ($this->pay)($loan, '2027-01-01')->early(egp('200'), LoanTerms::bullet('6', 2))->through('main_bank');

    expect(dues($this->loans->state($loan)->dues))->toBe([['2027-02-01', '0.00', '5.00'], ['2027-03-01', '1000.00', '5.00']])
        ->and($loan->refresh()->method)->toBe(LoanMethod::Bullet);

    $loan = $this->loans->undo($loan);
    expect([$loan->method, $loan->percent])->toBe([LoanMethod::EqualPrincipal, '12'])
        ->and($this->loans->state($loan)->dues)->toHaveCount(12);
});

it('pays back everything at once', function (?string $interest, string $paid) {
    $loan = ($this->borrow)();
    $this->loans->accrue('2027-01-31');
    $payment = ($this->pay)($loan, '2027-02-15')->everything();
    ($interest === null ? $payment : $payment->interest(egp($interest)))->through('main_bank');

    // 12 of January, and 14 of the 28 days in February that cost 11.
    expect(($this->baseOf)('2301', '2130', '5302'))->toBe(['0.00', '0.00', $paid])
        ->and($loan->refresh()->settled_on)->not->toBeNull()
        ->and($this->loans->state($loan)->dues)->toBe([])
        ->and($this->loans->accrue('2027-12-31')->entries)->toBe([]);
})->with(['by the day' => [null, '17.50'], 'as the bank says' => ['30', '30.00'], 'less than before' => ['1', '1.00']]);

it('changes the interest of the rest', function () {
    $loan = ($this->borrow)();
    ($this->pay)($loan, '2027-02-01')->through('main_bank');
    $this->loans->accrue('2027-02-28');
    $loan = $this->loans->reschedule($loan, LoanTerms::equalPrincipal('24', 11), '2027-03-01');
    $dues = dues($this->loans->state($loan)->dues);

    // 11 of February is still owed, and 2 % of 1100 comes on top.
    expect($dues[0])->toBe(['2027-04-01', '100.00', '33.00'])->and($dues[1])->toBe(['2027-05-01', '100.00', '20.00'])
        ->and($loan->percent)->toBe('24');

    $this->loans->accrue('2027-03-31');
    expect(($this->baseOf)('2130', '5302'))->toBe(['33.00', '45.00']);
    ($this->pay)($loan, '2027-04-01')->through('main_bank');
    expect(($this->baseOf)('2130'))->toBe(['0.00']);
});

it('lends money and gets it back', function () {
    $loan = $this->loans->lend('Sister', egp('1000'), LoanTerms::bullet('12', 2))->on('2027-01-01')->fee(egp('5'))->through('main_bank');
    expect(($this->baseOf)('1240', '1110', '5301'))->toBe(['1000.00', '-1005.00', '5.00']);

    $this->loans->accrue('2027-01-31');
    expect(($this->baseOf)('1430', '4210'))->toBe(['10.00', '10.00']);
    ($this->pay)($loan, '2027-02-01')->through('main_bank');
    ($this->pay)($loan, '2027-03-01')->through('main_bank');

    expect(($this->baseOf)('1240', '1430', '4210', '1110'))->toBe(['0.00', '0.00', '20.00', '15.00']);
});

it('finds the exchange difference of a foreign loan', function (string $kind, string $rate, string $account, string $amount) {
    foreach (['2027-01-01' => '50', '2027-01-31' => '51'] as $day => $of) {
        $this->books->rates()->set('USD', 'EGP', $of, $day);
    }
    $loan = $this->loans->{$kind}('Dollars', usd('1000'), LoanTerms::bullet('12'))->on('2027-01-01')->through('dollars');
    $this->loans->accrue('2027-01-31');
    $this->books->revaluation()->post('2027-01-31');
    ($this->pay)($loan, '2027-02-01')->rate($rate)->through('dollars');

    // The principal moved from 50 and its 10 of interest from 51.
    expect($this->books->balance($account, includeAdjusting: true)->base->amount())->toBe($amount)
        ->and($this->books->moneyAccounts()->balance('dollars')->abs()->amount())->toBe('10.00');
})->with([
    'loss of a debt' => ['borrow', '53', '5310', '3020.00'],
    'gain of a debt' => ['borrow', '49', '4301', '1020.00'],
    'gain of a claim' => ['lend', '53', '4301', '3020.00'],
    'loss of a claim' => ['lend', '49', '5310', '1020.00'],
]);

it('pays a foreign loan in pounds', function () {
    $this->books->rates()->set('USD', 'EGP', '50', '2027-01-01');
    $loan = $this->loans->borrow('Dollars', usd('100'), LoanTerms::bullet('12'))->on('2027-01-01')->through('main_bank');
    expect(($this->baseOf)('1110', '2301'))->toBe(['5000.00', '5000.00'])->and($this->books->balance('2301')->in('USD')->amount())->toBe('100.00');

    ($this->pay)($loan, '2027-02-01')->rate('52')->fee(usd('1'))->through('main_bank');
    expect($this->books->moneyAccounts()->balance('main_bank')->amount())->toBe('-304.00')
        ->and($this->books->balance('2301')->in('USD')->isZero())->toBeTrue();
});

it('borrows at the rate that the bank gave', function () {
    $this->loans->borrow('Dollars', usd('100'), LoanTerms::bullet('12'))->on('2027-01-01')->rate('49.5')->through('main_bank');

    expect(($this->baseOf)('1110', '2301'))->toBe(['4950.00', '4950.00']);
});

it('refuses a bank account in a third currency', function () {
    $this->books->rates()->set('EUR', 'EGP', '60', '2027-01-01');

    expect(fn () => $this->loans->borrow('Euros', Money::of('5', 'EUR'), LoanTerms::bullet('1'))->on('2027-01-01')->through('dollars'))
        ->toThrow(CurrencyMismatch::class, 'Account [1111] holds USD, not EUR. Transfer the money first.');
});

it('takes over a loan from other books', function () {
    $this->books->openingBalances('2027-01-01')->credit('loans_payable', egp('500'))->post();
    $entries = JournalEntry::query()->count();
    $loan = $this->loans->borrow('Old', egp('500'), LoanTerms::equalPrincipal('12', 5))->on('2027-01-01')->register();

    expect(JournalEntry::query()->count())->toBe($entries)->and(($this->owed)($loan))->toBe(['500.00', '0.00']);
    $this->loans->accrue('2027-01-31');
    expect(($this->baseOf)('5302'))->toBe(['5.00']);
});

it('takes back the last thing that happened, one after the other', function () {
    $loan = ($this->borrow)('100', LoanTerms::bullet('12'));
    $this->loans->accrue('2027-01-31');
    ($this->pay)($loan, '2027-02-01')->through('main_bank');

    $loan = $this->loans->undo($loan);
    expect($loan->settled_on)->toBeNull()->and(($this->owed)($loan))->toBe(['100.00', '1.00']);
    $loan = $this->loans->undo($loan, '2027-02-05');
    expect(($this->owed)($loan))->toBe(['100.00', '0.00'])->and($this->books->balance('2130', '2027-02-01')->base->amount())->toBe('1.00');
    $loan = $this->loans->undo($loan);

    expect(($this->baseOf)('1110', '2301', '2130', '5302'))->toBe(['0.00', '0.00', '0.00', '0.00'])
        ->and($loan->settled_on)->not->toBeNull()
        ->and($this->loans->state($loan)->dues)->toBe([])
        ->and(fn () => $this->loans->undo($loan))->toThrow(InvalidLoan::class, 'nothing is left to take back');
});

it('takes back a new plan and the end of a loan', function () {
    $loan = ($this->borrow)();
    $before = dues($this->loans->state($loan)->dues);
    $this->loans->reschedule($loan, LoanTerms::custom([['2027-06-01', egp('1200'), egp('60')]]), '2027-01-10');
    expect($this->loans->state($loan)->dues)->toHaveCount(1);
    $loan = $this->loans->undo($loan);
    expect(dues($this->loans->state($loan)->dues))->toBe($before)->and($loan->method)->toBe(LoanMethod::EqualPrincipal);

    ($this->pay)($loan, '2027-01-10')->everything()->through('main_bank');
    $loan = $this->loans->undo($loan);
    expect(dues($this->loans->state($loan)->dues))->toBe($before);
});

it('only reverses its entries through the loan', function () {
    $loan = ($this->borrow)();

    expect(fn () => $this->books->reverse($loan->movements()->with('entry')->first()->entry))->toThrow(InvalidReversal::class, 'belongs to [LN-000001], which still stands');
});

it('refuses what cannot be a loan', function (Closure $act, string $message) {
    expect(fn () => $act->bindTo($this)())->toThrow(InvalidLoan::class, $message)->and(Loan::query()->count())->toBe(0)->and(($this->baseOf)('1110'))->toBe(['0.00']);
})->with([
    'no name' => [fn () => $this->loans->borrow('', egp('1'), LoanTerms::bullet('1'))->on('2027-01-01')->register(), 'its name must have 1 to 191 characters'],
    'no amount' => [fn () => ($this->borrow)('0'), 'its amount must be above zero'],
    'fee of nothing' => [fn () => $this->loans->borrow('X', egp('1'), LoanTerms::bullet('1'))->on('2027-01-01')->fee(egp('1'))->register(), 'a fee needs an account that pays it'],
    'fee of zero' => [fn () => $this->loans->borrow('X', egp('1'), LoanTerms::bullet('1'))->on('2027-01-01')->fee(egp('0'))->through('main_bank'), 'a fee must be above zero and in EGP'],
    'fee in dollars' => [fn () => $this->loans->borrow('X', egp('1'), LoanTerms::bullet('1'))->on('2027-01-01')->fee(usd('1'))->through('main_bank'), 'a fee must be above zero and in EGP'],
    'no installments' => [fn () => ($this->borrow)(terms: LoanTerms::annuity('1', 0)), 'it needs 1 to 600 installments'],
    'too many installments' => [fn () => ($this->borrow)(terms: LoanTerms::annuity('1', 601)), 'it needs 1 to 600 installments'],
    'empty plan' => [fn () => ($this->borrow)(terms: LoanTerms::custom([])), 'it needs 1 to 600 installments'],
    'no months between' => [fn () => ($this->borrow)(terms: LoanTerms::annuity('1', 1, every: 0)), 'there must be 1 to 12 months'],
    'years between' => [fn () => ($this->borrow)(terms: LoanTerms::annuity('1', 1, every: 13)), 'there must be 1 to 12 months'],
    'negative interest' => [fn () => ($this->borrow)(terms: LoanTerms::annuity('-1', 1)), 'the interest must be 0 to 1000 percent'],
    'usury' => [fn () => ($this->borrow)(terms: LoanTerms::annuity('1001', 1)), 'the interest must be 0 to 1000 percent'],
    'interest in words' => [fn () => ($this->borrow)(terms: LoanTerms::annuity('ten', 1)), 'the interest must be 0 to 1000 percent'],
    'due at once' => [fn () => ($this->borrow)(terms: LoanTerms::annuity('1', 1, firstDueOn: '2027-01-01')), 'the first installment must be due after the loan starts'],
    'plan out of order' => [fn () => ($this->borrow)('2', LoanTerms::custom([['2027-02-01', egp('1'), egp('0')], ['2027-02-01', egp('1'), egp('0')]])), 'every installment must be due after the one before it'],
    'plan in dollars' => [fn () => ($this->borrow)('2', LoanTerms::custom([['2027-02-01', usd('2'), egp('0')]])), 'every amount must be in EGP and not negative'],
    'interest in dollars' => [fn () => ($this->borrow)('2', LoanTerms::custom([['2027-02-01', egp('2'), usd('0')]])), 'every amount must be in EGP and not negative'],
    'plan below zero' => [fn () => ($this->borrow)('2', LoanTerms::custom([['2027-02-01', egp('-2'), egp('0')]])), 'every amount must be in EGP and not negative'],
    'interest below zero' => [fn () => ($this->borrow)('2', LoanTerms::custom([['2027-02-01', egp('2'), egp('-1')]])), 'every amount must be in EGP and not negative'],
    'plan that is too short' => [fn () => ($this->borrow)('2', LoanTerms::custom([['2027-02-01', egp('1'), egp('0')]])), 'the installments pay back 1.00 EGP of 2.00 EGP'],
    'control account' => [fn () => $this->loans->borrow('X', egp('1'), LoanTerms::bullet('1'))->on('2027-01-01')->accounts('accounts_payable')->register(), 'is a group or a control account'],
    'group account' => [fn () => $this->loans->borrow('X', egp('1'), LoanTerms::bullet('1'))->on('2027-01-01')->accounts(interest: $this->books->account('5300'))->register(), 'is a group or a control account'],
]);

it('refuses what cannot happen to a loan', function (Closure $act, string $message) {
    $loan = ($this->borrow)('1200', LoanTerms::custom([['2027-02-01', egp('600'), egp('12')], ['2027-03-01', egp('600'), egp('6')]]));

    expect(fn () => $act->bindTo($this)($loan))->toThrow(InvalidLoan::class, $message)->and(($this->owed)($loan))->toBe(['1200.00', '0.00']);
})->with([
    'before it was opened' => [fn ($loan) => ($this->pay)($loan, '2026-12-31')->through('main_bank'), 'something already happened to it on 2027-01-01'],
    'dollars' => [fn ($loan) => ($this->pay)($loan, '2027-02-01')->amount(usd('1'))->through('main_bank'), 'what is paid must be in EGP and not negative, [1.00 USD] given'],
    'negative interest' => [fn ($loan) => ($this->pay)($loan, '2027-02-01')->interest(egp('-1'))->through('main_bank'), 'what is paid must be in EGP and not negative, [-1.00 EGP] given'],
    'nothing' => [fn ($loan) => ($this->pay)($loan, '2027-02-01')->amount(egp('0'))->through('main_bank'), 'nothing would be paid'],
    'amount with interest' => [fn ($loan) => ($this->pay)($loan, '2027-02-01')->amount(egp('5'))->interest(egp('5'))->through('main_bank'), 'the interest of the bank goes with a whole installment'],
    'everything with an amount' => [fn ($loan) => ($this->pay)($loan, '2027-01-05')->amount(egp('5'))->everything()->through('main_bank'), 'everything has no other amount'],
    'early with interest' => [fn ($loan) => ($this->pay)($loan, '2027-01-05')->early(egp('5'))->interest(egp('5'))->through('main_bank'), 'its interest is paid with the next installment'],
    'early while one is due' => [fn ($loan) => ($this->pay)($loan, '2027-02-01')->early(egp('5'))->through('main_bank'), 'an installment is due. Pay that first'],
    'early all' => [fn ($loan) => ($this->pay)($loan, '2027-01-05')->early(egp('1200'))->through('main_bank'), 'that is all of the 1200.00 EGP that is left. Pay everything instead'],
    'early without a plan' => [fn ($loan) => ($this->pay)($loan, '2027-01-05')->early(egp('5'))->through('main_bank'), 'its plan was given. Say what comes then'],
    'undone too early' => [fn ($loan) => $this->loans->undo($loan, '2026-12-31'), 'it only happened on 2027-01-01'],
]);

it('cannot plan a principal again that is gone', function () {
    $loan = ($this->borrow)('10', LoanTerms::custom([['2027-02-01', egp('10'), egp('0')], ['2027-03-01', egp('0'), egp('1')]]));
    ($this->pay)($loan, '2027-02-01')->through('main_bank');

    expect($loan->refresh()->settled_on)->toBeNull()
        ->and(fn () => $this->loans->reschedule($loan, LoanTerms::bullet('1'), '2027-02-01'))->toThrow(InvalidLoan::class, 'its principal is paid back already');
    ($this->pay)($loan, '2027-03-01')->through('main_bank');
    expect($loan->refresh()->settled_on)->not->toBeNull();
});

it('opens and pays only once for the same key', function () {
    $open = fn (string $amount = '100') => $this->loans->borrow('Once', egp($amount), LoanTerms::bullet('12', 2))->on('2027-01-01')->source(Invoice::issue())->idempotencyKey('k')->through('main_bank');
    $loan = $open();
    $pay = fn () => ($this->pay)($loan, '2027-02-01')->idempotencyKey('p')->through('main_bank');

    expect($open()->is($loan))->toBeTrue()
        ->and($pay()->is($pay()))->toBeTrue()
        ->and(($this->baseOf)('1110'))->toBe(['99.00'])
        ->and($loan->movements()->first()->source()->first())->toBeInstanceOf(Invoice::class)
        ->and(fn () => $open('5'))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $this->loans->borrow('Once', egp('5'), LoanTerms::bullet('1'))->on('2027-01-01')->register())->toThrow(InvalidLoan::class, 'There already is a loan [Once].');
});

it('does not let one loan hold up the others', function () {
    $this->books->accounts()->create('5303', 'Closed', AccountType::Expense, parent: '5300');
    $bad = $this->loans->borrow('Bad', egp('100'), LoanTerms::bullet('12', 3))->on('2027-01-01')->accounts(interest: $this->books->account('5303'))->through('main_bank');
    ($this->borrow)();
    $this->books->accounts()->update('5303', ['is_active' => false]);
    $run = $this->loans->accrue('2027-02-28');

    expect($run->entries)->toHaveCount(2)->and($run->failures)->toHaveCount(1)
        ->and($run->failures[0]->source->is($bad))->toBeTrue()
        ->and($run->failures[0]->day->format('Y-m-d'))->toBe('2027-01-31');

    $this->artisan('accounting:recurring', ['--until' => '2027-03-31'])
        ->expectsOutputToContain('[ACME] posted 1 months of interest.')
        ->expectsOutputToContain('[ACME] Bad, 2027-01-31:')
        ->assertFailed();
});

it('does not add interest to a closed month', function () {
    ($this->borrow)();
    setPeriodStatus($this->books->periods()->on('2027-01-15'), 'closed');

    expect($this->loans->accrue('2027-02-28')->failures[0]->reason)->toBeInstanceOf(PeriodClosed::class);
});

it('shows what is overdue and what is due within a year', function () {
    $loan = ($this->borrow)('2400', LoanTerms::equalPrincipal('12', 24));
    $this->loans->accrue('2027-01-31');
    $report = $this->loans->report('2027-03-01');

    expect($report->toArray())->toBe(['on' => '2027-03-01', 'rows' => [[
        'number' => $loan->number, 'name' => 'Bank loan', 'kind' => 'borrowed', 'currency' => 'EGP', 'principal' => '2400.00',
        'within_a_year' => '1400.00', 'accrued_interest' => '24.00', 'overdue' => '124.00', 'next_due_on' => '2027-02-01',
    ]]])
        ->and(json_encode($report))->toBe(json_encode($report->toArray()))
        ->and($report->toCsv())->toBe("number,name,kind,currency,principal,within_a_year,accrued_interest,overdue,next_due_on\nLN-000001,\"Bank loan\",borrowed,EGP,2400.00,1400.00,24.00,124.00,2027-02-01\n");

    $this->travelTo('2027-01-05');
    expect($this->loans->report()->on->format('Y-m-d'))->toBe('2027-01-05')->and($this->loans->accrue()->entries)->toBe([]);
});

it('puts the interest on its cost center', function () {
    $this->books->dimensions()->create('cost_center', 'Cost center');
    $this->books->dimensions()->addValue('cost_center', 'A', 'A');
    $borrow = fn (string $center) => $this->loans->borrow('X', egp('100'), LoanTerms::bullet('12'))->on('2027-01-01')->dimensions(['cost_center' => $center])->through('main_bank');
    expect(fn () => $borrow('X'))->toThrow(DimensionNotFound::class);
    $borrow('A');
    $this->loans->accrue('2027-01-31');

    expect(json_encode($this->books->reports()->dimensionSummary('cost_center', '2027-01-01', '2027-12-31')))->toContain('"1.00"');
});

it('stays with its own entity, and works only when the feature is on', function () {
    $loan = ($this->borrow)();
    $other = Books::open('OTHER');
    expect(fn () => $other->loans()->undo($loan))->toThrow(EntityMismatch::class)
        ->and(fn () => $other->loans()->state($loan))->toThrow(EntityMismatch::class);

    foreach ([
        fn () => $other->loans()->accrue('2027-01-31'),
        fn () => $other->loans()->reschedule($loan, LoanTerms::bullet('1'), '2027-01-31'),
        fn () => $other->loans()->borrow('X', egp('1'), LoanTerms::bullet('1'))->on('2027-01-01')->register(),
    ] as $act) {
        expect($act)->toThrow(FeatureDisabled::class);
    }

    expect(fn () => $this->books->features()->disable('loans'))->toThrow(FeatureInUse::class, 'loans are not paid back yet.');
    ($this->pay)($loan, '2027-01-01')->everything()->through('main_bank');
    $this->books->features()->disable('loans');
    $this->artisan('accounting:recurring', ['entity' => 'ACME'])->expectsOutputToContain('[ACME] does not use months of interest.');
});

it('keeps the accounts of a loan, and a trail of what happened', function () {
    $this->books->accounts()->create('5303', 'Interest of X', AccountType::Expense, parent: '5300');
    $loan = $this->loans->borrow('X', egp('100'), LoanTerms::bullet('12', 2))->on('2027-01-01')->accounts(interest: $this->books->account('5303'))->through('main_bank');
    ($this->pay)($loan, '2027-02-01')->through('main_bank');
    $this->loans->reschedule($loan, LoanTerms::bullet('1'), '2027-02-01');
    $this->loans->undo($loan);

    expect(AuditEvent::query()->where('event', 'like', 'loan.%')->orderBy('id')->pluck('event')->all())->toBe(['loan.opened', 'loan.paid', 'loan.rescheduled', 'loan.undone'])
        ->and(fn () => $this->books->accounts()->delete('5303'))->toThrow(AccountInUse::class);
});
