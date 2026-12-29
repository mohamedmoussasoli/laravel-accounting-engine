<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Console;

use Illuminate\Console\Command;
use MohamedMoussaSoli\Accounting\Exceptions\UnsupportedDatabase;
use MohamedMoussaSoli\Accounting\Ledger\LedgerTriggers;

class ProtectCommand extends Command
{
    protected $signature = 'accounting:protect {--drop : Remove the triggers}';

    protected $description = 'Add database triggers that refuse any change to posted entries, even through raw SQL';

    public function handle(LedgerTriggers $triggers): int
    {
        try {
            $this->option('drop') ? $triggers->drop() : $triggers->create();
        } catch (UnsupportedDatabase $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info($this->option('drop') ? 'Posted entries are no longer protected by triggers.' : 'Posted entries are protected by triggers.');

        return self::SUCCESS;
    }
}
