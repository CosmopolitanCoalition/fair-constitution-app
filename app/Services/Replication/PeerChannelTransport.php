<?php

namespace App\Services\Replication;

use App\Models\FederationPeer;
use App\Services\Federation\FederationClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Replication messages over the signed peer channel. Each message is one signed POST to a box
 * this box already trusts. A box that is not trusted, or that does not answer, gives null.
 */
class PeerChannelTransport implements ReplicationTransport
{
    /** The path on the other box that takes every replication message. */
    public const WIRE_PATH = '/api/federation/replication';

    /** Boxes that did not answer during this process. They are not tried again in it. */
    private array $unreachable = [];

    public function __construct(private readonly FederationClient $client) {}

    public function send(string $serverId, array $message): ?array
    {
        if (isset($this->unreachable[$serverId])) {
            return null;
        }
        try {
            if (! $this->federationOn()) {
                return null;
            }
            $peer = FederationPeer::query()->where('server_id', $serverId)->first();
            if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
                $this->unreachable[$serverId] = true;

                return null;
            }
            $response = $this->client->post((string) $peer->url, self::WIRE_PATH, $message);
            $answer = $response->json();

            return is_array($answer) && is_string($answer['state'] ?? null) ? $answer : ['state' => 'error', 'http' => $response->status()];
        } catch (\Throwable) {
            $this->unreachable[$serverId] = true;

            return null;
        }
    }

    private function federationOn(): bool
    {
        if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', 'federation_enabled')) {
            return false;
        }

        return (bool) DB::table('instance_settings')->whereNull('deleted_at')->value('federation_enabled');
    }
}
