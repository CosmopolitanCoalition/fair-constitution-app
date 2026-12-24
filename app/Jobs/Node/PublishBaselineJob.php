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

    public function __construct(public readonly string $token)
    {
        $this->onConnection('redis-long');
        $this->onQueue('long-running');
    }

    public function handle(MapBundleShare $share): void
    {
        $share->run($this->token);
    }

    public function failed(?\Throwable $e): void
    {
        app(MapBundleShare::class)->failed($this->token);
    }
}
