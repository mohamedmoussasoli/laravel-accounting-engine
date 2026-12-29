<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Exceptions\DimensionInUse;
use MohamedMoussaSoli\Accounting\Exceptions\DimensionNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\DimensionRequired;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\IdempotencyConflict;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDimension;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\LineDimension;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;

beforeEach(function () {
    $this->books = Books::open();
    $this->dimensions = $this->books->dimensions();
    $this->dimensions->create('cost_center', ['en' => 'Cost center', 'ar' => 'مركز تكلفة']);
    $this->dimensions->create('project', 'Project');

    $this->dimensions->addValue('cost_center', 'FACTORY', 'Factory', group: true);
    $this->dimensions->addValue('cost_center', '100', 'Line 1', parent: 'FACTORY');
    $this->dimensions->addValue('cost_center', '200', 'Line 2', parent: 'FACTORY');
    $this->dimensions->addValue('cost_center', 'ADMIN', 'Administration');
    $this->dimensions->addValue('project', 'P1', 'Tower');

    $this->spend = fn (array $dimensions, string $amount = '100') => $this->books->journal()->on('2027-01-10')
        ->debit('rent_expense', egp($amount), dimensions: $dimensions)->credit('main_cash', egp($amount));
});

function shares(JournalEntry $entry): array
{
    return LineDimension::query()->with(['value', 'dimension'])
        ->whereIn('line_id', $entry->lines()->pluck('id'))->orderBy('id')->get()
        ->map(fn (LineDimension $share) => [$share->dimension->code, $share->value->code, $share->amount, $share->base_amount])->all();
}

it('gives a whole line to one value per dimension', function () {
    $entry = ($this->spend)(['cost_center' => '100', 'project' => 'P1'])->post();

    expect(shares($entry))->toBe([['cost_center', '100', 10000, 10000], ['project', 'P1', 10000, 10000]])
        ->and($entry->lines()->first()->dimensions)->toHaveCount(2)
        ->and($this->books->verifier()->problems())->toBe([]);
});

it('splits a line by ratio without losing a piaster, in both currencies', function () {
    $entry = $this->books->journal()->on('2027-01-10')
        ->debit('rent_expense', usd('100'), rate: '48.335', dimensions: ['cost_center' => ['100' => 1, '200' => 1, 'ADMIN' => 1]])
        ->credit('main_bank', usd('100'), rate: '48.335')
        ->post();

    $shares = shares($entry);

    expect(array_column($shares, 2))->toBe([3334, 3333, 3333])
        ->and(array_column($shares, 3))->toBe([161117, 161117, 161116])
        ->and(array_sum(array_column($shares, 3)))->toBe(483350);
});

it('leaves out a value that would get nothing', function () {
    $entry = ($this->spend)(['cost_center' => ['100' => 1, '200' => 1]], '0.01')->post();

    expect(shares($entry))->toBe([['cost_center', '100', 1, 1]]);
});

it('mirrors the split in a reversal, although the value was deactivated since', function () {
    $entry = ($this->spend)(['cost_center' => ['100' => 70, 'ADMIN' => 30]])->post();
    $this->dimensions->updateValue('cost_center', '100', ['is_active' => false]);

    expect(shares($this->books->reverse($entry)))->toBe(shares($entry));
});

it('keeps the split in a draft and checks it again when posted', function () {
    $draft = ($this->spend)(['cost_center' => ['100' => 70, 'ADMIN' => 30]])->saveDraft();
    $before = shares($draft);
    $this->dimensions->updateValue('cost_center', '100', ['is_active' => false]);

    expect(fn () => $this->books->ledger()->postDraft($draft))->toThrow(InvalidDimension::class, 'inactive')
        ->and(shares($draft))->toBe($before);

    $this->dimensions->updateValue('cost_center', '100', ['is_active' => true]);
    expect(shares($this->books->ledger()->postDraft($draft)))->toBe($before);

    $this->books->ledger()->deleteDraft(($this->spend)(['project' => 'P1'])->saveDraft());
    expect(LineDimension::query()->count())->toBe(2);
});

