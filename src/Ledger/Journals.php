<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger;

use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidJournal;
use MohamedMoussaSoli\Accounting\Exceptions\JournalNotFound;
use MohamedMoussaSoli\Accounting\Ledger\Models\Journal;

/**
 * The journals of one entity.
 */
final readonly class Journals
{
    public function __construct(private Entity $entity, private Sequences $sequences, private AuditLog $audit) {}

    /**
     * @param  array<string, string>|string  $name
     */
    public function create(string $code, array|string $name): Journal
    {
        if (preg_match('/^[A-Z0-9]{1,20}$/D', $code) !== 1) {
            throw new InvalidJournal("[{$code}] is not a valid journal code. Use capital letters and digits.", ['journal' => $code]);
        }

        return DB::transaction(function () use ($code, $name): Journal {
            $this->sequences->lockLedger($this->entity);

            if ($this->find($code) !== null) {
                throw new InvalidJournal("Journal code [{$code}] is already used.", ['journal' => $code]);
            }

            $journal = Journal::query()->create(['entity_id' => $this->entity->id, 'code' => $code, 'name' => $name]);
            $this->audit->record($this->entity->id, 'journal.created', $journal, ['code' => $code]);

            return $journal;
        });
    }

    public function find(string $code): ?Journal
    {
        return Journal::query()->where('entity_id', $this->entity->id)->where('code', $code)->first();
    }

    public function get(string $code): Journal
    {
        return $this->find($code) ?? throw new JournalNotFound(
            "Entity [{$this->entity->code}] has no journal [{$code}].",
            ['entity' => $this->entity->code, 'journal' => $code],
        );
    }
}
