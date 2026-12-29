<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Console;

use Illuminate\Console\Command;
use MohamedMoussaSoli\Accounting\Accounting;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;

class VerifyCommand extends Command
{
    protected $signature = 'accounting:verify
        {entity? : Code of one entity, or all of them}
        {--rebuild : Rewrite the stored balances from the journal lines first}';

    protected $description = 'Check that every entry balances and that stored balances match the journal lines';

    public function handle(Accounting $accounting): int
    {
        /** @var string|null $code */
        $code = $this->argument('entity');
        $entities = $code === null ? Entity::query()->orderBy('id')->get()->all() : [$accounting->for($code)->entity];
        $failed = false;

        foreach ($entities as $entity) {
            $verifier = $accounting->for($entity)->verifier();

            if ($this->option('rebuild')) {
                $verifier->rebuildBalances();
            }

            $problems = $verifier->problems();
            $failed = $failed || $problems !== [];

            $problems === []
                ? $this->components->info("[{$entity->code}] is correct.")
                : $this->components->error("[{$entity->code}] has ".count($problems).' problems.');

            $this->components->bulletList($problems);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
