<?php

namespace App\Services\Matrix;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Phase K-3 — the appservice's thin wrapper over the Matrix Client-Server API. Authenticates as the
 * CGA appservice with the as_token, and impersonates namespaced users (@u-<handle>) via ?user_id=
 * (the appservice protocol — independent of MAS, which only handles human login). This is the OUTBOUND
 * half of the bridge: every room the CGA creates or governs goes through here. Room versions are
 * always queried LIVE (roomVersions()) — never hardcoded — so the v12 power-clamp (K3-E) can refuse a
 * homeserver that cannot offer it.
 */
class MatrixClientService
{
    /** Set while timeline reads are paused after a slow or absent homeserver answer. */
    public const READ_PAUSE_KEY = 'matrix.read.paused';

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('matrix.synapse_url'), '/'))
            ->withToken((string) config('matrix.appservice.as_token'))
            ->acceptJson()
            ->timeout(15);
    }

    /**
     * The client for a timeline read made inside a page request. It waits a few seconds at most
     * and makes one attempt, so a slow homeserver cannot hold a web worker.
     */
    private function readHttp(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('matrix.synapse_url'), '/'))
            ->withToken((string) config('matrix.appservice.as_token'))
            ->acceptJson()
            ->connectTimeout(max(1, (int) config('matrix.read.connect_timeout', 2)))
            ->timeout(max(1, (int) config('matrix.read.timeout', 4)));
    }

    /** Are timeline reads paused right now? */
    public function readsPaused(): bool
    {
        return (bool) Cache::get(self::READ_PAUSE_KEY, false);
    }

    /** ?user_id= for appservice impersonation of a namespaced user (null = act as the appservice sender). */
    private function asUser(?string $mxid): array
    {
        return $mxid !== null ? ['user_id' => $mxid] : [];
    }

    public function whoami(?string $asUser = null): array
    {
        return $this->http()->withQueryParameters($this->asUser($asUser))
            ->get('/_matrix/client/v3/account/whoami')->throw()->json();
    }

    public function capabilities(): array
    {
        return $this->http()->get('/_matrix/client/v3/capabilities')->throw()->json();
    }

    /** Fetch a single event (its REAL sender + content + origin_server_ts) — the testimony bridge's
     *  ground truth: the snapshot + the own-post check are made against this, not a caller's claim. */
    public function getEvent(string $roomId, string $eventId): array
    {
        $path = '/_matrix/client/v3/rooms/'.rawurlencode($roomId).'/event/'.rawurlencode($eventId);

        return $this->http()->get($path)->throw()->json();
    }

    /**
     * Fetch a page of a room's messages (the /messages endpoint) — the READ seam the embedded K3-L client
     * renders. Read-only; the appservice acts as the room's governor (no ?user_id needed for a public room
     * it created). Returns {chunk, start, end}; `from` pages backwards (dir='b') for the timeline.
     */
    public function getMessages(string $roomId, string $dir = 'b', ?string $from = null, int $limit = 50): array
    {
        $query = array_filter(
            ['dir' => $dir, 'from' => $from, 'limit' => max(1, min(100, $limit))],
            fn ($v) => $v !== null
        );
        $path = '/_matrix/client/v3/rooms/'.rawurlencode($roomId).'/messages';

        // After one read got no answer in time, the next reads fail at once for a short while.
        // One request pays the wait. The others do not queue behind the same slow homeserver.
        if ($this->readsPaused()) {
            throw new MatrixReadPaused(__('Matrix timeline reads are paused after a slow answer.'));
        }

        try {
            return $this->readHttp()->withQueryParameters($query)->get($path)->throw()->json();
        } catch (ConnectionException $e) {
            $pause = max(1, (int) config('matrix.read.pause_seconds', 20));
            Cache::put(self::READ_PAUSE_KEY, true, $pause);
            // One log line per five minutes, however many reads fail.
            if (Cache::add(self::READ_PAUSE_KEY.'.logged', true, 300)) {
                Log::warning('Matrix timeline read got no answer in time. Reads pause for '.$pause.' seconds after each miss.');
            }

            throw $e;
        }
    }

    /** The homeserver's supported room versions + default, queried LIVE (never hardcode — K3-E gate). */
    public function roomVersions(): array
    {
        $caps = $this->capabilities()['capabilities']['m.room_versions'] ?? [];

        // Room versions are STRINGS ('11', '12') — but json_decode coerces the available map's
        // numeric keys to PHP ints, so strval() them or a strict in_array('12', …, true) misses.
        return [
            'default'   => isset($caps['default']) ? (string) $caps['default'] : null,
            'available' => array_map('strval', array_keys($caps['available'] ?? [])),
        ];
    }

    public function createRoom(array $body, ?string $asUser = null): array
    {
        return $this->http()->withQueryParameters($this->asUser($asUser))
            ->post('/_matrix/client/v3/createRoom', $body)->throw()->json();
    }

    public function sendStateEvent(string $roomId, string $type, string $stateKey, array $content, ?string $asUser = null): array
    {
        $path = '/_matrix/client/v3/rooms/'.rawurlencode($roomId).'/state/'.rawurlencode($type).'/'.rawurlencode($stateKey);

        return $this->http()->withQueryParameters($this->asUser($asUser))->put($path, $content)->throw()->json();
    }

    public function sendMessage(string $roomId, array $content, ?string $asUser = null, string $type = 'm.room.message'): array
    {
        // The posting gate has already checked the actor and this exact room.
        // Registration in the application DB alone does not create a Matrix
        // virtual user or make that user a room member.
        if ($asUser !== null) {
            $this->ensureSenderJoined($roomId, $asUser);
        }

        $txn = (string) Str::uuid();
        $path = '/_matrix/client/v3/rooms/'.rawurlencode($roomId).'/send/'.rawurlencode($type).'/'.$txn;

        return $this->http()->withQueryParameters($this->asUser($asUser))->put($path, $content)->throw()->json();
    }

    /** Called only from an authorized send, never from timeline reads. */
    private function ensureSenderJoined(string $roomId, string $mxid): void
    {
        [$localpart, $server] = explode(':', substr($mxid, 1), 2) + [1 => ''];
        if (! str_starts_with($mxid, '@') || ! preg_match('/^u-[a-z0-9._=\-]*$/D', $localpart)
            || $server !== (string) config('matrix.server_name')) {
            throw new \InvalidArgumentException(__('Message sender must be a local application-service user.'));
        }

        // Appservice registration bypasses human login. inhibit_login is also
        // required by homeservers using delegated authentication such as MAS.
        // Existing users (including a concurrent registration) are harmless.
        $registration = $this->http()->post('/_matrix/client/v3/register', [
            'type' => 'm.login.application_service', 'username' => $localpart, 'inhibit_login' => true,
        ]);
        if (! ($registration->status() === 400 && $registration->json('errcode') === 'M_USER_IN_USE')) {
            $registration->throw();
        }

        $path = '/_matrix/client/v3/rooms/'.rawurlencode($roomId);
        $join = $this->http()->withQueryParameters($this->asUser($mxid))->post($path.'/join', (object) []);
        if ($join->status() === 403 && $join->json('errcode') === 'M_FORBIDDEN') {
            // Only invite-only rooms need the governor's invitation. Never
            // change a ban, join rule, or power level to force admission.
            $rules = $this->http()->get($path.'/state/m.room.join_rules')->throw()->json();
            if (($rules['join_rule'] ?? null) !== 'invite') {
                $join->throw();
            }
            $invite = $this->http()->post($path.'/invite', ['user_id' => $mxid]);
            if (! ($invite->status() === 403 && $invite->json('errcode') === 'M_FORBIDDEN')) {
                $invite->throw();
            }
            // A concurrent request may already have joined, making its second
            // invite forbidden. Joining is idempotent; a real denial still
            // fails here, before any message is sent.
            $join = $this->http()->withQueryParameters($this->asUser($mxid))->post($path.'/join', (object) []);
        }
        $join->throw();
    }

    /**
     * Setup flow 19 (W-0784): a call guest's chat line. A guest has no Matrix identity (a
     * matrix_identities row needs a user), so the box's own sender posts it with the guest name in
     * the text and a guest mark in the content. The caller checked the admitted seat and its room.
     */
    public function sendGuestMessage(string $roomId, string $publicName, string $body, ?string $identity = null): array
    {
        // The seat's call identity lets the guest page mark the guest's own lines (W-0784).
        return $this->sendMessage($roomId, [
            'msgtype' => 'm.text',
            'body' => $publicName.': '.$body,
            'org.statecraft.guest' => array_filter(['name' => $publicName, 'identity' => $identity], fn ($v) => $v !== null),
        ]);
    }

    /** W-1113: the name an application-service user shows in a chat app. The user is registered by its first send. */
    public function setDisplayName(string $mxid, string $name): void
    {
        $this->http()->withQueryParameters($this->asUser($mxid))->put('/_matrix/client/v3/profile/'.rawurlencode($mxid).'/displayname', ['displayname' => $name])->throw();
    }

    /** Removes a member from a room, as the appservice. Used when a person blocks the other person of a conversation. */
    public function kick(string $roomId, string $mxid, string $reason): array
    {
        $path = '/_matrix/client/v3/rooms/'.rawurlencode($roomId).'/kick';

        return (array) $this->http()->post($path, ['user_id' => $mxid, 'reason' => $reason])->throw()->json();
    }

    /** Best-effort UI removal (Art. I §5.7 — never "erased"); the durable artifact is the carve-out log. */
    public function redact(string $roomId, string $eventId, string $reason, ?string $asUser = null): array
    {
        $txn = (string) Str::uuid();
        $path = '/_matrix/client/v3/rooms/'.rawurlencode($roomId).'/redact/'.rawurlencode($eventId).'/'.$txn;

        return $this->http()->withQueryParameters($this->asUser($asUser))->put($path, ['reason' => $reason])->throw()->json();
    }

    /**
     * M-5 (K3-I.4 / K3-N P1) — the CSAM byte-DESTROY seam (quarantine KEEPS bytes; redaction RETAINS them;
     * purge DELETEs them). Two halves: (1) the appservice-authorised redaction (strips event content,
     * always attempted), and (2) the actual media file + thumbnail destruction via the Synapse admin API
     * (DELETE /_synapse/admin/v1/media/<server>/<media_id>), which needs an OPERATOR-supplied admin token.
     *
     * Returns the HONEST physical-removal status — never claims the bytes are gone while they remain:
     *   'deferred' — no admin token (dev), or a text event with no media to destroy
     *   'done'     — the admin media-DELETE succeeded (bytes + thumbnails destroyed)
     *   'failed'   — the admin DELETE errored
     */
    public function purgeEvent(string $roomId, string $eventId, ?string $asUser = null): string
    {
        // (1) the appservice-authorised redaction — best-effort (the byte-DELETE below is the real removal).
        try {
            $this->redact($roomId, $eventId, '[m5_legal] purged', $asUser);
        } catch (\Throwable $e) {
            // continue — a down homeserver does not change the byte-destruction status below.
        }

        // (2) the media byte-DELETE needs the operator admin token (rig). Without it, the bytes survive —
        //     say so (DEFERRED), never 'done'.
        $adminToken = (string) config('matrix.admin_token', '');
        if ($adminToken === '') {
            return 'deferred';
        }

        return $this->destroyEventMedia($roomId, $eventId, $adminToken);
    }

    /** Resolve the event's mxc media and DELETE it via the Synapse admin API (rig-verified at LEG 5). */
    private function destroyEventMedia(string $roomId, string $eventId, string $adminToken): string
    {
        try {
            $event = $this->getEvent($roomId, $eventId);
            $content = (array) ($event['content'] ?? []);
            $mxc = (string) ($content['url'] ?? ($content['info']['thumbnail_url'] ?? ''));

            if (! str_starts_with($mxc, 'mxc://')) {
                return 'deferred'; // a text event — the redaction was the removal; no bytes to destroy
            }

            [$server, $mediaId] = explode('/', substr($mxc, strlen('mxc://')), 2) + [1 => ''];
            if ($server === '' || $mediaId === '') {
                return 'failed';
            }

            Http::baseUrl(rtrim((string) config('matrix.synapse_url'), '/'))
                ->withToken($adminToken)->acceptJson()->timeout(15)
                ->delete('/_synapse/admin/v1/media/'.rawurlencode($server).'/'.rawurlencode($mediaId))
                ->throw();

            return 'done';
        } catch (\Throwable $e) {
            return 'failed';
        }
    }
}
