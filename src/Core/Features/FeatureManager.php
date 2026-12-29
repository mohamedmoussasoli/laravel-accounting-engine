<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Features;

use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Models\FeatureSetting;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDependency;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureInUse;

/**
 * The features of one entity. Its own setting wins over the config, which wins
 * over the feature's default.
 */
final readonly class FeatureManager
{
    public function __construct(private Entity $entity, private FeatureRegistry $registry, private AuditLog $audit) {}

    /**
     * A feature whose requirements are off is off, whatever its own setting.
     */
    public function enabled(string $key): bool
    {
        return $this->isEnabled($key, $this->settings());
    }

    public function ensure(string $key): void
    {
        if (! $this->enabled($key)) {
            throw new FeatureDisabled(
                "Feature [{$key}] is disabled for entity [{$this->entity->code}].",
                ['feature' => $key, 'entity' => $this->entity->code],
            );
        }
    }

    public function enable(string $key): void
    {
        $feature = $this->registry->get($key);
        $settings = $this->settings();

        foreach ($feature->requires as $requirement) {
            if (! $this->isMet($requirement, $settings)) {
                $needed = implode(' or ', (array) $requirement);

                throw new FeatureDependency(
                    "Feature [{$key}] needs [{$needed}] to be enabled first.",
                    ['feature' => $key, 'requires' => $needed],
                );
            }
        }

        $this->store($key, true);
    }

    /**
     * Stops new operations only. Existing data stays readable.
     */
    public function disable(string $key): void
    {
        $feature = $this->registry->get($key);
        $settings = $this->settings();
        $after = [$key => false] + $settings;

        foreach ($this->registry->all() as $other) {
            if ($other->key !== $key && $this->isEnabled($other->key, $settings) && ! $this->isEnabled($other->key, $after)) {
                throw new FeatureDependency(
                    "Feature [{$key}] is required by [{$other->key}].",
                    ['feature' => $key, 'required_by' => $other->key],
                );
            }
        }

        $reason = $this->isEnabled($key, $settings) && $feature->blocker !== null ? ($feature->blocker)($this->entity) : null;

        if ($reason !== null) {
            throw new FeatureInUse("Feature [{$key}] cannot be disabled: {$reason}", ['feature' => $key, 'reason' => $reason]);
        }

        $this->store($key, false);
    }

    /**
     * @return array<string, bool>
     */
    public function all(): array
    {
        $settings = $this->settings();

        return array_map(fn (Feature $feature): bool => $this->isEnabled($feature->key, $settings), $this->registry->all());
    }

    /**
     * @return array<string, bool>
     */
    private function settings(): array
    {
        /** @var array<string, bool> $overrides */
        $overrides = FeatureSetting::query()->where('entity_id', $this->entity->id)->pluck('enabled', 'feature')->all();

        return $overrides + config('accounting.features');
    }

    /**
     * @param  array<string, bool>  $settings
     */
    private function isEnabled(string $key, array $settings): bool
    {
        $feature = $this->registry->get($key);

        if (! ($settings[$key] ?? $feature->enabledByDefault)) {
            return false;
        }

        foreach ($feature->requires as $requirement) {
            if (! $this->isMet($requirement, $settings)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  string|list<string>  $requirement
     * @param  array<string, bool>  $settings
     */
    private function isMet(string|array $requirement, array $settings): bool
    {
        foreach ((array) $requirement as $key) {
            if ($this->isEnabled($key, $settings)) {
                return true;
            }
        }

        return false;
    }

    private function store(string $key, bool $enabled): void
    {
        DB::transaction(function () use ($key, $enabled): void {
            $setting = FeatureSetting::query()->updateOrCreate(
                ['entity_id' => $this->entity->id, 'feature' => $key],
                ['enabled' => $enabled],
            );

            $this->audit->record($this->entity->id, $enabled ? 'feature.enabled' : 'feature.disabled', $setting, ['feature' => $key]);
        });
    }
}
