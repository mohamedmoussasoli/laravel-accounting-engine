<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyLocked;
use MohamedMoussaSoli\Accounting\Exceptions\EntityNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidEntity;
use MohamedMoussaSoli\Accounting\Exceptions\UnknownCurrency;
use MohamedMoussaSoli\Accounting\Facades\Accounting;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;

it('creates an entity with a default journal and an audit record', function () {
    $books = Accounting::createEntity('ACME', 'Acme Trading', 'egp');

    expect($books->entity->base_currency)->toBe('EGP')
        ->and($books->journals()->get('GEN')->displayName('ar'))->toBe('اليومية العامة')
        ->and(AuditEvent::query()->where('event', 'entity.created')->sole()->entity_id)->toBe($books->entity->id);
});

it('finds an entity by itself, its code or its owner', function () {
    $owner = Customer::query()->create(['name' => 'Tenant']);
    $entity = Accounting::createEntity('ACME', 'Acme', 'EGP', $owner)->entity;

    expect(Accounting::for($entity)->entity->id)->toBe($entity->id)
        ->and(Accounting::for('ACME')->entity->id)->toBe($entity->id)
        ->and(Accounting::for($owner)->entity->id)->toBe($entity->id)
        ->and($entity->owner->is($owner))->toBeTrue();
});

it('fails for an entity it does not know', function () {
    expect(fn () => Accounting::for('NOPE'))->toThrow(EntityNotFound::class, 'NOPE')
        ->and(fn () => Accounting::for(Customer::query()->create(['name' => 'x'])))->toThrow(EntityNotFound::class);
});

it('refuses an invalid or repeated entity', function () {
    $owner = Customer::query()->create(['name' => 'Tenant']);
    Accounting::createEntity('ACME', 'Acme', 'EGP', $owner);

    expect(fn () => Accounting::createEntity('ACME', 'Again', 'EGP'))->toThrow(InvalidEntity::class)
        ->and(fn () => Accounting::createEntity('OTHER', 'Same owner', 'EGP', $owner))->toThrow(InvalidEntity::class)
        ->and(fn () => Accounting::createEntity('has space', 'x', 'EGP'))->toThrow(InvalidEntity::class)
        ->and(fn () => Accounting::createEntity('NEW', 'x', 'EGP', new Customer))->toThrow(InvalidEntity::class)
        ->and(fn () => Accounting::createEntity('NEW', 'x', 'XXX'))->toThrow(UnknownCurrency::class)
        ->and(Entity::query()->count())->toBe(1);
});

it('locks the base currency after the first entry, drafts included', function () {
    $books = Books::open();
    $books->entity->update(['base_currency' => 'USD']);
    $books->entity->update(['base_currency' => 'EGP']);

    $books->journal()->on('2027-01-01')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->saveDraft();

    $books->entity->update(['name' => 'Renamed']);

    expect(fn () => $books->entity->update(['base_currency' => 'USD']))->toThrow(CurrencyLocked::class);
});
