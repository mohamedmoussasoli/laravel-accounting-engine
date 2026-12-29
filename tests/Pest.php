<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Models\Period;
use MohamedMoussaSoli\Accounting\Tests\TestCase;
use Symfony\Component\Process\Process;

pest()->extend(TestCase::class)->in('Feature', 'Unit');

function egp(string $amount): Money
{
    return Money::of($amount, 'EGP');
}

function usd(string $amount): Money
{
    return Money::of($amount, 'USD');
}

function setPeriodStatus(Period $period, string $status): void
{
    DB::table('acc_periods')->where('id', $period->id)->update(['status' => $status]);
}

/**
 * Starts every task at the same moment and collects what each process printed.
 *
 * @param  list<string>  $tasks
 * @param  list<string>  $entities  taken in turn
 * @return list<string>
 */
function race(array $tasks, int $attempts, array $entities = ['ACME']): array
{
    $startsAt = microtime(true) + 1.0;
    $processes = array_map(fn (string $task, int $index) => new Process(
        [PHP_BINARY, __DIR__.'/Concurrency/worker.php', $task, (string) $attempts, (string) $startsAt, $entities[$index % count($entities)]],
        timeout: 50,
    ), $tasks, array_keys($tasks));

    foreach ($processes as $process) {
        $process->start();
    }

    $lines = [];

    foreach ($processes as $process) {
        $process->wait();
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
        array_push($lines, ...array_filter(explode("\n", $process->getOutput())));
    }

    return $lines;
}
