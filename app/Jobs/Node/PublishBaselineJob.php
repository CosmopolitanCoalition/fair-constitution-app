<?php

namespace App\Jobs\Node;

use App\Services\Node\MapBundleShare;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** W-0779 - checks the map data and communities files before this box offers them (MapBundleShare). */
class PublishBaselineJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** One try. The page shows a check that failed, and the owner starts it again. */
    public int $tries = 1;

    /** The check reads every byte of the files once. The size of the files and the disk decide the time. */
    public int $timeout = 0;

    /** @param  string  $start  the id of the start that asked for this check. It opens nothing. */
    public function __construct(public readonly string $start)
    {
        $this->onConnection('redis-long');
        $this->onQueue('long-running');
    }

    public function handle(MapBundleShare $share): void
    {
        $share->run($this->start);
    }

    public function failed(?\Throwable $e): void
    {
        app(MapBundleShare::class)->failed($this->start);
    }
}
