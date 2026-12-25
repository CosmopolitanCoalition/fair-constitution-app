<?php

namespace App\Jobs\Matrix;

use App\Services\Matrix\Bridges\BridgeChats;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * W-1118 - a person deletes the stored chats of an outside account from this box. The rows go first, chat by
 * chat, so a chat server that is down does not stop the deletion. Then one small job for each room takes the
 * person out of it. A second run goes on where the first one stopped.
 */
class ForgetBridgeChatsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 900;

    /** @var list<int> */
    public array $backoff = [10, 60, 600, 3600];

    public function __construct(public readonly string $userId, public readonly string $service, public readonly ?string $account = null) {}

    public function handle(BridgeChats $chats): void
    {
        $chats->forget($this->userId, $this->service, $this->account, fn (object $chat) => LeaveBridgeRoomJob::dispatch((string) $chat->room_id, (string) $chat->mxid));
    }
}
