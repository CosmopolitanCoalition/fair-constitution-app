<?php

namespace App\Jobs\Node;

use App\Services\Node\AddressNotice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * W-0613 - after the outside address of this node changes, tells every trusted peer where this
 * node answers now. It runs on the queue, so the reach page does not wait for slow peers.
 * A peer that does not answer reads the new address the next time it reads this node's document.
 */
class TellPeersNewAddressJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** Asks for the notice when the address of this box is no longer the one it had. A failure here never undoes a saved address. */
    public static function ifMoved(?string $before): void
    {
        try {
            if (\App\Services\Node\SelfAddress::url() !== $before) {
                self::dispatch();
            }
        } catch (\Throwable) {
            // The peers read the new address the next time they read this node's document.
        }
    }

    public function handle(AddressNotice $notice): void
    {
        $notice->tellPeers();
    }
}
