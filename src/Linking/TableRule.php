<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Linking;

use MohamedMoussaSoli\Accounting\Contracts\PostingRule;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidPostingRule;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;

/**
 * A rule that is plain data: which amount goes to which account role, on which
 * side. It has no formulas on purpose; the document does the arithmetic.
 *
 * ['journal' => 'SAL',
 *  'debit' => ['accounts_receivable' => 'gross'],
 *  'credit' => ['sales_revenue' => 'net', 'vat_output' => 'tax']]
 */
final readonly class TableRule implements PostingRule
{
    /**
     * @param  array<string, list<string>>  $debit  amount names by account role
     * @param  array<string, list<string>>  $credit  amount names by account role
     */
    private function __construct(private array $debit, private array $credit) {}

    /**
     * @param  array<array-key, mixed>  $definition
     */
    public static function fromArray(string $event, array $definition): self
    {
        $unknown = array_diff(array_keys($definition), ['journal', 'debit', 'credit']);

        if ($unknown !== []) {
            throw self::invalid($event, 'it has unknown keys: '.implode(', ', $unknown));
        }

        if (! is_string($definition['journal'] ?? '')) {
            throw self::invalid($event, 'its journal is not a code');
        }

        return new self(self::side($event, $definition, 'debit'), self::side($event, $definition, 'credit'));
    }

    public function apply(PostingData $data, JournalBuilder $entry): void
    {
        foreach (['debit' => $this->debit, 'credit' => $this->credit] as $side => $roles) {
            foreach ($roles as $role => $names) {
                foreach ($names as $name) {
                    foreach ($data->amounts($name) as $amount) {
                        if (! $amount->money->isZero()) {
                            $entry->{$side}(
                                $role,
                                $amount->money,
                                party: $data->getParty(),
                                rate: $data->getRate(),
                                description: $amount->description,
                                dimensions: $amount->dimensions,
                                dueOn: $amount->dueOn,
                                reference: $data->getReference(),
                                context: $amount->context,
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $definition
     * @return array<string, list<string>>
     */
    private static function side(string $event, array $definition, string $side): array
    {
        $roles = $definition[$side] ?? null;

        if (! is_array($roles) || $roles === []) {
            throw self::invalid($event, "it has no {$side} side");
        }

        $lines = [];

        foreach ($roles as $role => $names) {
            $names = is_array($names) ? array_values($names) : [$names];

            if (! is_string($role) || $names === [] || array_filter($names, is_string(...)) !== $names) {
                throw self::invalid($event, "its {$side} side must map account roles to amount names");
            }

            $lines[$role] = $names;
        }

        return $lines;
    }

    private static function invalid(string $event, string $problem): InvalidPostingRule
    {
        return new InvalidPostingRule("The posting rule of [{$event}] is not usable: {$problem}.", ['event' => $event]);
    }
}
