<?php

namespace App\Services\Mesh\Probes;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Links\JoinLinks;
use App\Services\Mesh\TwoNodeProbe;
use App\Services\Messages\DirectMessages;
use App\Services\Messages\MessageCourier;
use App\Services\Messages\MessageTransport;
use App\Services\Messages\PeerLinkTransport;
use App\Support\StoredText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The message_relay step of the two-node check (W-0546). It sends no message to a person.
 *
 *  1. The route: the owner stands on an active person link with the named node that allows
 *     messages (JoinLinks), and holds a live ledger grant of their messages under that link
 *     (PeerMessageGate). MessageTransport::route() decides, as it does for every real send.
 *  2. The queue: how many messages of this node wait for that node (delivery queued or failed).
 *     The read starts from the courier index on dm_messages and is bounded.
 *  3. One delivery: one signed item goes to the message path of the other node
 *     (PeerLinkTransport::WIRE_PATH) through FederationClient, with its usual timeout. The item
 *     is a read mark for a message that does not exist. A working node checks the signature,
 *     finds no such message, answers "unknown" and stores nothing.
 *
 * The probe makes no row on this node and changes no row. So it has nothing to clean up.
 */
class CrossNodeMessageProbe implements TwoNodeProbe
{
    /** The most waiting messages of this node read for the count. When the read reaches it, the count is reported as "at least". */
    private const COUNT_LIMIT = 1000;

    public function probe(FederationPeer $peer, User $by): array
    {
        try {
            return $this->check($peer, $by);
        } catch (\Throwable) {
            return ['ok' => false, 'detail' => StoredText::of('The message step stopped with an error on this node. No message was sent.')];
        }
    }

    private function check(FederationPeer $peer, User $by): array
    {
        $name = $this->nameOf($peer);
        $serverId = strtolower((string) $peer->server_id);
        if (! app(DirectMessages::class)->ready() || ! Schema::hasColumn('dm_messages', 'next_try_at')) {
            return $this->skipped(StoredText::of('This node has no message tables of the version that sends to other nodes yet.'));
        }
        if (! Str::isUuid($serverId)) {
            return $this->skipped(StoredText::of(':name has no node id on this node, so no route to it can exist.', ['name' => $name]));
        }

        $route = app(MessageTransport::class)->route($by, [$serverId]);
        if ($route === null) {
            return $this->skipped($this->missing($by, $serverId, $name));
        }
        $from = app(MessageCourier::class)->addressOf($by);
        if ($from === null) {
            return $this->skipped(StoredText::of('The route to :name is open, but you have no address on this node, so no message can leave it.', ['name' => $name]));
        }

        [$waiting, $more] = $this->waiting($serverId);
        $routeText = StoredText::of(match (true) {
            $more => 'The link and the ledger grant of your messages give a route to :name, and at least :count messages wait for it.',
            $waiting === 1 => 'The link and the ledger grant of your messages give a route to :name, and 1 message waits for it.',
            default => 'The link and the ledger grant of your messages give a route to :name, and :count messages wait for it.',
        }, ['name' => $name, 'count' => $waiting]);

        return $this->deliverOnce($peer, $from, $routeText);
    }

    /** What is missing for a route: the link, the messages scope on it, or the ledger grant. */
    private function missing(User $by, string $serverId, string $name): string
    {
        $links = app(JoinLinks::class);
        $person = array_values(array_filter($links->nodeLinks($by), fn ($l) => $l['kind'] === 'person' && $l['server_id'] === $serverId));
        if ($person === []) {
            return StoredText::of('You have no active link to a person on :name, so no message route exists. Make a link on the Sharing page first.', ['name' => $name]);
        }
        $withMessages = array_values(array_filter($person, fn ($l) => in_array('messages', $l['scopes'], true) && $links->allows($l['link_id'], 'messages')));
        if ($withMessages === []) {
            return StoredText::of('Your link to :name does not allow messages, so no message route exists.', ['name' => $name]);
        }

        return StoredText::of('Your link to :name allows messages, but the consent ledger holds no live grant of your messages under it. Share your messages on the Sharing page first.', ['name' => $name]);
    }

    /**
     * How many messages of this node wait for that node. The read uses the courier index
     * (delivery, next_try_at), then the conversation key of dm_members. Both reads are bounded.
     * The second value is true when the first read reached its limit, so more messages can wait
     * than were counted.
     *
     * @return array{0: int, 1: bool}
     */
    private function waiting(string $serverId): array
    {
        $rows = DB::table('dm_messages')->whereIn('delivery', ['queued', 'failed'])->whereNull('deleted_at')
            ->whereNotNull('sender_user_id')->whereNotNull('wire_id')
            ->limit(self::COUNT_LIMIT)->pluck('conversation_id')->map(fn ($id) => (string) $id);
        if ($rows->isEmpty()) {
            return [0, false];
        }
        $more = $rows->count() >= self::COUNT_LIMIT;
        $toThere = [];
        foreach ($rows->unique()->chunk(200) as $chunk) {
            foreach (DB::table('dm_members')->whereIn('conversation_id', $chunk->values()->all())->whereNull('user_id')->whereNull('left_at')
                ->where('remote_server_id', $serverId)->pluck('conversation_id') as $id) {
                $toThere[(string) $id] = true;
            }
        }

        return [$rows->filter(fn ($id) => isset($toThere[$id]))->count(), $more];
    }

    /**
     * One signed item on the message path of the other node, the way PeerLinkTransport::deliver
     * sends a read mark. It names a message that does not exist, so nothing is stored there.
     */
    private function deliverOnce(FederationPeer $peer, string $from, string $routeText): array
    {
        if (! $peer->isTrusted() || trim((string) $peer->url) === '') {
            return $this->fault($routeText.' '.StoredText::of('The node row here has no trusted address, so the delivery step did not run.'));
        }
        try {
            $response = app(FederationClient::class)->post((string) $peer->url, PeerLinkTransport::WIRE_PATH, [
                'type' => 'read', 'up_to_wire_id' => (string) Str::uuid(), 'from' => $from,
            ]);
        } catch (\Throwable) {
            return $this->fault($routeText.' '.StoredText::of('The delivery step got no answer from the message path of that node.'));
        }
        $status = $response->status();
        $state = $response->json('state');
        $state = is_string($state) ? mb_substr(preg_replace('/[^a-z_]/', '', strtolower($state)) ?? '', 0, 30) : '';
        if ($response->successful() || ($status === 404 && $state === 'unknown')) {
            return ['ok' => true, 'detail' => $routeText.' '.StoredText::of('The delivery step sent one signed test item, and the message path there checked it and stored nothing.')];
        }
        if (in_array($status, [401, 403, 404, 422], true) && $state !== '') {
            return $this->fault($routeText.' '.StoredText::of('The message path of that node refused the signed test item (code :status, :state).', ['status' => $status, 'state' => $state]));
        }

        return $this->fault($routeText.' '.StoredText::of('The message path of that node did not take the signed test item (code :status).', ['status' => $status]));
    }

    private function nameOf(FederationPeer $peer): string
    {
        $name = trim((string) ($peer->name ?? ''));

        return $name !== '' ? mb_substr($name, 0, 120) : StoredText::of('the other node');
    }

    private function skipped(string $detail): array
    {
        return ['ok' => false, 'detail' => $detail, 'skipped' => true];
    }

    private function fault(string $detail): array
    {
        return ['ok' => false, 'detail' => $detail];
    }
}
