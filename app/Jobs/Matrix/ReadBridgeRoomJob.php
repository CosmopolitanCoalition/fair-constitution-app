<?php

namespace App\Jobs\Matrix;

use App\Services\Matrix\Bridges\BridgeIntake;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * W-1118 - reads one bridged room from the chat server into the chats of its person (BridgeIntake::readRoom).
 * Asked when a bridge makes a new chat, and when an event of a chat could not be stored. Each event is
 * stored once, so a second reading changes nothing.
 */
class ReadBridgeRoomJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 6;

    public int $timeout = 300;

    /** @var list<int> */
    public array $backoff = [5, 30, 120, 600, 3600];

    public function __construct(public readonly string $room, public readonly string $mxid) {}

    /** One waiting job for a room and its person. The mark goes away when the job begins, so a later event asks again. */
    public static function request(string $room, string $mxid): void
    {
        if (Cache::add(self::mark($room, $mxid), true, 600)) {
            self::dispatch($room, $mxid);
        }
    }

    public function handle(BridgeIntake $intake): void
    {
        Cache::forget(self::mark($this->room, $this->mxid));
        $intake->readRoom($this->room, $this->mxid);
    }

    private static function mark(string $room, string $mxid): string
    {
        return 'bridge:read:'.hash('sha256', $room."\n".$mxid);
    }
}
