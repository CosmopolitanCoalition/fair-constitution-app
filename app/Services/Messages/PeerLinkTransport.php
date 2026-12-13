<?php

namespace App\Services\Messages;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Links\JoinLinks;

/**
 * Messages between nodes travel over the signed node channel, under a peer link.
 *
 * The link is the permission (JoinLinks). A person writes to a person on another node only while
 * they stand on an active link of the kind "person" with that node, and the link allows
 * "messages". The other node makes the same check for the person who receives.
 */
class PeerLinkTransport implements MessageTransport
{
    /** The path on the other node that takes one message. */
    public const WIRE_PATH = '/api/federation/direct-message';

    public function __construct(private readonly JoinLinks $links, private readonly FederationClient $client) {}

    public function route(User $from, array $serverIds): ?array
    {
        $serverIds = array_map(fn ($id) => strtolower((string) $id), $serverIds);
        foreach ($this->links->nodeLinks($from) as $link) {
            if ($link['kind'] === 'person' && in_array($link['server_id'], $serverIds, true)
                && in_array('messages', $link['scopes'], true) && $this->links->allows($link['link_id'], 'messages')) {
                return ['link_id' => $link['link_id'], 'server_id' => $link['server_id']];
            }
        }

        return null;
    }

    public function accepts(User $to, string $serverId): bool
    {
        return $this->route($to, [$serverId]) !== null;
    }

    public function deliver(array $route, array $envelope): bool
    {
        try {
            $peer = FederationPeer::query()->where('server_id', $route['server_id'])->first();
            if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
                return false;
            }

            return $this->client->post((string) $peer->url, self::WIRE_PATH, $envelope)->successful();
        } catch (\Throwable) {
            // The message stays on this node, marked as not delivered. The person can send it again.
            return false;
        }
    }
}
