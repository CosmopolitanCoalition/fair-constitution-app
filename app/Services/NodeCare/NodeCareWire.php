<?php

namespace App\Services\NodeCare;

use App\Models\FederationPeer;
use App\Services\Federation\FederationClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane node-watch-copies (W-0742, W-0668) - the one way a watch or copy message leaves this node.
 *
 * Every message is one signed request over the peer channel (FederationClient) to a node this node
 * already trusts. The answer is the JSON of the other node, with a "state" entry. A node that is not
 * trusted, has no address or does not answer gives null. The other node's answer and failure are
 * noted for the mesh health page by FederationClient itself.
 */
class NodeCareWire
{
    /** The path on the other node that takes every watch message. */
    public const WATCH_PATH = '/api/federation/node-watch';

    /** The path on the watched node that answers a check. GET only. */
    public const CHECK_PATH = '/api/federation/node-watch/check';

    /** The path on the copy home that takes every copy message. */
    public const COPY_PATH = '/api/federation/node-copy';

    public function __construct(private readonly FederationClient $client) {}

    /**
     * Sends one message and gives the answer, or null when the node was not reached.
     *
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>|null
     */
    public function post(string $serverId, string $path, array $message): ?array
    {
        $url = $this->urlOf($serverId);
        if ($url === null) {
            return null;
        }
        try {
            $response = $this->client->post($url, $path, $message);
            $answer = $response->json();

            return is_array($answer) && is_string($answer['state'] ?? null) ? $answer : ['state' => 'error', 'http' => $response->status()];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Sends one light check to a watched node. A short wait: a node that does not answer in time
     * counts as a missed check.
     *
     * @return array<string, mixed>|null
     */
    public function check(string $serverId, string $wireId): ?array
    {
        $url = $this->urlOf($serverId);
        if ($url === null) {
            return null;
        }
        try {
            $timeout = max(1, (int) config('node_care.watch.check_timeout_seconds', 10));
            $response = $this->client->get($url, self::CHECK_PATH, ['wire' => $wireId], $timeout);
            $answer = $response->json();

            return is_array($answer) && is_string($answer['state'] ?? null) ? $answer : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** True when links between nodes are switched on here. */
    public function federationOn(): bool
    {
        if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', 'federation_enabled')) {
            return false;
        }

        return (bool) DB::table('instance_settings')->whereNull('deleted_at')->value('federation_enabled');
    }

    /** The address of a trusted node, or null. */
    private function urlOf(string $serverId): ?string
    {
        if (! $this->federationOn()) {
            return null;
        }
        $peer = FederationPeer::query()->where('server_id', $serverId)->first();
        if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
            return null;
        }

        return (string) $peer->url;
    }
}
