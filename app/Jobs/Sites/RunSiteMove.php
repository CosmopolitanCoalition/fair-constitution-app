<?php

namespace App\Jobs\Sites;

use App\Services\Sites\Move\SiteMoves;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * W-1037: packs or unpacks a moved site. One run works for sites.run_seconds, then the next run is
 * queued and goes on from the next item, so a site of any size moves and a stopped box loses one item.
 */
class RunSiteMove implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 3600;

    public function __construct(public readonly string $moveId)
    {
        $this->onQueue('long-running');
    }

    public function handle(SiteMoves $moves): void
    {
        $lock = Cache::lock('site-move:'.$this->moveId, $this->timeout);
        if (! $lock->get()) {
            return;
        }
        try {
            $again = $moves->work($this->moveId, (int) config('sites.run_seconds', 300));
        } finally {
            $lock->release();
        }
        if ($again) {
            self::dispatch($this->moveId);
        }
    }
}
