<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Laravel\Prompts\Prompt;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Facades\Accounting;

afterEach(fn () => File::deleteDirectory(config_path()));

it('sets up an entity without asking anything', function () {
    $this->artisan('accounting:install', [
        '--entity' => 'ACME', '--name' => 'Acme', '--currency' => 'EGP', '--fiscal-start' => '2027-07-01', '--chart' => 'egypt', '--no-interaction' => true,
    ])->expectsOutputToContain('ready')->assertSuccessful();

    $books = Accounting::for('ACME');

    expect($books->entity->name)->toBe('Acme')
        ->and($books->periods()->on('2028-06-30')->number)->toBe(12)
        ->and($books->account('3110')->displayName('en'))->toBe('Legal reserve')
        ->and(file_exists(config_path('accounting.php')))->toBeTrue();
});

it('asks for what is missing', function () {
    $this->artisan('accounting:install', ['--skip-migrations' => true])
        ->expectsQuestion('Code of the first entity (empty to skip)', 'ACME')
        ->expectsQuestion('Base currency', 'SAR')
        ->expectsQuestion('First day of the fiscal year', '2027-01-01')
        ->expectsQuestion('Name', 'Acme')
        ->expectsQuestion('Chart of accounts: none, egypt, general', 'none')
        ->assertSuccessful();

    expect(Accounting::for('ACME')->entity->base_currency)->toBe('SAR')->and(Accounting::for('ACME')->accounts()->tree())->toBe([]);
});

it('can install without an entity and run twice', function () {
    $this->artisan('accounting:install', ['--no-interaction' => true])->expectsOutputToContain('without an entity')->assertSuccessful();

    Accounting::createEntity('ACME', 'Acme', 'EGP');
    $this->artisan('accounting:install', ['--entity' => 'ACME', '--no-interaction' => true])->expectsOutputToContain('already exists')->assertSuccessful();
});

it('leaves no half made entity', function (array $options, string $message) {
    $this->artisan('accounting:install', $options + ['--entity' => 'ACME', '--no-interaction' => true])->expectsOutputToContain($message)->assertFailed();

    expect(Entity::query()->count())->toBe(0);
})->with([
    'missing options' => [['--currency' => 'EGP'], 'needs --currency'],
    'unknown currency' => [['--currency' => 'XXX', '--fiscal-start' => '2027-01-01', '--chart' => 'general'], 'Unknown currency'],
    'bad date' => [['--currency' => 'EGP', '--fiscal-start' => 'soon', '--chart' => 'general'], 'not a valid date'],
    'unknown chart' => [['--currency' => 'EGP', '--fiscal-start' => '2027-01-01', '--chart' => 'nope'], 'Unknown chart template'],
]);

it('stops when the database has no trigger support', function () {
    Config::set('database.connections.odd', ['driver' => 'sqlsrv', 'database' => 'x', 'prefix' => '', 'host' => 'localhost']);
    Config::set('database.default', 'odd');

    try {
        $this->artisan('accounting:protect')->expectsOutputToContain('not available')->assertFailed();
    } finally {
        Config::set('database.default', 'testing');
    }
});

it('stops when the migrations did not run', function () {
    // Laravel does not migrate in production unless somebody agrees.
    $this->app->detectEnvironment(fn () => 'production');
    Prompt::fallbackWhen(true);

    $this->artisan('accounting:install', ['--entity' => 'ACME'])->expectsConfirmation('Are you sure you want to run this command?', 'no')->assertFailed();
    expect(Entity::query()->count())->toBe(0);
});
