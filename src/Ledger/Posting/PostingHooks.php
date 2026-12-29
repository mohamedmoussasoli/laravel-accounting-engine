<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Posting;

use Illuminate\Contracts\Container\Container;
use MohamedMoussaSoli\Accounting\Contracts\PostingHook;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

final class PostingHooks
{
    /** @var list<class-string<PostingHook>> */
    private array $hooks = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  class-string<PostingHook>  $hook
     */
    public function register(string $hook): void
    {
        $this->hooks[] = $hook;
    }

    public function posted(Entity $entity, JournalEntry $entry): void
    {
        foreach ($this->hooks as $hook) {
            $this->container->make($hook)->posted($entity, $entry);
        }
    }
}
