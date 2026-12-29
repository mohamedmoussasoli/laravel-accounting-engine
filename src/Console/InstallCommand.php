<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Accounting;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Exceptions\AccountingException;
use MohamedMoussaSoli\Accounting\Ledger\Charts\ChartTemplates;

class InstallCommand extends Command
{
    protected $signature = 'accounting:install
        {--entity= : Code of the first entity}
        {--name= : Its name}
        {--currency= : Its base currency, such as EGP}
        {--fiscal-start= : First day of its fiscal year, as Y-m-d}
        {--chart= : Chart of accounts template, or none}
        {--skip-migrations : Do not run the migrations}';

    protected $description = 'Publish the config, run the migrations and set up the first entity';

    public function handle(Accounting $accounting): int
    {
        $this->callSilently('vendor:publish', ['--tag' => 'accounting-config']);

        if (! $this->option('skip-migrations') && $this->call('migrate') !== self::SUCCESS) {
            return self::FAILURE;
        }

        $code = $this->value('entity', 'Code of the first entity (empty to skip)');

        if ($code === null) {
            $this->components->info('Installed without an entity.');

            return self::SUCCESS;
        }

        if (Entity::query()->where('code', $code)->exists()) {
            $this->components->info("Entity [{$code}] already exists, nothing to do.");

            return self::SUCCESS;
        }

        $currency = $this->value('currency', 'Base currency', 'EGP');
        $fiscalStart = $this->value('fiscal-start', 'First day of the fiscal year', now()->format('Y').'-01-01');
        $name = $this->value('name', 'Name', $code) ?? $code;
        $chart = $this->value('chart', 'Chart of accounts: none, '.implode(', ', ChartTemplates::names()), 'general');

        if ($currency === null || $fiscalStart === null || $chart === null) {
            $this->components->error('Creating an entity needs --currency, --fiscal-start and --chart.');

            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($accounting, $code, $name, $currency, $fiscalStart, $chart): void {
                $entity = $accounting->createEntity($code, $name, $currency);
                $entity->periods()->createYear($fiscalStart);

                if ($chart !== 'none') {
                    $entity->applyChart($chart);
                }
            });
        } catch (AccountingException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Entity [{$code}] is ready.");

        return self::SUCCESS;
    }

    /**
     * Never guesses when nobody is there to answer.
     */
    private function value(string $option, string $question, ?string $default = null): ?string
    {
        $value = $this->option($option);

        if ($value === null && $this->input->isInteractive()) {
            $value = $this->components->ask($question, $default);
        }

        return $value === null || $value === '' ? null : (string) $value;
    }
}
