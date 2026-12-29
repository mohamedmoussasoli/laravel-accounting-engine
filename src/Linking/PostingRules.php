<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Linking;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Contracts\PostingRule;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidPostingRule;
use MohamedMoussaSoli\Accounting\Exceptions\PostingRuleNotFound;

/**
 * How events become entries. An entity's own rule wins over the config, which
 * is shared by all.
 */
final readonly class PostingRules
{
    public function __construct(private Entity $entity, private AuditLog $audit, private Container $container) {}

    /**
     * @param  array<string, mixed>  $definition  see TableRule
     */
    public function define(string $event, array $definition): void
    {
        $this->assertEvent($event);
        TableRule::fromArray($event, $definition);

        DB::transaction(function () use ($event, $definition): void {
            $rule = PostingRuleRecord::query()->updateOrCreate(
                ['entity_id' => $this->entity->id, 'event' => $event],
                ['definition' => $definition],
            );

            $this->audit->record($this->entity->id, 'posting_rule.defined', $rule, ['event' => $event, 'definition' => $definition]);
        });
    }

    /**
     * The ready-made rules: inventory, factory and payroll. Their files in
     * resources/rules say which amounts each event needs.
     *
     * @return list<string>
     */
    public static function templates(): array
    {
        return array_map(fn (string $file): string => basename($file, '.php'), glob(self::folder().'/*.php') ?: []);
    }

    /**
     * Defines the rules of a template. An event that has a rule already, of
     * this entity or in the config, keeps it.
     *
     * @return list<string> the events that got a rule
     */
    public function apply(string $template): array
    {
        if (! in_array($template, self::templates(), true)) {
            throw new InvalidPostingRule("Unknown rule template [{$template}]. Available: ".implode(', ', self::templates()).'.', ['template' => $template]);
        }

        /** @var array<string, array<string, mixed>> $rules */
        $rules = require self::folder()."/{$template}.php";

        return DB::transaction(function () use ($rules): array {
            $new = array_filter($rules, fn (string $event): bool => $this->stored($event) === null && ! isset(config('accounting.rules')[$event]), ARRAY_FILTER_USE_KEY);

            foreach ($new as $event => $definition) {
                $this->define($event, $definition);
            }

            return array_keys($new);
        });
    }

    /**
     * Goes back to the rule in the config, if there is one.
     */
    public function forget(string $event): void
    {
        DB::transaction(function () use ($event): void {
            $rule = $this->stored($event);

            if ($rule !== null) {
                $rule->delete();
                $this->audit->record($this->entity->id, 'posting_rule.removed', $rule, ['event' => $event]);
            }
        });
    }

    /**
     * @return array{PostingRule, string|null} the rule and the journal it posts to
     */
    public function resolve(string $event): array
    {
        $definition = $this->stored($event)->definition ?? config('accounting.rules')[$event] ?? throw new PostingRuleNotFound(
            "There is no posting rule for [{$event}].",
            ['entity' => $this->entity->code, 'event' => $event],
        );

        if (is_array($definition)) {
            return [TableRule::fromArray($event, $definition), $definition['journal'] ?? null];
        }

        $rule = is_string($definition) && class_exists($definition) ? $this->container->make($definition) : null;

        if (! $rule instanceof PostingRule) {
            throw new InvalidPostingRule("The posting rule of [{$event}] must be an array or a class that implements PostingRule.", ['event' => $event]);
        }

        return [$rule, null];
    }

    private static function folder(): string
    {
        return dirname(__DIR__, 2).'/resources/rules';
    }

    private function stored(string $event): ?PostingRuleRecord
    {
        return PostingRuleRecord::query()->where('entity_id', $this->entity->id)->where('event', $event)->first();
    }

    private function assertEvent(string $event): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9_.-]{0,99}$/D', $event) !== 1) {
            throw new InvalidPostingRule("[{$event}] is not a valid event name.", ['event' => $event]);
        }
    }
}
