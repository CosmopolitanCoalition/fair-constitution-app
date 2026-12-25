<?php

namespace App\Jobs\Matrix;

use App\Services\Matrix\Bridges\BridgeRoomClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * W-1118 - after the stored chat is deleted: the person goes out of its room on the chat server. When nobody
 * else of this box has a chat in that room, the room is deleted there too, if the box has the key for it.
 */
class LeaveBridgeRoomJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 8;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [5, 30, 120, 600, 3600, 21600, 86400];

    public function __construct(public readonly string $room, public readonly string $mxid) {}

    public function handle(BridgeRoomClient $client): void
    {
        $rows = DB::table('bridge_chats')->where('room_id', $this->room);
        if ((clone $rows)->where('mxid', $this->mxid)->exists()) {
            return; // the person linked the account again, and the chat came back
        }
        $client->leave($this->room, $this->mxid);
        if (! $rows->exists()) {
            $client->purge($this->room);
        }
    }
}
