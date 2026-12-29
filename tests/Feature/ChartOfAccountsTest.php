<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Exceptions\AccountInUse;
use MohamedMoussaSoli\Accounting\Exceptions\AccountNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\AccountNotPostable;
use MohamedMoussaSoli\Accounting\Exceptions\AccountRoleNotMapped;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidAccount;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidAccountHierarchy;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidChartTemplate;
use MohamedMoussaSoli\Accounting\Exceptions\UnknownCurrency;
use MohamedMoussaSoli\Accounting\Facades\Accounting;
use MohamedMoussaSoli\Accounting\Ledger\Charts\ChartTemplates;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;

beforeEach(function () {
    $this->books = Accounting::createEntity('ACME', 'Acme', 'EGP');
    $this->accounts = $this->books->accounts();
});

function postTo(object $books, string $code, ?Customer $party = null): void
{
    $books->journal()->on('2027-01-01')->allowControlAccounts()
        ->debit($books->account($code), egp('1'), party: $party)
        ->credit('capital', egp('1'))
        ->post();
}

it('gives each type its normal side', function (AccountType $type, Side $side) {
    expect($this->accounts->create('1', 'Any', $type)->normal_side)->toBe($side);
})->with([
    [AccountType::Asset, Side::Debit],
    [AccountType::Expense, Side::Debit],
    [AccountType::Liability, Side::Credit],
    [AccountType::Equity, Side::Credit],
    [AccountType::Revenue, Side::Credit],
]);

it('stores every attribute of an account', function () {
    $this->accounts->create('1000', 'Assets', AccountType::Asset, group: true);
    $account = $this->accounts->create('1010', ['en' => 'Dollar bank', 'ar' => 'بنك دولار'], AccountType::Asset, parent: '1000', normalSide: Side::Credit, currency: 'usd', control: true, monetary: true)->refresh();

    expect($account->only(['code', 'currency', 'is_group', 'is_control', 'is_monetary', 'is_active', 'normal_side']))->toBe([
        'code' => '1010', 'currency' => 'USD', 'is_group' => false, 'is_control' => true, 'is_monetary' => true, 'is_active' => true, 'normal_side' => Side::Credit,
    ])->and($account->parent->code)->toBe('1000')
        ->and($account->entity->code)->toBe('ACME');
});

it('translates names with a fallback', function () {
    $account = $this->accounts->create('1', ['en' => 'Cash', 'ar' => 'نقدية'], AccountType::Asset);
    $arabicOnly = $this->accounts->create('2', ['ar' => 'بنك'], AccountType::Asset);
    $plain = $this->accounts->create('3', 'Till', AccountType::Asset);

    expect($account->displayName('ar'))->toBe('نقدية')
        ->and($account->displayName('fr'))->toBe('Cash')
        ->and($account->displayName())->toBe('Cash')
        ->and($arabicOnly->displayName('en'))->toBe('بنك')
        ->and($plain->name)->toBe(['en' => 'Till']);
});

it('refuses an invalid account', function (Closure $create, string $exception) {
    $this->accounts->create('1000', 'Assets', AccountType::Asset, group: true);

    expect(fn () => $create($this->accounts))->toThrow($exception);
})->with([
    'repeated code' => [fn ($accounts) => $accounts->create('1000', 'x', AccountType::Asset), InvalidAccount::class],
    'bad code' => [fn ($accounts) => $accounts->create('10 00', 'x', AccountType::Asset), InvalidAccount::class],
    'unknown currency' => [fn ($accounts) => $accounts->create('2', 'x', AccountType::Asset, currency: 'XXX'), UnknownCurrency::class],
    'group and control' => [fn ($accounts) => $accounts->create('2', 'x', AccountType::Asset, group: true, control: true), InvalidAccount::class],
    'missing parent' => [fn ($accounts) => $accounts->create('2', 'x', AccountType::Asset, parent: '9999'), AccountNotFound::class],
    'parent of another type' => [fn ($accounts) => $accounts->create('2', 'x', AccountType::Expense, parent: '1000'), InvalidAccountHierarchy::class],
]);

