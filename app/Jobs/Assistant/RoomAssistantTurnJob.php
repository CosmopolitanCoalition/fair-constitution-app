<?php

namespace App\Jobs\Assistant;

use App\Services\Assistant\Rooms\RoomTurns;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * W-1113, lane 4 - one answer of an assistant in a private room. The job holds the id of the filed
 * request and no word of the room. A model can take longer than the ordinary workers wait, so it runs
 * on the long-running queue. RoomTurns takes a request once, so a job that starts twice answers once.
 */
class RoomAssistantTurnJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 0;

    public function __construct(public readonly string $turnId)
    {
        $this->onQueue('long-running');
    }

    public function handle(RoomTurns $turns): void
    {
        $turns->answer($this->turnId);
    }

    /** A job that broke leaves its request closed, never open. */
    public function failed(?\Throwable $e): void
    {
        app(RoomTurns::class)->close($this->turnId, 'failed');
    }
}
