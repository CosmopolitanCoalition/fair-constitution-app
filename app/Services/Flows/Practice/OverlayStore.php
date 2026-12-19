<?php

namespace App\Services\Flows\Practice;

use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\Store;

/**
 * Lane GF2: a cache store for a rehearsal. Reads fall through to the real store; every write,
 * increment and forget lands in this process only and is gone when the rehearsal ends. So a
 * rehearsed act reads the cache as it is and leaves the real cache as it was.
 */
final class OverlayStore extends ArrayStore
{
    /** @var array<string, true> keys forgotten in the rehearsal */
    private array $gone = [];

    private bool $flushed = false;

    public function __construct(private readonly Store $under)
    {
        parent::__construct(false);
    }

    public function get($key)
    {
        if (array_key_exists($key, $this->storage)) {
            return parent::get($key);
        }
        if ($this->flushed || isset($this->gone[$key])) {
            return null;
        }
        try {
            return $this->under->get($key);
        } catch (\Throwable) {
            return null;
        }
    }

    public function put($key, $value, $seconds)
    {
        unset($this->gone[$key]);

        return parent::put($key, $value, $seconds);
    }

    public function increment($key, $value = 1)
    {
        $n = ((int) ($this->get($key) ?? 0)) + $value;
        $this->forever($key, $n);

        return $n;
    }

    public function forget($key)
    {
        $this->gone[$key] = true;
        parent::forget($key);

        return true;
    }

    public function flush()
    {
        $this->flushed = true;
        $this->gone = [];

        return parent::flush();
    }
}
