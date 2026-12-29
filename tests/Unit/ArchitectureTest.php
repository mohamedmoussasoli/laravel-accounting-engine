<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\Relation;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Exceptions\AccountingException;
use MohamedMoussaSoli\Accounting\Ledger\Models\AccountBalance;

arch('every file is strictly typed')->expect('MohamedMoussaSoli\Accounting')->toUseStrictTypes();

arch('the core knows nothing above it')
    ->expect('MohamedMoussaSoli\Accounting\Core')
    ->not->toUse(['MohamedMoussaSoli\Accounting\Ledger', 'MohamedMoussaSoli\Accounting\Linking', 'MohamedMoussaSoli\Accounting\Reporting', 'MohamedMoussaSoli\Accounting\Subledger', 'MohamedMoussaSoli\Accounting\Finance', 'MohamedMoussaSoli\Accounting\Closing', 'MohamedMoussaSoli\Accounting\Approvals', 'MohamedMoussaSoli\Accounting\Budgeting', 'MohamedMoussaSoli\Accounting\Consolidation']);

arch('the ledger knows nothing above it')
    ->expect('MohamedMoussaSoli\Accounting\Ledger')
    ->not->toUse(['MohamedMoussaSoli\Accounting\Linking', 'MohamedMoussaSoli\Accounting\Reporting', 'MohamedMoussaSoli\Accounting\Console', 'MohamedMoussaSoli\Accounting\Subledger', 'MohamedMoussaSoli\Accounting\Finance', 'MohamedMoussaSoli\Accounting\Closing', 'MohamedMoussaSoli\Accounting\Approvals', 'MohamedMoussaSoli\Accounting\Budgeting', 'MohamedMoussaSoli\Accounting\Consolidation']);

arch('closing builds on the ledger and nothing else')
    ->expect('MohamedMoussaSoli\Accounting\Closing')
    ->not->toUse(['MohamedMoussaSoli\Accounting\Linking', 'MohamedMoussaSoli\Accounting\Reporting', 'MohamedMoussaSoli\Accounting\Console', 'MohamedMoussaSoli\Accounting\Finance', 'MohamedMoussaSoli\Accounting\Consolidation']);

arch('models share the table prefix')
    ->expect(['MohamedMoussaSoli\Accounting\Core\Models', 'MohamedMoussaSoli\Accounting\Ledger\Models'])
    ->toExtend(Model::class);

arch('errors can be caught together')
    ->expect('MohamedMoussaSoli\Accounting\Exceptions')
    ->toExtend(AccountingException::class);

arch('stored balances are only touched where they are kept')
    ->expect(AccountBalance::class)
    ->toOnlyBeUsedIn(['MohamedMoussaSoli\Accounting\Ledger\Balances', 'MohamedMoussaSoli\Accounting\AccountingServiceProvider']);

arch('no debugging is left behind')->expect(['dd', 'dump', 'var_dump', 'ray'])->not->toBeUsed();

it('never computes with floats', function () {
    $files = new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../../src')), '/\.php$/');
    $offenders = [];

    foreach ($files as $file) {
        $code = implode(' ', array_map(
            fn ($token) => is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) ? '' : $token[1]) : $token,
            token_get_all(file_get_contents($file->getPathname())),
        ));

        if (preg_match('/\b(float|floatval|toFloat|round|number_format|bcadd|\d+\.\d+)\b/', $code, $match) === 1) {
            $offenders[] = "{$file->getFilename()}: {$match[0]}";
        }
    }

    expect($offenders)->toBe([]);
});

it('gives every model a name that survives an enforced morph map', function () {
    foreach (glob(__DIR__.'/../../src/*/Models/*.php') ?: [] as $file) {
        $class = 'MohamedMoussaSoli\\Accounting\\'.basename(dirname($file, 2)).'\\Models\\'.basename($file, '.php');

        if (! (new ReflectionClass($class))->isAbstract()) {
            expect(Relation::getMorphedModel((new $class)->getMorphClass()))->toBe($class);
        }
    }
});

it('keeps the register of cases in step with the tests', function () {
    $register = (string) file_get_contents(__DIR__.'/../CASES.md');
    $checked = 0;

    foreach (array_slice(explode("\n## ", $register), 1) as $section) {
        preg_match('/`(.+?\.php)`/', $section, $file);
        preg_match_all('/^\| (?!الحالة).+ \| (.+?) \|$/mu', $section, $names);
        $tests = (string) file_get_contents(__DIR__."/../{$file[1]}");

        foreach ($names[1] as $name) {
            expect($tests)->toContain("it('{$name}'");
            $checked++;
        }
    }

    expect($checked)->toBeGreaterThan(60);
});
