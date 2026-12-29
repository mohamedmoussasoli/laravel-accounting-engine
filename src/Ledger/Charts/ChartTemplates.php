<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Charts;

use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidChartTemplate;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\ChartOfAccounts;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * Creates a whole chart of accounts, with its roles, from a data file.
 *
 * @phpstan-type Node array{
 *     code: string,
 *     name: array<string, string>|string,
 *     type?: string,
 *     contra?: bool,
 *     control?: bool,
 *     monetary?: bool,
 *     currency?: string,
 *     role?: string,
 *     children?: list<array<string, mixed>>,
 * }
 */
final readonly class ChartTemplates
{
    public function __construct(private ChartOfAccounts $accounts, private AccountRoles $roles) {}

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_map(
            fn (string $file): string => basename($file, '.php'),
            glob(self::folder().'/*.php') ?: [],
        );
    }

    /**
     * All or nothing, and only on an entity that has no accounts yet.
     *
     * @param  string|list<array<string, mixed>>  $template  a template name, or its content
     */
    public function apply(string|array $template): void
    {
        $nodes = is_string($template) ? $this->load($template) : $template;

        DB::transaction(function () use ($nodes): void {
            if ($this->accounts->tree() !== []) {
                throw new InvalidChartTemplate('A chart template needs an entity without accounts.');
            }

            foreach ($nodes as $node) {
                $this->create($node, null);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function create(array $node, ?Account $parent): void
    {
        if (! isset($node['code'], $node['name'])) {
            throw new InvalidChartTemplate('Every account in a chart template needs a code and a name.');
        }

        /** @var Node $node */
        $type = $parent === null ? AccountType::tryFrom($node['type'] ?? '') : $parent->type;

        if ($type === null) {
            throw new InvalidChartTemplate("Top level account [{$node['code']}] needs a valid type.", ['account' => $node['code']]);
        }

        $account = $this->accounts->create(
            code: $node['code'],
            name: $node['name'],
            type: $type,
            parent: $parent,
            normalSide: ($node['contra'] ?? false) ? $type->normalSide()->opposite() : null,
            currency: $node['currency'] ?? null,
            group: isset($node['children']),
            control: $node['control'] ?? false,
            monetary: $node['monetary'] ?? false,
        );

        if (isset($node['role'])) {
            $this->roles->assign($node['role'], $account);
        }

        foreach ($node['children'] ?? [] as $child) {
            $this->create($child, $account);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function load(string $name): array
    {
        if (! in_array($name, self::names(), true)) {
            throw new InvalidChartTemplate(
                "Unknown chart template [{$name}]. Available: ".implode(', ', self::names()).'.',
                ['template' => $name],
            );
        }

        return require self::folder()."/{$name}.php";
    }

    private static function folder(): string
    {
        return dirname(__DIR__, 3).'/resources/charts';
    }
}