it('refuses a parent that is not a group or not its own', function () {
    $leaf = $this->accounts->create('1', 'Leaf', AccountType::Asset);
    $foreign = Accounting::createEntity('OTHER', 'Other', 'EGP')->accounts()->create('9', 'Foreign', AccountType::Asset, group: true);
    $account = $this->accounts->create('2', 'x', AccountType::Asset);

    expect(fn () => $this->accounts->create('3', 'x', AccountType::Asset, parent: $leaf))->toThrow(InvalidAccountHierarchy::class, 'not a group')
        ->and(fn () => $this->accounts->create('3', 'x', AccountType::Asset, parent: $foreign))->toThrow(EntityMismatch::class)
        ->and(fn () => $this->accounts->update($account, ['parent_id' => $foreign->id]))->toThrow(InvalidAccountHierarchy::class, 'another entity')
        ->and(fn () => $this->accounts->update($account, ['parent_id' => 999999]))->toThrow(InvalidAccountHierarchy::class, 'does not exist');
});

it('cannot place an account below itself', function () {
    $top = $this->accounts->create('1', 'Top', AccountType::Asset, group: true);
    $middle = $this->accounts->create('2', 'Middle', AccountType::Asset, parent: $top, group: true);
    $low = $this->accounts->create('3', 'Low', AccountType::Asset, parent: $middle, group: true);

    expect(fn () => $this->accounts->update($top, ['parent_id' => $low->id]))->toThrow(InvalidAccountHierarchy::class, 'below itself')
        ->and(fn () => $this->accounts->update($top, ['parent_id' => $top->id]))->toThrow(InvalidAccountHierarchy::class)
        ->and($this->accounts->update($low, ['parent_id' => $top->id])->parent_id)->toBe($top->id);
});

it('edits what is safe and records it', function () {
    $this->accounts->create('1', 'Cash', AccountType::Asset);

    $this->accounts->update('1', ['name' => ['en' => 'Till'], 'code' => '1-A', 'is_active' => false]);
    $this->accounts->update('1-A', ['is_active' => false]);

    expect($this->books->account('1-A')->displayName())->toBe('Till')
        ->and($this->books->account('1-A')->is_active)->toBeFalse()
        ->and(AuditEvent::query()->where('event', 'account.updated')->count())->toBe(1);
});

it('refuses unknown attributes and taken codes', function () {
    $this->accounts->create('1', 'Cash', AccountType::Asset);
    $this->accounts->create('2', 'Bank', AccountType::Asset);

    expect(fn () => $this->accounts->update('1', ['entity_id' => 5]))->toThrow(InvalidAccount::class, 'entity_id')
        ->and(fn () => $this->accounts->update('1', ['code' => '2']))->toThrow(InvalidAccount::class, 'already used');
});

it('keeps the type and level of a group that has children', function (array $change) {
    $this->accounts->create('1', 'Top', AccountType::Asset, group: true);
    $this->accounts->create('2', 'Child', AccountType::Asset, parent: '1');

    $this->accounts->update('1', $change);
})->with([[['type' => AccountType::Expense]], [['is_group' => false]]])->throws(InvalidAccountHierarchy::class);

it('locks the meaning of an account that has lines', function (array $change) {
    $books = Books::open('BOOKS');
    postTo($books, '1101');

    expect(fn () => $books->accounts()->update('1101', $change))->toThrow(AccountInUse::class);
})->with([
    'currency' => [['currency' => 'EGP']],
    'normal side' => [['normal_side' => Side::Credit]],
    'group' => [['is_group' => true]],
    'type' => [['type' => AccountType::Expense]],
    'control without parties' => [['is_control' => true]],
]);

it('can become a control account only before it is used', function () {
    $books = Books::open('BOOKS');
    expect($books->accounts()->update('1101', ['is_control' => true])->is_control)->toBeTrue();

    // Its lines would have no open items.
    postTo($books, '1110', Customer::query()->create(['name' => 'Ali']));
    expect(fn () => $books->accounts()->update('1110', ['is_control' => true]))->toThrow(AccountInUse::class);
});

it('deletes an unused account only', function () {
    $books = Books::open('BOOKS');
    postTo($books, '1101');
    $spare = $books->accounts()->create('9999', 'Spare', AccountType::Asset);

    $books->accounts()->delete($spare);

    expect($books->accounts()->find('9999'))->toBeNull()
        ->and(fn () => $books->accounts()->delete($spare))->toThrow(AccountNotFound::class)
        ->and(fn () => $books->accounts()->delete('1101'))->toThrow(AccountInUse::class, 'journal lines')
        ->and(fn () => $books->accounts()->delete('1100'))->toThrow(AccountInUse::class, 'child accounts')
        ->and(fn () => $books->accounts()->delete('1102'))->toThrow(AccountInUse::class, 'role');
});

