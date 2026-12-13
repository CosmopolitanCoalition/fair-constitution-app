<?php

namespace App\Services\Replication;

/**
 * The one way a replication message leaves this box (W-0505).
 *
 * The owner's side sends every message through here: put, prove, fetch, drop and revoke. The
 * working implementation is the signed peer channel (PeerChannelTransport). A test binds a fake.
 */
interface ReplicationTransport
{
    /**
     * Sends one message to the box with this server id.
     *
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>|null the answer of the other box, with a "state" entry, or null when the box was not reached
     */
    public function send(string $serverId, array $message): ?array;
}
