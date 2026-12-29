<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Exceptions\InvalidPosting;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidPostingRule;
use MohamedMoussaSoli\Accounting\Exceptions\PostingRuleNotFound;
use MohamedMoussaSoli\Accounting\Facades\Accounting;
use MohamedMoussaSoli\Accounting\Linking\PostingRules;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\WorkOrder;

beforeEach(function () {
    $this->books = Books::open();
    $this->record = function (string $event, array $amounts) {
        $order = WorkOrder::query()->create(['amounts' => [$event => $amounts], 'days' => [$event => '2027-01-10']]);
        $entry = $this->books->record($order, $event)->load('lines.account');

        return $entry->lines->map(fn ($line) => "{$line->account->code} ".($line->base_debit > 0 ? $line->base_debit : -$line->base_credit))->all();
    };
});

it('posts every event of a template', function (string $template, string $event, array $amounts, array $lines) {
    $this->books->rules()->apply($template);

    expect(($this->record)($event, $amounts))->toBe($lines);
})->with([
    ['inventory', 'inventory.received', ['cost' => '10'], ['1301 1000', '2160 -1000']],
    ['inventory', 'inventory.returned', ['cost' => '10'], ['2160 1000', '1301 -1000']],
    ['inventory', 'inventory.delivered', ['cost' => '10'], ['5101 1000', '1301 -1000']],
    ['inventory', 'inventory.taken_back', ['cost' => '10'], ['1301 1000', '5101 -1000']],
    ['inventory', 'inventory.counted', ['surplus' => '3', 'shortage' => '5'], ['1301 300', '5130 500', '5130 -300', '1301 -500']],
    ['inventory', 'inventory.counted', ['surplus' => '0', 'shortage' => '5'], ['5130 500', '1301 -500']],
    ['inventory', 'inventory.written_off', ['cost' => '10'], ['5130 1000', '1301 -1000']],
    ['factory', 'factory.materials_received', ['materials' => '10', 'supplies' => '2'], ['1310 1000', '1340 200', '2160 -1000', '2160 -200']],
    ['factory', 'factory.materials_issued', ['materials' => '10', 'supplies' => '2'], ['1320 1000', '1320 200', '1310 -1000', '1340 -200']],
    ['factory', 'factory.materials_returned', ['materials' => '10', 'supplies' => '0'], ['1310 1000', '1320 -1000']],
    ['factory', 'factory.costs_absorbed', ['labour' => '4', 'overhead' => '1'], ['1320 400', '1320 100', '5120 -400', '5120 -100']],
    ['factory', 'factory.completed', ['cost' => '10'], ['1330 1000', '1320 -1000']],
    ['factory', 'factory.scrapped', ['cost' => '10'], ['5110 1000', '1320 -1000']],
    ['factory', 'factory.order_closed', ['unfavourable' => '3', 'favourable' => '0'], ['5110 300', '1320 -300']],
    ['factory', 'factory.order_closed', ['unfavourable' => '0', 'favourable' => '3'], ['1320 300', '5110 -300']],
    ['factory', 'factory.delivered', ['cost' => '10'], ['5101 1000', '1330 -1000']],
    ['factory', 'factory.taken_back', ['cost' => '10'], ['1330 1000', '5101 -1000']],
    ['payroll', 'payroll.accrued', ['administration' => '60', 'production' => '40', 'employer_insurance' => '18', 'net' => '80', 'tax' => '9', 'employee_insurance' => '11'],
        ['5201 6000', '5120 4000', '5202 1800', '2140 -8000', '2220 -900', '2230 -1100', '2230 -1800']],
    ['payroll', 'payroll.paid', ['net' => '80'], ['2140 8000', '1110 -8000']],
    ['payroll', 'payroll.remitted', ['tax' => '9', 'insurance' => '29'], ['2220 900', '2230 2900', '1110 -900', '1110 -2900']],
]);

it('covers every event there is', function () {
    // Each one has a case above, so that a new event cannot be forgotten.
    $cases = (string) file_get_contents(__FILE__);

    foreach (PostingRules::templates() as $template) {
        foreach ($this->books->rules()->apply($template) as $event) {
            expect($event)->toStartWith("{$template}.")->and($cases)->toContain("['{$template}', '{$event}'");
        }
    }

    expect(PostingRules::templates())->toBe(['factory', 'inventory', 'payroll']);
});

it('fits both charts', function () {
    $egypt = Accounting::createEntity('EGY', 'Egypt', 'EGP');
    $egypt->applyChart('egypt');

    foreach (glob(__DIR__.'/../../resources/rules/*.php') as $file) {
        foreach (require $file as $rule) {
            foreach ([...array_keys($rule['debit']), ...array_keys($rule['credit'])] as $role) {
                expect($egypt->roles()->resolve($role)->is_control)->toBeFalse()->and($this->books->roles()->resolve($role)->is_group)->toBeFalse();
            }
        }
    }
});

it('leaves rules alone that are there already', function () {
    config(['accounting.rules' => ['factory.scrapped' => ['debit' => ['general_expense' => 'cost'], 'credit' => ['work_in_progress' => 'cost']]]]);
    $this->books->rules()->define('factory.completed', ['debit' => ['inventory' => 'cost'], 'credit' => ['work_in_progress' => 'cost']]);

    expect($this->books->rules()->apply('factory'))->toHaveCount(7)->not->toContain('factory.scrapped')->not->toContain('factory.completed')
        ->and($this->books->rules()->apply('factory'))->toBe([])
        ->and(($this->record)('factory.completed', ['cost' => '1']))->toBe(['1301 100', '1320 -100'])
        ->and(($this->record)('factory.scrapped', ['cost' => '1']))->toBe(['5250 100', '1320 -100']);
});

it('asks for every amount, and knows no other template', function () {
    expect(fn () => ($this->record)('inventory.received', ['cost' => '1']))->toThrow(PostingRuleNotFound::class)
        ->and(fn () => $this->books->rules()->apply('../charts/general'))->toThrow(InvalidPostingRule::class, 'Unknown rule template [../charts/general]. Available: factory, inventory, payroll.');

    $this->books->rules()->apply('inventory');
    expect(fn () => ($this->record)('inventory.counted', ['surplus' => '1']))->toThrow(InvalidPosting::class, 'needs the amount [shortage]');
});