it('walks the tree with levels', function () {
    $this->accounts->create('2', 'B', AccountType::Asset);
    $this->accounts->create('1', 'A', AccountType::Asset, group: true);
    $this->accounts->create('12', 'A2', AccountType::Asset, parent: '1');
    $this->accounts->create('11', 'A1', AccountType::Asset, parent: '1');

    expect(array_map(fn (array $row) => [$row['account']->code, $row['level']], $this->accounts->tree()))
        ->toBe([['1', 0], ['11', 1], ['12', 1], ['2', 0]])
        ->and($this->books->account('1')->children->pluck('code')->all())->toBe(['11', '12']);
});

it('keeps the accounts of entities apart', function () {
    $this->accounts->create('1', 'Mine', AccountType::Asset);
    $other = Accounting::createEntity('OTHER', 'Other', 'EGP');
    $other->accounts()->create('1', 'Theirs', AccountType::Asset);

    expect($other->account('1')->displayName())->toBe('Theirs')
        ->and(fn () => $this->accounts->update($other->account('1'), ['name' => 'x']))->toThrow(EntityMismatch::class);
});

it('maps roles to accounts', function () {
    $this->accounts->create('1', 'Cash', AccountType::Asset);
    $this->accounts->create('2', 'Bank', AccountType::Asset);
    $this->accounts->create('3', 'Group', AccountType::Asset, group: true);
    $roles = $this->books->roles();

    $roles->assign('main_cash', '1');
    $roles->assign('main_cash', '2');

    expect($roles->resolve('main_cash')->code)->toBe('2')
        ->and($roles->all())->toBe(['main_cash' => '2'])
        ->and(fn () => $roles->resolve('nothing'))->toThrow(AccountRoleNotMapped::class, 'Entity [ACME] has no account for the role [nothing].')
        ->and(fn () => $roles->assign('Bad Role', '1'))->toThrow(InvalidAccount::class)
        ->and(fn () => $roles->assign('group', '3'))->toThrow(AccountNotPostable::class);
});

it('ships usable chart templates', function (string $template) {
    $this->books->applyChart($template);

    $tree = $this->accounts->tree();
    $types = array_unique(array_map(fn (array $row) => $row['account']->type->value, $tree));

    expect($types)->toHaveCount(5)
        ->and($this->books->roles()->all())->toHaveKeys([
            'main_cash', 'main_bank', 'accounts_receivable', 'accounts_payable', 'sales_revenue', 'vat_output', 'vat_input',
            'retained_earnings', 'opening_balances', 'fx_rounding', 'fx_gain_realized', 'fx_loss_realized', 'fx_gain_unrealized', 'fx_loss_unrealized',
        ])
        ->and($this->books->roles()->resolve('accumulated_depreciation')->normal_side)->toBe(Side::Credit)
        ->and($this->books->roles()->resolve('sales_returns')->normal_side)->toBe(Side::Debit)
        ->and(array_filter($tree, fn (array $row) => array_diff(['en', 'ar'], array_keys($row['account']->name)) !== []))->toBe([]);
})->with(fn () => ChartTemplates::names());

it('accepts a chart from the host application', function () {
    $this->books->applyChart([
        ['code' => '1', 'name' => 'Assets', 'type' => 'asset', 'children' => [
            ['code' => '11', 'name' => 'Dollar bank', 'currency' => 'USD', 'role' => 'main_bank'],
        ]],
    ]);

    expect($this->books->account('11')->currency)->toBe('USD')
        ->and($this->books->roles()->resolve('main_bank')->code)->toBe('11');
});

it('applies a chart completely or not at all', function (string|array $template) {
    expect(fn () => $this->books->applyChart($template))->toThrow(InvalidChartTemplate::class)
        ->and($this->accounts->tree())->toBe([]);
})->with([
    'unknown template' => ['nope'],
    'path outside the folder' => ['../currencies'],
    'no type' => [[['code' => '1', 'name' => 'A', 'type' => 'asset'], ['code' => '2', 'name' => 'B']]],
    'no code' => [[['code' => '1', 'name' => 'A', 'type' => 'asset'], ['name' => 'B', 'type' => 'asset']]],
]);

it('does not apply a chart over existing accounts', function () {
    $this->accounts->create('1', 'Cash', AccountType::Asset);

    $this->books->applyChart('general');
})->throws(InvalidChartTemplate::class, 'without accounts');
