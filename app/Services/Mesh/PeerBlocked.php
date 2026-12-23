<?php

namespace App\Services\Mesh;

use RuntimeException;

/**
 * Lane node-block-receipts (W-0691) - this node does not send a message to a node it blocked.
 * FederationClient throws this before it signs or sends anything. Every queue that owes the
 * node a message keeps the message owed, as it does when the node cannot be reached.
 */
class PeerBlocked extends RuntimeException
{
    public function __construct(public readonly string $serverId)
    {
        parent::__construct(__('This node blocked the other node. Nothing is sent to it.'));
    }
}
