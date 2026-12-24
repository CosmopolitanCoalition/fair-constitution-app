<?php

namespace App\Services\ProfileCard;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane profile-card (W-0679): two people on two linked nodes exchange contact handles.
 *
 * The exchange stands on an approved person link (JoinLinks, kind "person"). It is not a second
 * link: it records which handles each side discloses under the link that exists.
 *
 *  1. One person asks. They pick the kinds of handle they disclose (mail, phone, chat, each kind
 *     of outside link). The request goes over the signed peer channel. It carries the names of
 *     the kinds only, never a handle.
 *  2. The other person approves and picks the kinds they disclose, or declines.
 *  3. Only then does each side send its handles, sealed to the other node's key. Each set has a
 *     number, so an old set that arrives again never replaces a newer one.
 *  4. The handles appear in each person's contacts as one card marked "from <person>": mail and
 *     phone in their own fields, and every handle (chat and outside links too) in the card's
 *     list of handles. A side
 *     that changes a disclosed handle sends the new set. Either side ends the exchange, and the
 *     card is removed on both sides. An ended link ends the exchange too.
 *
 * An incoming message is data. Only fixed fields are read. The sender is the node the signature
 * names. Methods that change something return null when they succeed, or one plain sentence.
 */
class ContactExchange
{
    public const TABLE = 'contact_exchanges';

    /** The path on the other node that takes every exchange message. */
    public const WIRE_PATH = '/api/federation/contact-exchange';

    /** States in which an exchange is open. */
    private const OPEN = ['asked', 'waiting', 'active'];

    /** Answers of the other node that end a delivery: it will never take this message. */
    private const FINAL_STATES = ['no_link', 'not_found', 'conflict', 'invalid', 'ended'];

    private const TRUSTED = [
        FederationPeer::STATUS_TRUST_ESTABLISHED, FederationPeer::STATUS_SYNCING,
        FederationPeer::STATUS_CONFLICT_RESOLUTION, FederationPeer::STATUS_BORDER_SETTLED,
    ];

    /** The most handles in one set, and the most bytes of one sealed set. */
    private const MAX_HANDLES = 40;

    private const MAX_SEALED = 32768;

    private const LIST_LIMIT = 100;

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** Nodes that did not answer during this process. They are not tried again in it. */
    private array $unreachable = [];

