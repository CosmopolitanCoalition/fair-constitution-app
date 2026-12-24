<?php

namespace App\Jobs\Node;

use App\Services\Node\MapFilesKeeper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** W-0793 - asks the known sources for the missing map files, off the request and off the scheduler. */
class KeepMapFilesJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 0;

    /** A look that died does not block the next one for longer than this, in seconds. */
    public int $uniqueFor = 900;

    public function __construct()
    {
        $this->onConnection('redis-long');
        $this->onQueue('long-running');
    }

    public function handle(MapFilesKeeper $keeper): void
    {
        $keeper->look();
    }
}
