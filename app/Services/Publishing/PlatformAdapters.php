<?php

namespace App\Services\Publishing;

/**
 * Lane post-queue (W-0642). The adapter of each platform.
 *
 * The adapters come from config/outside_posts.php ("adapters": platform key => class). A test adds a
 * fake with with(), and binds this object in the container:
 *   $this->app->instance(PlatformAdapters::class, (new PlatformAdapters)->with(new FakePlatformAdapter('x')));
 */
class PlatformAdapters
{
    /** @var array<string, PlatformAdapter> adapters added at run time, by platform */
    private array $added = [];

    /** Adds an adapter for its platform. It wins over the line in the config file. */
    public function with(PlatformAdapter $adapter): static
    {
        $this->added[$adapter->name()] = $adapter;

        return $this;
    }

    /** The adapter of one platform, or null when this node has no sender for it. */
    public function for(string $platform): ?PlatformAdapter
    {
        if (isset($this->added[$platform])) {
            return $this->added[$platform];
        }
        $map = (array) config('outside_posts.adapters', []);
        $class = $map[$platform] ?? null;
        if (! is_string($class) || ! class_exists($class)) {
            return null;
        }
        $adapter = app($class);

        return $adapter instanceof PlatformAdapter && $adapter->name() === $platform ? $adapter : null;
    }

    public function has(string $platform): bool
    {
        return $this->for($platform) !== null;
    }
}
