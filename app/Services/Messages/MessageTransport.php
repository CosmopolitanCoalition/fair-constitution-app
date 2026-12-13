<?php

namespace App\Services\Messages;

use App\Models\User;

/**
 * The one way a message leaves this node for a person on another node, and the one check that
 * lets a message from another node in. DirectMessages asks here and nowhere else.
 */
interface MessageTransport
{
    /**
     * The way from this person to one of these nodes, or null when no link allows messages.
     *
     * @param  list<string>  $serverIds  the nodes that serve the other person's address
     * @return array{link_id: string, server_id: string}|null
     */
    public function route(User $from, array $serverIds): ?array;

    /** Does this person take messages from that node? */
    public function accepts(User $to, string $serverId): bool;

    /**
     * Hands one message to the other node. True when the other node kept it.
     *
     * @param  array{link_id: string, server_id: string}  $route
     * @param  array<string, mixed>  $envelope
     */
    public function deliver(array $route, array $envelope): bool;
}
