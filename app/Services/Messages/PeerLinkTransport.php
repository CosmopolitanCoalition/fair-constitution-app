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
 *
 * Lane messages-across: a route out of this node also needs a live grant of the writer's messages
 * in the consent ledger (PeerMessageGate). Taking a message in needs the link only: what arrives
 * is data from the other node, stored as a marked copy.
 */
class PeerLinkTransport implements DeliveryAnswer, MessageTransport, PeerQuestions
{
    /** The path on the other node that takes one message. */
    public const WIRE_PATH = '/api/federation/direct-message';

    /** Answers of the other node that end a delivery: it will never take this message. */
    private const FINAL_STATUS = [403, 404, 422];

    /**
     * The states the message path of the other node gives with a final answer. A 404 or a 403
     * with no such state comes from somewhere else (the node switched its links off, a proxy), so
     * the message waits and is tried again.
     */
    private const FINAL_STATES = ['refused', 'unknown', 'invalid'];

    private string $answer = DeliveryAnswer::DOWN;

    public function __construct(
        private readonly JoinLinks $links,
        private readonly FederationClient $client,
        private readonly PeerMessageGate $gate,
    ) {}

    public function route(User $from, array $serverIds): ?array
    {
        $link = $this->link($from, $serverIds);

        return $link !== null && $this->gate->granted($from, $link['link_id']) ? $link : null;
    }

    public function accepts(User $to, string $serverId): bool
    {
        return $this->link($to, [$serverId]) !== null;
    }

    public function deliver(array $route, array $envelope): bool
    {
        $this->answer = DeliveryAnswer::DOWN;
        try {
            $peer = FederationPeer::query()->where('server_id', $route['server_id'])->first();
            if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
                return false;
            }
            $response = $this->client->post((string) $peer->url, self::WIRE_PATH, $envelope);
            if ($response->successful()) {
                $this->answer = DeliveryAnswer::KEPT;

                return true;
            }
            if (in_array($response->status(), self::FINAL_STATUS, true) && in_array($response->json('state'), self::FINAL_STATES, true)) {
                $this->answer = DeliveryAnswer::REFUSED;
            }

            return false;
        } catch (\Throwable) {
            // The message stays on this node, marked as not delivered. It is sent again later.
            return false;
        }
    }

    /** W-0546: one signed question to the other node, with its answer. */
    public function ask(array $route, array $envelope): ?array
    {
        try {
            $peer = FederationPeer::query()->where('server_id', $route['server_id'])->first();
            if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
                return null;
            }
            $response = $this->client->post((string) $peer->url, self::WIRE_PATH, $envelope);
            $answer = $response->successful() ? $response->json() : null;

            return is_array($answer) ? $answer : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function lastAnswer(): string
    {
        return $this->answer;
    }

    /**
     * The active link of the kind "person" from this person to one of these nodes that allows
     * messages, or null.
     *
     * @param  list<string>  $serverIds
     * @return array{link_id: string, server_id: string}|null
     */
    private function link(User $from, array $serverIds): ?array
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
}
