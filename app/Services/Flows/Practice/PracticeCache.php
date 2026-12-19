<?php

namespace App\Services\Flows\Practice;

use Illuminate\Cache\CacheManager;
use Illuminate\Cache\Repository;

/** Lane GF2: the cache manager of a rehearsal: every store is an OverlayStore over the real one. */
final class PracticeCache extends CacheManager
{
    /** @var array<string, Repository> */
    private array $overlays = [];

    public function __construct($app, private readonly CacheManager $real)
    {
        parent::__construct($app);
    }

    public function store($name = null)
    {
        $name ??= $this->real->getDefaultDriver();

        return $this->overlays[$name] ??= new Repository(new OverlayStore($this->real->store($name)->getStore()));
    }

    public function driver($driver = null)
    {
        return $this->store($driver);
    }

    public function memo($driver = null)
    {
        return $this->store($driver);
    }
}