it('refuses unusable values', function (array $wanted, string $exception, string $message) {
    expect(fn () => ($this->spend)($wanted)->post())->toThrow($exception, $message)
        ->and(JournalEntry::query()->count())->toBe(0);
})->with([
    'unknown dimension' => [['branch' => 'X'], DimensionNotFound::class, 'no dimension [branch]'],
    'unknown value' => [['project' => 'P9'], DimensionNotFound::class, 'no value [P9]'],
    'value of another dimension' => [['project' => '100'], DimensionNotFound::class, 'no value [100]'],
    'group' => [['cost_center' => 'FACTORY'], InvalidDimension::class, 'is a group'],
    'no values' => [['cost_center' => []], InvalidDimension::class, 'at least one value'],
]);

it('can be required on an account', function () {
    $this->dimensions->require('5210', 'cost_center');
    $this->dimensions->require('5210', 'cost_center');

    expect(fn () => ($this->spend)(['project' => 'P1'])->post())->toThrow(DimensionRequired::class, '[5210] needs a [cost_center]')
        ->and(($this->spend)(['cost_center' => 'ADMIN'])->post()->isPosted())->toBeTrue()
        ->and(fn () => $this->dimensions->require('5200', 'cost_center'))->toThrow(InvalidDimension::class);

    $this->dimensions->makeOptional('5210', 'cost_center');
    expect(($this->spend)([])->post()->isPosted())->toBeTrue();
});

it('stops when the feature is off, and asks for nothing', function () {
    $this->dimensions->require('5210', 'cost_center');
    $this->books->features()->disable('dimensions');

    expect(fn () => ($this->spend)(['cost_center' => '100'])->post())->toThrow(FeatureDisabled::class)
        ->and(($this->spend)([])->post()->isPosted())->toBeTrue();
});

it('is part of what a retry must repeat', function () {
    $post = fn (array $dimensions) => ($this->spend)($dimensions)->idempotencyKey('k')->post()->id;
    $first = $post(['cost_center' => ['100' => 1, '200' => 2], 'project' => 'P1']);

    expect($post(['project' => 'P1', 'cost_center' => ['200' => '2', '100' => '1']]))->toBe($first)
        ->and(fn () => $post(['cost_center' => ['100' => 1, '200' => 3], 'project' => 'P1']))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $post([]))->toThrow(IdempotencyConflict::class);
});

it('keeps its tree in order', function () {
    expect(fn () => $this->dimensions->create('cost_center', 'x'))->toThrow(InvalidDimension::class, 'already exists')
        ->and(fn () => $this->dimensions->create('Cost', 'x'))->toThrow(InvalidDimension::class, 'not a valid')
        ->and(fn () => $this->dimensions->addValue('cost_center', '100', 'x'))->toThrow(InvalidDimension::class, 'already has')
        ->and(fn () => $this->dimensions->addValue('cost_center', ' ', 'x'))->toThrow(InvalidDimension::class, 'not a valid')
        ->and(fn () => $this->dimensions->addValue('cost_center', 'X', 'x', parent: 'ADMIN'))->toThrow(InvalidDimension::class, 'not a group')
        ->and(fn () => $this->dimensions->updateValue('cost_center', 'FACTORY', ['parent_id' => $this->dimensions->value('cost_center', 'FACTORY')->id]))->toThrow(InvalidDimension::class, 'below itself')
        ->and(fn () => $this->dimensions->updateValue('cost_center', '100', ['parent_id' => $this->dimensions->value('project', 'P1')->id]))->toThrow(InvalidDimension::class, 'same dimension')
        ->and(fn () => $this->dimensions->updateValue('cost_center', '100', ['parent_id' => 999]))->toThrow(InvalidDimension::class, 'same dimension')
        ->and(fn () => $this->dimensions->updateValue('cost_center', '100', ['code' => '200']))->toThrow(InvalidDimension::class, 'already has')
        ->and(fn () => $this->dimensions->updateValue('cost_center', '100', ['code' => '']))->toThrow(InvalidDimension::class, 'not a valid')
        ->and(fn () => $this->dimensions->updateValue('cost_center', '100', ['dimension_id' => 1]))->toThrow(InvalidDimension::class, 'cannot be edited')
        ->and(fn () => $this->dimensions->updateValue('cost_center', 'FACTORY', ['is_group' => false]))->toThrow(DimensionInUse::class)
        ->and($this->dimensions->updateValue('cost_center', '100', ['code' => '101', 'name' => 'New'])->refresh()->only(['code', 'name']))->toBe(['code' => '101', 'name' => ['en' => 'New']])
        ->and($this->dimensions->find('cost_center')->displayName('ar'))->toBe('مركز تكلفة')
        ->and($this->dimensions->find('cost_center')->values()->pluck('code')->all())->toBe(['101', '200', 'ADMIN', 'FACTORY']);
});

