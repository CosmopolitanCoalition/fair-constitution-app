<?php

namespace App\Services\Messages;

/**
 * Lane messages-across (W-0546): a transport that says more than "kept" or "not kept".
 *
 * After each deliver() the transport tells what the other node answered:
 *   kept     the other node stored it, or already had it
 *   refused  the other node will never take it (no link there, a block, an unknown address)
 *   down     the other node did not answer. The message is tried again later.
 * A transport without this interface counts true as kept and false as down.
 */
interface DeliveryAnswer
{
    public const KEPT = 'kept';

    public const REFUSED = 'refused';

    public const DOWN = 'down';

    public function lastAnswer(): string;
}
