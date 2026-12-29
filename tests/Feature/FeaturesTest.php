<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Accounting as Manager;
use MohamedMoussaSoli\Accounting\Core\Features\Feature;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureRegistry;
use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDependency;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureInUse;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidFeature;
use MohamedMoussaSoli\Accounting\Exceptions\UnknownFeature;
use MohamedMoussaSoli\Accounting\Facades\Accounting;

beforeEach(function () {
    $this->busy = null;
    config(['accounting.features' => []]);

    // Its own registry, so that the package's features do not matter here.
    app()->instance(FeatureRegistry::class, $registry = new FeatureRegistry);
    app()->forgetInstance(Manager::class);
    Accounting::clearResolvedInstances();
    $registry->register(new Feature('treasury', blocker: fn () => $this->busy));
    $registry->register(new Feature('cheques', requires: ['treasury']));
    $registry->register(new Feature('receivables', enabledByDefault: true));
    $registry->register(new Feature('payables'));
    $registry->register(new Feature('payments', requires: [['receivables', 'payables']], enabledByDefault: true));

    $this->features = Accounting::createEntity('ACME', 'Acme', 'EGP')->features();
});

it('follows the default, then the config, then the entity', function () {
    expect($this->features->enabled('receivables'))->toBeTrue()->and($this->features->enabled('payables'))->toBeFalse();

    config(['accounting.features' => ['receivables' => false, 'payables' => true]]);
    expect($this->features->enabled('receivables'))->toBeFalse()->and($this->features->enabled('payables'))->toBeTrue();

    $this->features->enable('receivables');
    $this->features->disable('payables');
    expect($this->features->enabled('receivables'))->toBeTrue()->and($this->features->enabled('payables'))->toBeFalse();
});

it('switches a feature for one entity only', function () {
    $other = Accounting::createEntity('OTHER', 'Other', 'EGP')->features();
    $this->features->enable('treasury');

    expect($this->features->enabled('treasury'))->toBeTrue()
        ->and($other->enabled('treasury'))->toBeFalse()
        ->and(AuditEvent::query()->where('event', 'feature.enabled')->sole()->payload)->toBe(['feature' => 'treasury']);
});

it('enables a feature only after its requirements', function () {
    expect(fn () => $this->features->enable('cheques'))->toThrow(FeatureDependency::class, 'treasury');

    $this->features->enable('treasury');
    $this->features->enable('cheques');

    expect($this->features->all())->toBe(['treasury' => true, 'cheques' => true, 'receivables' => true, 'payables' => false, 'payments' => true]);
});

it('does not disable what an enabled feature needs', function () {
    $this->features->enable('treasury');
    $this->features->enable('cheques');

    expect(fn () => $this->features->disable('treasury'))->toThrow(FeatureDependency::class, 'cheques');

    $this->features->disable('cheques');
    $this->features->disable('treasury');

    expect($this->features->enabled('treasury'))->toBeFalse();
});

it('is satisfied by any one of several alternatives', function () {
    expect(fn () => $this->features->disable('receivables'))->toThrow(FeatureDependency::class, 'payments');

    $this->features->enable('payables');
    $this->features->disable('receivables');

    expect($this->features->enabled('payments'))->toBeTrue()
        ->and(fn () => $this->features->disable('payables'))->toThrow(FeatureDependency::class);
});

it('is off while a requirement is off, whatever its own setting', function () {
    config(['accounting.features' => ['cheques' => true]]);

    expect($this->features->enabled('cheques'))->toBeFalse();
});

it('lets a feature refuse to be disabled while it is in use', function () {
    $this->busy = 'two cheques are open.';
    $this->features->disable('treasury');
    $this->features->enable('treasury');

    expect(fn () => $this->features->disable('treasury'))->toThrow(FeatureInUse::class, 'two cheques are open.')
        ->and($this->features->enabled('treasury'))->toBeTrue();
});

it('guards the operations of a disabled feature', function () {
    expect(fn () => $this->features->ensure('treasury'))->toThrow(FeatureDisabled::class, 'ACME');

    $this->features->enable('treasury');
    $this->features->ensure('treasury');
});

it('refuses unknown and repeated features', function () {
    expect(fn () => $this->features->enabled('nope'))->toThrow(UnknownFeature::class)
        ->and(fn () => $this->features->enable('nope'))->toThrow(UnknownFeature::class)
        ->and(fn () => $this->features->disable('nope'))->toThrow(UnknownFeature::class)
        ->and(fn () => Accounting::features()->register(new Feature('treasury')))->toThrow(InvalidFeature::class)
        ->and(fn () => Accounting::features()->register(new Feature('new', requires: ['nope'])))->toThrow(UnknownFeature::class);
});
