<?php

namespace App\Jobs\Sites;

use App\Services\Sites\SiteEdgeCache;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * W-1053: after a publish, asks the edge cache of the owner to drop its copies of the pages of
 * one site. The work is one bounded list of addresses. A second run sends the same list again,
 * which is safe.
 */
class PurgeSiteEdge implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $timeout = 300;

    public function __construct(public readonly string $siteId) {}

    public function handle(SiteEdgeCache $edge): void
    {
        $edge->purge($this->siteId);
    }
}
