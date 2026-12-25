<?php

namespace App\Services\Matrix\Bridges;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * W-1118 - what the app asks the chat server about a bridged room. Every call is made as the person who
 * owns the chat (?user_id=), because the app itself is not a member of these rooms.
 *
 * MatrixClientService is for the rooms the app makes and governs: it registers a sender and invites it.
 * A bridged room belongs to its bridge, so nothing here invites, registers or changes a rule.
 */
class BridgeRoomClient
{
    private function http(string $mxid, int $timeout = 20): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('matrix.synapse_url'), '/'))
            ->withToken((string) config('matrix.appservice.as_token'))
            ->withQueryParameters(['user_id' => $mxid])
            ->acceptJson()->connectTimeout(4)->timeout($timeout);
    }

    private static function room(string $roomId): string
    {
        return '/_matrix/client/v3/rooms/'.rawurlencode($roomId);
    }

    /** @return list<string> every room the person is in */
    public function joinedRooms(string $mxid): array
    {
        return array_values(array_filter((array) $this->http($mxid)->get('/_matrix/client/v3/joined_rooms')->throw()->json('joined_rooms'), 'is_string'));
    }

    /** The person takes the invitation of a bridge. A person who is in the room already stays in it. */
    public function join(string $roomId, string $mxid): void
    {
        $this->http($mxid)->post(self::room($roomId).'/join', (object) [])->throw();
    }

    /** The person goes out of the room and takes it off their list. A person who is out already stays out. */
    public function leave(string $roomId, string $mxid): void
    {
        foreach (['/leave', '/forget'] as $step) {
            $answer = $this->http($mxid)->post(self::room($roomId).$step, (object) []);
            in_array($answer->status(), [403, 404], true) || $answer->throw();
        }
    }

    /**
     * Takes a room with all its messages off the chat server. Only a key of an administrator of the chat server can
     * do it (MATRIX_ADMIN_TOKEN). A box without that key keeps the room, and nobody of the box is in it. False: no key.
     */
    public function purge(string $roomId): bool
    {
        $key = (string) config('matrix.admin_token');
        if ($key === '') {
            return false;
        }
        $answer = Http::baseUrl(rtrim((string) config('matrix.synapse_url'), '/'))->withToken($key)->acceptJson()->connectTimeout(4)->timeout(20)
            ->delete('/_synapse/admin/v2/rooms/'.rawurlencode($roomId), ['purge' => true, 'block' => false]);
        // A room that is gone already is no fault.
        $answer->status() === 404 || $answer->throw();

        return true;
    }

    /** @return list<array<string, mixed>>|null every state event of the room, or null when the person is not in it */
    public function state(string $roomId, string $mxid): ?array
    {
        $answer = $this->http($mxid)->get(self::room($roomId).'/state');
        if (in_array($answer->status(), [403, 404], true)) {
            return null;
        }

        return array_values(array_filter((array) $answer->throw()->json(), 'is_array'));
    }

    /** One page of messages, newest first. @return array{events: list<array<string, mixed>>, next: ?string} */
    public function messages(string $roomId, string $mxid, ?string $from = null, int $limit = 100): array
    {
        $answer = $this->http($mxid)->get(self::room($roomId).'/messages', array_filter(['dir' => 'b', 'limit' => $limit, 'from' => $from], fn ($v) => $v !== null))->throw();

        return ['events' => array_values(array_filter((array) $answer->json('chunk'), 'is_array')), 'next' => is_string($answer->json('end')) ? $answer->json('end') : null];
    }

    /**
     * Sends one event as the person and gives its event id. The chat server knows $txn: a second try with the
     * same one makes no second message.
     *
     * @param  array<string, mixed>  $content
     */
    public function send(string $roomId, string $mxid, string $type, array $content, string $txn): string
    {
        return (string) $this->http($mxid)->put(self::room($roomId).'/send/'.rawurlencode($type).'/'.rawurlencode($txn), $content)->throw()->json('event_id');
    }

    public function redact(string $roomId, string $mxid, string $eventId, string $txn): void
    {
        $this->http($mxid)->put(self::room($roomId).'/redact/'.rawurlencode($eventId).'/'.rawurlencode($txn), (object) [])->throw();
    }

    /** Says that the person read up to this event. The bridge tells the outside service, as its own app would. */
    public function read(string $roomId, string $mxid, string $eventId): void
    {
        $this->http($mxid, 8)->post(self::room($roomId).'/receipt/m.read/'.rawurlencode($eventId), (object) [])->throw();
    }

    /** Stores a file on the chat server and gives its address (mxc://...). @param resource|string $body */
    public function upload(string $mxid, mixed $body, string $name, string $mime): string
    {
        return (string) $this->http($mxid, 120)->withQueryParameters(['filename' => $name])->withBody($body, $mime)
            ->post('/_matrix/media/v3/upload')->throw()->json('content_uri');
    }

    /** The bytes of a file, as a stream. Null when the address is not one of this box or the file is gone. */
    public function download(string $mxid, string $mxc): ?Response
    {
        if (preg_match('#^mxc://([^/\s]+)/([A-Za-z0-9_\-]+)$#D', $mxc, $m) !== 1 || strcasecmp($m[1], (string) config('matrix.server_name')) !== 0) {
            return null;
        }
        $answer = $this->http($mxid, 120)->withOptions(['stream' => true])->get('/_matrix/client/v1/media/download/'.rawurlencode($m[1]).'/'.rawurlencode($m[2]));

        return $answer->successful() ? $answer : null;
    }
}
