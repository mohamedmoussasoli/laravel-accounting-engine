<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger;

use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Exceptions\UnsupportedDatabase;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Ledger\Models\LineDimension;

/**
 * The models refuse to change posted entries, but raw SQL goes around them.
 * These triggers do not let it.
 */
final class LedgerTriggers
{
    private const string MESSAGE = 'Posted accounting entries cannot change';

    private const string PREFIX = 'accounting_guard';

    public function create(): void
    {
        $this->drop();

        foreach ($this->guards() as $name => [$table, $event, $condition]) {
            foreach ($this->statements(self::PREFIX."_{$name}", $table, $event, $condition) as $statement) {
                DB::unprepared($statement);
            }
        }
    }

    public function drop(): void
    {
        foreach ($this->guards() as $name => [$table]) {
            $trigger = self::PREFIX."_{$name}";

            if ($this->driver() === 'pgsql') {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger} ON {$table}");
                DB::unprepared("DROP FUNCTION IF EXISTS {$trigger}()");
            } else {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
        }
    }

    /**
     * @return array<string, array{string, string, string}> table, event and when to refuse it, by name
     */
    private function guards(): array
    {
        $grammar = DB::getQueryGrammar();
        $entries = $grammar->wrapTable((new JournalEntry)->getTable());
        $lines = $grammar->wrapTable((new JournalLine)->getTable());
        $posted = fn (string $row): string => "EXISTS (SELECT 1 FROM {$entries} WHERE id = {$row}.entry_id AND status = 'posted')";

        $shares = $grammar->wrapTable((new LineDimension)->getTable());
        $postedLine = fn (string $row): string => "EXISTS (SELECT 1 FROM {$lines} INNER JOIN {$entries} ON {$entries}.id = {$lines}.entry_id WHERE {$lines}.id = {$row}.line_id AND {$entries}.status = 'posted')";

        return [
            'entry_update' => [$entries, 'UPDATE', "OLD.status = 'posted'"],
            'entry_delete' => [$entries, 'DELETE', "OLD.status = 'posted'"],
            'line_insert' => [$lines, 'INSERT', $posted('NEW')],
            'line_update' => [$lines, 'UPDATE', "{$posted('OLD')} OR {$posted('NEW')}"],
            'line_delete' => [$lines, 'DELETE', $posted('OLD')],
            'share_insert' => [$shares, 'INSERT', $postedLine('NEW')],
            'share_update' => [$shares, 'UPDATE', "{$postedLine('OLD')} OR {$postedLine('NEW')}"],
            'share_delete' => [$shares, 'DELETE', $postedLine('OLD')],
        ];
    }

    /**
     * @return list<string>
     */
    private function statements(string $trigger, string $table, string $event, string $condition): array
    {
        $message = self::MESSAGE;

        return match ($this->driver()) {
            'sqlite' => [
                "CREATE TRIGGER {$trigger} BEFORE {$event} ON {$table} WHEN {$condition} BEGIN SELECT RAISE(ABORT, '{$message}'); END",
            ],
            'pgsql' => [
                "CREATE FUNCTION {$trigger}() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN "
                    ."IF {$condition} THEN RAISE EXCEPTION '{$message}'; END IF; "
                    .($event === 'DELETE' ? 'RETURN OLD;' : 'RETURN NEW;').' END $$',
                "CREATE TRIGGER {$trigger} BEFORE {$event} ON {$table} FOR EACH ROW EXECUTE FUNCTION {$trigger}()",
            ],
            default => [
                "CREATE TRIGGER {$trigger} BEFORE {$event} ON {$table} FOR EACH ROW "
                    ."BEGIN IF {$condition} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'; END IF; END",
            ],
        };
    }

    private function driver(): string
    {
        $driver = DB::getDriverName();

        return in_array($driver, ['sqlite', 'pgsql', 'mysql', 'mariadb'], true)
            ? $driver
            : throw new UnsupportedDatabase("Triggers are not available for [{$driver}].", ['driver' => $driver]);
    }
}