    public function __construct(
        private readonly ProfileCard $card,
        private readonly FederationClient $client,
        private readonly InstanceIdentityService $identity,
    ) {}

    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE) && Schema::hasTable('peer_links') && $this->card->ready();
        } catch (\Throwable) {
            return false;
        }
    }

    // ── What this person does ────────────────────────────────────────────────────────────────

    /** The person asks for an exchange under one of their person links to another node. */
    public function ask(User $by, string $linkId, array $kinds): ?string
    {
        if (! $this->ready()) {
            return __('Contact exchange is not set up on this box yet.');
        }
        $link = Str::isUuid($linkId) ? DB::table('peer_links')->where('id', $linkId)->first() : null;
        $me = (string) $by->id;
        if ($link === null || $this->personOf($link) !== $me) {
            return __('Choose one of your links to a person on another box.');
        }
        $kinds = $this->cleanKinds($kinds);
        if ($kinds === []) {
            return __('Choose at least one kind of contact detail to share.');
        }
        if (! $this->peerReachable((string) $link->peer_server_id)) {
            return __('This box cannot reach that box. Links to other boxes may be switched off.');
        }
        if (DB::table(self::TABLE)->where('link_id', $link->id)->whereIn('status', self::OPEN)->exists()) {
            return __('An exchange with this person is already open.');
        }
        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert([
            'id' => $id, 'wire_id' => (string) Str::uuid(), 'link_id' => $link->id, 'peer_server_id' => $link->peer_server_id,
            'peer_name' => $link->peer_name, 'user_id' => $me, 'other_name' => $this->otherName($link), 'direction' => 'out',
            'status' => 'asked', 'my_kinds' => json_encode($kinds), 'owed' => 'request', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->deliver($id);

        return null;
    }

    /** The person approves an exchange the other person asked for, and picks what they disclose. */
    public function approve(User $by, string $id, array $kinds): ?string
    {
        $row = $this->mine($by, $id);
        if ($row === null || $row->direction !== 'in' || $row->status !== 'waiting') {
            return __('This request is not waiting for you.');
        }
        $kinds = $this->cleanKinds($kinds);
        if ($kinds === []) {
            return __('Choose at least one kind of contact detail to share.');
        }
        if (! $this->linkStands($row)) {
            $this->endHere($row, 'theirs');

            return __('The link with this person has ended.');
        }
        DB::table(self::TABLE)->where('id', $row->id)->where('status', 'waiting')->update([
            'status' => 'active', 'my_kinds' => json_encode($kinds), 'my_seq' => (int) $row->my_seq + 1, 'owed' => 'approve', 'updated_at' => now(),
        ]);
        $this->deliver((string) $row->id);

        return null;
    }

    public function decline(User $by, string $id): ?string
    {
        $row = $this->mine($by, $id);
        if ($row === null || $row->direction !== 'in' || $row->status !== 'waiting') {
            return __('This request is not waiting for you.');
        }
        DB::table(self::TABLE)->where('id', $row->id)->update(['status' => 'declined', 'owed' => 'decline', 'ended_at' => now(), 'updated_at' => now()]);
        $this->deliver((string) $row->id);

        return null;
    }

    /** Either side ends an exchange, or takes back a request. The card is removed here at once. */
    public function end(User $by, string $id): ?string
    {
        $row = $this->mine($by, $id);
        if ($row === null || ! in_array($row->status, ['asked', 'active'], true)) {
            return __('This exchange is not open.');
        }
        $this->endHere($row, 'mine');
        DB::table(self::TABLE)->where('id', $row->id)->update(['owed' => 'end', 'updated_at' => now()]);
        $this->deliver((string) $row->id);

        return null;
    }

    /**
     * Called after a person changed a handle or a link. Each active exchange whose disclosed
     * handles changed sends the new set.
     */
    public function afterHandlesChanged(string $userId): void
    {
        if (! $this->ready() || ! Str::isUuid($userId)) {
            return;
        }
        $rows = DB::table(self::TABLE)->where('user_id', $userId)->where('status', 'active')->limit(self::LIST_LIMIT)->get();
        foreach ($rows as $row) {
            if ($row->sent_hash === null || $row->sent_hash === $this->hashOf($this->handlesFor($row))) {
                continue;
            }
            DB::table(self::TABLE)->where('id', $row->id)->update([
                'my_seq' => (int) $row->my_seq + 1, 'owed' => $row->owed === 'approve' ? 'approve' : 'handles', 'updated_at' => now(),
            ]);
            $this->deliver((string) $row->id);
        }
    }

    // ── What the page shows ──────────────────────────────────────────────────────────────────

    /** The person's links to people on other nodes, and their exchanges. */
    public function view(User $by): array
    {
        $out = ['ready' => $this->ready(), 'kinds' => ProfileCard::handleKinds(), 'links' => [], 'exchanges' => []];
        if (! $out['ready']) {
            return $out;
        }
        $me = (string) $by->id;
        $links = DB::table('peer_links')->where('kind', 'person')->where('status', 'active')->whereNotNull('peer_server_id')
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('direction', 'outgoing')->where('requester_user_id', $me))
                ->orWhere(fn ($w) => $w->where('direction', 'incoming')->where('target_id', $me)))
            ->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get();
        $open = DB::table(self::TABLE)->where('user_id', $me)->whereIn('status', self::OPEN)->limit(self::LIST_LIMIT)->pluck('link_id')
            ->map(fn ($v) => (string) $v)->all();
        $out['links'] = $links->map(fn ($l) => ['id' => (string) $l->id, 'person' => $this->otherName($l), 'node' => $l->peer_name,
            'open' => in_array((string) $l->id, $open, true)])->values()->all();

        $rows = DB::table(self::TABLE)->where('user_id', $me)->orderByDesc('updated_at')->limit(self::LIST_LIMIT)->get();
        foreach ($rows as $row) {
            // An exchange whose link ended has ended too.
            if (in_array($row->status, self::OPEN, true) && ! $this->linkStands($row)) {
                $this->endHere($row, 'theirs');
                $row = DB::table(self::TABLE)->where('id', $row->id)->first();
            }
            $out['exchanges'][] = [
                'id' => (string) $row->id, 'person' => (string) $row->other_name, 'node' => $row->peer_name, 'direction' => (string) $row->direction,
                'status' => (string) $row->status, 'my_kinds' => $this->listOf($row->my_kinds), 'their_kinds' => $this->listOf($row->their_kinds),
                'received' => $row->status === 'active' ? $this->listOf($row->received) : [], 'contact_id' => $row->contact_id,
                'not_told' => $row->owed !== null, 'at' => $row->updated_at,
            ];
        }

        return $out;
    }

    // ── Messages from another node ───────────────────────────────────────────────────────────

    /**
     * Takes one exchange message from a trusted node. The signature is already checked. The
     * sender is the node the signature names, never a value in the body.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        foreach (['type', 'wire_id', 'link', 'name', 'sealed'] as $field) {
            if (isset($body[$field]) && ! is_string($body[$field])) {
                return [422, ['state' => 'invalid']];
            }
        }
        if (isset($body['kinds']) && ! is_array($body['kinds'])) {
            return [422, ['state' => 'invalid']];
        }
        $server = (string) $peer->server_id;
        $wire = (string) ($body['wire_id'] ?? '');
        if (! Str::isUuid($wire) || ! Str::isUuid($server)) {
            return [422, ['state' => 'invalid']];
        }
        $type = (string) ($body['type'] ?? '');
        if ($type === 'request') {
            return $this->receiveRequest($peer, $server, $wire, $body);
        }
        $row = DB::table(self::TABLE)->where('peer_server_id', $server)->where('wire_id', $wire)->first();
        if ($row === null) {
            return [404, ['state' => 'not_found']];
        }

        return match ($type) {
            'approve' => $this->receiveApprove($row, $body),
            'handles' => $this->receiveHandles($row, $body),
            'decline' => $this->receiveDecline($row),
            'end' => $this->receiveEnd($row),
            default => [422, ['state' => 'invalid']],
        };
    }

    private function receiveRequest(FederationPeer $peer, string $server, string $wire, array $body): array
    {
        $known = DB::table(self::TABLE)->where('peer_server_id', $server)->where('wire_id', $wire)->first();
        if ($known !== null) {
            // The same request again. It makes no second row and never reopens a decided exchange.
            return $known->direction === 'in' ? [200, ['state' => $known->status]] : [409, ['state' => 'conflict']];
        }
        $linkWire = (string) ($body['link'] ?? '');
        $link = Str::isUuid($linkWire)
            ? DB::table('peer_links')->where('wire_id', $linkWire)->where('peer_server_id', $server)->first()
            : null;
        $person = $link !== null ? $this->personOf($link) : null;
        if ($person === null) {
            return [403, ['state' => 'no_link']];
        }
        $kinds = $this->cleanKinds((array) ($body['kinds'] ?? []));
        if ($kinds === []) {
            return [422, ['state' => 'invalid']];
        }
        if (DB::table(self::TABLE)->where('link_id', $link->id)->whereIn('status', self::OPEN)->exists()) {
            return [409, ['state' => 'conflict']];
        }
        $name = mb_substr(trim((string) ($body['name'] ?? '')), 0, 160);
        try {
            DB::table(self::TABLE)->insert([
                'id' => (string) Str::uuid(), 'wire_id' => $wire, 'link_id' => $link->id, 'peer_server_id' => $server,
                'peer_name' => mb_substr((string) ($peer->name ?: $peer->url ?: $server), 0, 160), 'user_id' => $person,
                'other_name' => $name !== '' ? $name : $this->otherName($link), 'direction' => 'in', 'status' => 'waiting',
                'their_kinds' => json_encode($kinds), 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Throwable) {
            // The same message arrived twice at the same moment. One row stands.
        }

        return [200, ['state' => 'waiting']];
    }

    /** The other person approved the exchange this person asked for. Their handles come with it. */
    private function receiveApprove(object $row, array $body): array
    {
        if ($row->direction !== 'out') {
            return [409, ['state' => 'conflict']];
        }
        if (in_array($row->status, ['ended', 'declined'], true)) {
            return [200, ['state' => 'ended']];
        }
        if (! $this->linkStands($row)) {
            $this->endHere($row, 'theirs');

            return [403, ['state' => 'no_link']];
        }
        $kinds = $this->cleanKinds((array) ($body['kinds'] ?? []));
        if ($kinds === []) {
            return [422, ['state' => 'invalid']];
        }
        $set = $this->open($row, (string) ($body['sealed'] ?? ''));
        if ($set === null) {
            return [422, ['state' => 'invalid']];
        }
        if ($row->status === 'asked') {
            // Both have approved now. This side sends its own handles in its next message.
            $changed = DB::table(self::TABLE)->where('id', $row->id)->where('status', 'asked')->update([
                'status' => 'active', 'their_kinds' => json_encode($kinds), 'my_seq' => (int) $row->my_seq + 1, 'owed' => 'handles', 'updated_at' => now(),
            ]);
            if ($changed === 1) {
                $id = (string) $row->id;
                app()->terminating(fn () => $this->deliver($id));
            }
        }
        $this->take(DB::table(self::TABLE)->where('id', $row->id)->first(), $set);

        return [200, ['state' => 'active']];
    }

    /** A new set of handles from the other side of an active exchange. */
    private function receiveHandles(object $row, array $body): array
    {
        if ($row->status !== 'active') {
            return in_array($row->status, ['ended', 'declined'], true) ? [200, ['state' => 'ended']] : [409, ['state' => 'conflict']];
        }
        if (! $this->linkStands($row)) {
            $this->endHere($row, 'theirs');

            return [403, ['state' => 'no_link']];
        }
        $set = $this->open($row, (string) ($body['sealed'] ?? ''));
        if ($set === null) {
            return [422, ['state' => 'invalid']];
        }
        $this->take($row, $set);

        return [200, ['state' => 'active']];
    }

    private function receiveDecline(object $row): array
    {
        if ($row->direction !== 'out') {
            return [409, ['state' => 'conflict']];
        }
        DB::table(self::TABLE)->where('id', $row->id)->where('status', 'asked')
            ->update(['status' => 'declined', 'owed' => null, 'ended_at' => now(), 'updated_at' => now()]);

        return [200, ['state' => 'declined']];
    }

    private function receiveEnd(object $row): array
    {
        if (in_array($row->status, self::OPEN, true)) {
            $this->endHere($row, 'theirs');
            DB::table(self::TABLE)->where('id', $row->id)->update(['owed' => null, 'updated_at' => now()]);
        }

        return [200, ['state' => 'ended']];
    }

    // ── Delivery ─────────────────────────────────────────────────────────────────────────────

    /** Sends every message another node has not received yet, and ends exchanges whose link ended. */
    public function resend(int $limit = 200): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $this->unreachable = [];
        $sent = 0;
        foreach (DB::table(self::TABLE)->whereNotNull('owed')->orderBy('updated_at')->limit($limit)->pluck('id') as $id) {
            $sent += $this->deliver((string) $id) ? 1 : 0;
        }
        foreach (DB::table(self::TABLE)->where('status', 'active')->orderBy('updated_at')->limit($limit)->get() as $row) {
            if (! $this->linkStands($row)) {
                $this->endHere($row, 'theirs');
            }
        }

        return $sent;
    }

    /** Delivers the message one row owes. True when the other node has it. */
    private function deliver(string $id): bool
    {
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        if ($row === null || $row->owed === null) {
            return false;
        }
        if (in_array($row->owed, ['request', 'approve', 'handles'], true) && ! $this->linkStands($row)) {
            // The link ended, so nothing leaves this node.
            $this->endHere($row, 'theirs');
            DB::table(self::TABLE)->where('id', $id)->update(['owed' => null, 'updated_at' => now()]);

            return false;
        }
        $payload = ['type' => $row->owed, 'wire_id' => $row->wire_id];
        if ($row->owed === 'request') {
            $payload += ['link' => (string) DB::table('peer_links')->where('id', $row->link_id)->value('wire_id'),
                'name' => $this->nameOf((string) $row->user_id), 'kinds' => $this->listOf($row->my_kinds)];
        } elseif (in_array($row->owed, ['approve', 'handles'], true)) {
            $sealed = $this->seal($row);
            if ($sealed === null) {
                return false;
            }
            $payload['sealed'] = $sealed;
            if ($row->owed === 'approve') {
                $payload['kinds'] = $this->listOf($row->my_kinds);
            }
        }
        $answer = $this->tell((string) $row->peer_server_id, $payload);
        if ($answer === null) {
            DB::table(self::TABLE)->where('id', $id)->whereNotNull('owed')->update(['updated_at' => now()]);

            return false;
        }
        [$status, $body] = $answer;
        $state = is_string($body['state'] ?? null) ? $body['state'] : '';
        $ok = $status >= 200 && $status < 300;
        if (! $ok && ! in_array($state, self::FINAL_STATES, true)) {
            DB::table(self::TABLE)->where('id', $id)->update(['updated_at' => now()]);

            return false;
        }
        $update = ['owed' => null, 'updated_at' => now()];
        if (in_array($row->owed, ['approve', 'handles'], true)) {
            $update['sent_hash'] = $this->hashOf($this->handlesFor($row));
        }
        DB::table(self::TABLE)->where('id', $id)->where('owed', $row->owed)->update($update);
        // The other side has no such exchange, or it ended there: it ends here too.
        if (($state === 'ended' || ! $ok) && in_array($row->owed, ['request', 'approve', 'handles'], true)) {
            $this->endHere(DB::table(self::TABLE)->where('id', $id)->first(), 'theirs');
        }

        return true;
    }

    /**
     * Posts one signed message to a trusted node. Returns the HTTP status and the answer, or null
     * when the node was not reached.
     *
     * @return array{0: int, 1: array<string, mixed>}|null
     */
    private function tell(string $serverId, array $payload): ?array
    {
        if (isset($this->unreachable[$serverId])) {
            return null;
        }
        try {
            $peer = $this->trustedPeer($serverId);
            if ($peer === null) {
                $this->unreachable[$serverId] = true;

                return null;
            }
            $response = $this->client->post((string) $peer->url, self::WIRE_PATH, $payload);
            $body = $response->json();

            return [$response->status(), is_array($body) ? $body : []];
        } catch (\Throwable) {
            $this->unreachable[$serverId] = true;

            return null;
        }
    }

    // ── Handles ──────────────────────────────────────────────────────────────────────────────

    /** The handles this person discloses in this exchange, read now. */
    private function handlesFor(object $row): array
    {
        return $this->card->handlesOf((string) $row->user_id, $this->listOf($row->my_kinds));
    }

    /** The current set of this side, sealed to the other node's key, or null when it has no key. */
    private function seal(object $row): ?string
    {
        $peer = $this->trustedPeer((string) $row->peer_server_id);
        if ($peer === null || trim((string) $peer->public_key) === '') {
            return null;
        }
        $set = ['to' => (string) $row->peer_server_id, 'wire_id' => (string) $row->wire_id, 'seq' => max(1, (int) $row->my_seq),
            'handles' => array_slice($this->handlesFor($row), 0, self::MAX_HANDLES)];
        try {
            return InstanceIdentityService::sealTo((string) $peer->public_key, (string) json_encode($set, self::JSON));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Opens a sealed set sent to this node for this exchange. Null when it is not for this node,
     * not for this exchange, or not readable.
     *
     * @return array{seq: int, handles: list<array{kind: string, label: string, value: string}>}|null
     */
    private function open(object $row, string $sealed): ?array
    {
        if ($sealed === '' || strlen($sealed) > self::MAX_SEALED) {
            return null;
        }
        try {
            $set = json_decode($this->identity->openSealed($sealed), true, 8);
        } catch (\Throwable) {
            return null;
        }
        if (! is_array($set) || ($set['to'] ?? null) !== $this->identity->serverId() || ($set['wire_id'] ?? null) !== (string) $row->wire_id) {
            return null;
        }
        $seq = filter_var($set['seq'] ?? null, FILTER_VALIDATE_INT);
        if ($seq === false || $seq < 1 || ! is_array($set['handles'] ?? null)) {
            return null;
        }
        $handles = [];
        foreach (array_slice($set['handles'], 0, self::MAX_HANDLES) as $h) {
            if (! is_array($h) || ! is_string($h['kind'] ?? null) || ! is_string($h['value'] ?? null)) {
                continue;
            }
            $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $h['value']));
            if ($value === '' || mb_strlen($value) > 500 || ! in_array($h['kind'], ProfileCard::handleKinds(), true)) {
                continue;
            }
            $label = is_string($h['label'] ?? null) ? trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $h['label'])) : '';
            $handles[] = ['kind' => $h['kind'], 'label' => mb_substr($label, 0, 80), 'value' => $value];
        }

        return ['seq' => (int) $seq, 'handles' => $handles];
    }

    /**
     * Keeps a set of the other side's handles and writes the contact card. Only the kinds the other
     * side said it discloses are kept. A set older than the one held changes nothing.
     */
    private function take(object $row, array $set): void
    {
        if ($set['seq'] <= (int) $row->their_seq) {
            return;
        }
        $allowed = $this->listOf($row->their_kinds);
        $handles = array_values(array_filter($set['handles'], fn ($h) => in_array($h['kind'], $allowed, true)));
        $changed = DB::table(self::TABLE)->where('id', $row->id)->where('their_seq', '<', $set['seq'])->where('status', 'active')
            ->update(['received' => json_encode($handles, self::JSON), 'their_seq' => $set['seq'], 'updated_at' => now()]);
        if ($changed === 1) {
            $this->writeContact(DB::table(self::TABLE)->where('id', $row->id)->first(), $handles);
        }
    }

    /** Writes the contact card of an active exchange in the person's contacts, marked "from <person>". */
    private function writeContact(object $row, array $handles): void
    {
        if (! Schema::hasTable('crm_contacts')) {
            return;
        }
        $first = function (string $kind) use ($handles): ?string {
            foreach ($handles as $h) {
                if ($h['kind'] === $kind) {
                    return $h['value'];
                }
            }

            return null;
        };
        $mail = $first('mail');
        $phone = $first('phone');
        $values = [
            'name' => mb_substr((string) $row->other_name, 0, 160),
            'email' => $mail !== null && filter_var($mail, FILTER_VALIDATE_EMAIL) ? mb_substr($mail, 0, 255) : null,
            'phone' => $phone !== null ? mb_substr($phone, 0, 40) : null,
            'tags' => json_encode(['exchange']),
            'updated_at' => now(),
        ];
        if (Schema::hasColumn('crm_contacts', 'copied_from_label')) {
            $values['copied_from_label'] = mb_substr(__('from :name', ['name' => $row->other_name]), 0, 200);
        }
        // Every disclosed handle stays on the card: chat and outside links too, not only one mail and one phone.
        if (Schema::hasColumn('crm_contacts', 'handles')) {
            $values['handles'] = json_encode(array_values($handles), self::JSON);
        }
        $uid = (string) $row->user_id;
        $contactId = $row->contact_id !== null ? (string) $row->contact_id
            : DB::table('crm_contacts')->where('user_id', $uid)->where('external_source', 'exchange')->where('external_id', (string) $row->wire_id)->value('id');
        if ($contactId !== null && DB::table('crm_contacts')->where('id', $contactId)->where('user_id', $uid)->exists()) {
            DB::table('crm_contacts')->where('id', $contactId)->update($values + ['deleted_at' => null]);
            $act = 'changed';
        } else {
            $contactId = (string) Str::uuid();
            DB::table('crm_contacts')->insert($values + ['id' => $contactId, 'user_id' => $uid, 'external_source' => 'exchange',
                'external_id' => (string) $row->wire_id, 'created_at' => now()]);
            $act = 'added';
        }
        DB::table(self::TABLE)->where('id', $row->id)->update(['contact_id' => $contactId]);
        $this->changed($uid, (string) $contactId, $act);
    }

    /** Ends an exchange on this node: the received handles and the contact card are removed. */
    private function endHere(?object $row, string $side): void
    {
        if ($row === null) {
            return;
        }
        if ($row->contact_id !== null && Schema::hasTable('crm_contacts')) {
            DB::table('crm_contacts')->where('id', $row->contact_id)->where('user_id', $row->user_id)->delete();
            $this->changed((string) $row->user_id, (string) $row->contact_id, 'removed');
        }
        DB::table(self::TABLE)->where('id', $row->id)->whereIn('status', self::OPEN)->update([
            'status' => 'ended', 'ended_side' => $side, 'ended_at' => now(), 'updated_at' => now(),
        ]);
        DB::table(self::TABLE)->where('id', $row->id)->update(['received' => null, 'contact_id' => null]);
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /** The person on this node who stands on an active person link to another node, or null. */
    private function personOf(object $link): ?string
    {
        if ($link->kind !== 'person' || $link->status !== 'active' || $link->peer_server_id === null) {
            return null;
        }
        $id = match ((string) $link->direction) {
            'outgoing' => $link->requester_user_id,
            'incoming' => $link->target_id,
            default => null,
        };

        return $id !== null ? (string) $id : null;
    }

    /** The name of the person on the other end of a link. */
    private function otherName(object $link): string
    {
        $name = $link->direction === 'outgoing' ? $link->target_label : $link->requester_name;

        return mb_substr(trim((string) $name) !== '' ? (string) $name : (string) ($link->peer_name ?? ''), 0, 160);
    }

    /** Does the link of this exchange still stand, for the same person? */
    private function linkStands(object $row): bool
    {
        $link = DB::table('peer_links')->where('id', $row->link_id)->first();

        return $link !== null && $this->personOf($link) === (string) $row->user_id && (string) $link->peer_server_id === (string) $row->peer_server_id;
    }

    private function mine(User $by, string $id): ?object
    {
        if (! $this->ready() || ! Str::isUuid($id)) {
            return null;
        }

        return DB::table(self::TABLE)->where('id', $id)->where('user_id', (string) $by->id)->first();
    }

    /** The name this person goes by in an exchange. */
    private function nameOf(string $userId): string
    {
        $user = User::query()->whereKey($userId)->first();

        return $user !== null ? mb_substr((string) (($user->display_name ?? null) ?: $user->name), 0, 160) : '';
    }

    /** @return list<string> the known kinds, once each, in the fixed order */
    private function cleanKinds(array $kinds): array
    {
        return array_values(array_intersect(ProfileCard::handleKinds(), array_filter($kinds, 'is_string')));
    }

    private function hashOf(array $handles): string
    {
        return hash('sha256', (string) json_encode($handles, self::JSON));
    }

    private function listOf(mixed $value): array
    {
        $list = is_string($value) ? json_decode($value, true) : $value;

        return is_array($list) ? array_values($list) : [];
    }

    private function trustedPeer(string $serverId): ?FederationPeer
    {
        if (! $this->federationOn() || ! Str::isUuid($serverId)) {
            return null;
        }
        $peer = FederationPeer::query()->where('server_id', $serverId)->first();

        return $peer !== null && in_array($peer->status, self::TRUSTED, true) && trim((string) $peer->url) !== '' ? $peer : null;
    }

    private function peerReachable(string $serverId): bool
    {
        return $this->trustedPeer($serverId) !== null;
    }

    private function federationOn(): bool
    {
        if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', 'federation_enabled')) {
            return false;
        }

        return (bool) DB::table('instance_settings')->whereNull('deleted_at')->value('federation_enabled');
    }

    private function changed(string $userId, string $contactId, string $act): void
    {
        try {
            app(\App\Services\Personal\ChangeFeed::class)->record($userId, 'contact', $contactId, $act);
        } catch (\Throwable) {
            // The list of changes is a convenience for other screens. It never stops the exchange.
        }
    }
}