it('only deletes values nothing points to', function () {
    ($this->spend)(['cost_center' => '100'])->post();

    expect(fn () => $this->dimensions->deleteValue('cost_center', '100'))->toThrow(DimensionInUse::class)
        ->and(fn () => $this->dimensions->deleteValue('cost_center', 'FACTORY'))->toThrow(DimensionInUse::class)
        ->and(fn () => $this->dimensions->updateValue('cost_center', '100', ['is_group' => true]))->toThrow(DimensionInUse::class);

    $value = $this->dimensions->value('cost_center', 'ADMIN');
    $this->dimensions->deleteValue('cost_center', $value);

    expect(fn () => $this->dimensions->deleteValue('cost_center', $value))->toThrow(DimensionNotFound::class, 'no longer exists');
});

it('belongs to one entity', function () {
    $foreign = Books::open('OTHER')->dimensions()->create('cost_center', 'x');

    expect(fn () => $this->dimensions->resolve($foreign))->toThrow(EntityMismatch::class);
});

it('notices a split that no longer adds up', function () {
    ($this->spend)(['cost_center' => '100'])->post();
    DB::table('acc_line_dimensions')->update(['base_amount' => 1]);

    expect($this->books->verifier()->problems())->toBe(['Line 1 of entry '.JournalEntry::query()->value('id').' is not fully split over its dimension.']);
});

it('leads from a value back to its dimension', function () {
    $value = $this->dimensions->value('cost_center', '100');

    expect($value->dimension()->first()->code)->toBe('cost_center');
});

it('compares the one value a retry gives a line', function () {
    $post = fn (string $value) => ($this->spend)(['cost_center' => $value])->idempotencyKey('k')->post();
    $entry = $post('100');

    expect($post('100')->id)->toBe($entry->id)->and(fn () => $post('200'))->toThrow(IdempotencyConflict::class);
});

it('keeps a share that is worth something in one currency only', function () {
    $entry = $this->books->journal()->on('2027-01-10')
        ->debit('rent_expense', Money::of('1', 'JPY'), base: egp('0.02'), dimensions: ['cost_center' => ['100' => 1, '200' => 1]])
        ->credit('main_cash', egp('0.02'))->post();

    expect(shares($entry))->toBe([['cost_center', '100', 1, 1], ['cost_center', '200', 0, 1]]);
});

it('records who changed the dimensions, and only real changes', function () {
    $last = AuditEvent::query()->max('id');
    $this->dimensions->create('branch', 'Branch');
    $this->dimensions->addValue('branch', 'CAI', 'Cairo');
    $this->dimensions->updateValue('branch', 'CAI', ['is_active' => true]);
    $this->dimensions->updateValue('branch', 'CAI', ['code' => 'CAIRO']);
    $this->dimensions->require('5210', 'branch');
    $this->dimensions->makeOptional('5210', 'branch');
    $this->dimensions->deleteValue('branch', 'CAIRO');

    expect(AuditEvent::query()->where('id', '>', $last)->orderBy('id')->get()->map(fn ($event) => [$event->event, $event->payload])->all())->toEqual([
        ['dimension.created', ['code' => 'branch']],
        ['dimension_value.created', ['dimension' => 'branch', 'code' => 'CAI']],
        ['dimension_value.updated', ['dimension' => 'branch', 'changes' => ['code' => 'CAIRO']]],
        ['dimension.required', ['account' => '5210', 'dimension' => 'branch']],
        ['dimension.made_optional', ['account' => '5210', 'dimension' => 'branch']],
        ['dimension_value.deleted', ['dimension' => 'branch', 'code' => 'CAIRO']],
    ]);
});
