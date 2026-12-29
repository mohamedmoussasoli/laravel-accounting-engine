<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Console;

use Illuminate\Console\Command;
use MohamedMoussaSoli\Accounting\Accounting;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;

class RecurringCommand extends Command
{
    protected $signature = 'accounting:recurring
        {entity? : Code of one entity, or all of them}
        {--until= : The last day to post, as Y-m-d, instead of today}';

    protected $description = 'Post the recurring entries, deferrals, depreciation and interest that are due';

    public function handle(Accounting $accounting): int
    {
        /** @var string|null $code */
        $code = $this->argument('entity');
        /** @var string|null $until */
        $until = $this->option('until');
        $entities = $code === null ? Entity::query()->orderBy('id')->get()->all() : [$accounting->for($code)->entity];
        $failed = false;

        foreach ($entities as $entity) {
            $books = $accounting->for($entity);

            foreach (['recurring' => 'recurring entries', 'deferrals' => 'deferrals', 'fixed_assets' => 'months of depreciation', 'loans' => 'months of interest'] as $feature => $label) {
                if (! $books->features()->enabled($feature)) {
                    $this->components->info("[{$entity->code}] does not use {$label}.");

                    continue;
                }

                $run = match ($feature) {
                    'recurring' => $books->recurring()->run($until),
                    'deferrals' => $books->deferrals()->run($until),
                    'fixed_assets' => $books->assets()->depreciate($until),
                    'loans' => $books->loans()->accrue($until),
                };
                $waiting = count($run->waiting());
                $posted = count($run->entries) - $waiting;
                $this->components->info("[{$entity->code}] posted {$posted} {$label}".($waiting === 0 ? '.' : ", and {$waiting} wait to be posted."));

                foreach ($run->failures as $failure) {
                    $failed = true;
                    $this->components->error("[{$entity->code}] {$failure->source->getAttribute('name')}, {$failure->day->format('Y-m-d')}: {$failure->reason->getMessage()}");
                }
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
