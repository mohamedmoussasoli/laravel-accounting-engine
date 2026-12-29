<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Features;

use MohamedMoussaSoli\Accounting\Exceptions\InvalidFeature;
use MohamedMoussaSoli\Accounting\Exceptions\UnknownFeature;

final class FeatureRegistry
{
    /** @var array<string, Feature> */
    private array $features = [];

    /**
     * Requirements must be registered first, which also rules out cycles.
     */
    public function register(Feature $feature): void
    {
        if (isset($this->features[$feature->key])) {
            throw new InvalidFeature("Feature [{$feature->key}] is already registered.", ['feature' => $feature->key]);
        }

        foreach ($feature->requires as $requirement) {
            foreach ((array) $requirement as $key) {
                $this->get($key);
            }
        }

        $this->features[$feature->key] = $feature;
    }

    public function get(string $key): Feature
    {
        return $this->features[$key] ?? throw new UnknownFeature("Unknown feature [{$key}].", ['feature' => $key]);
    }

    /**
     * @return array<string, Feature>
     */
    public function all(): array
    {
        return $this->features;
    }
}
