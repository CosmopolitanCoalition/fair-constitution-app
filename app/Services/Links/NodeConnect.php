<?php

namespace App\Services\Links;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\PeerService;
use App\Services\Node\BoxAddress;
use App\Services\Node\ReachDocument;
use App\Services\Node\SelfAddress;
use App\Support\InstanceClass;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0614 - connect this node to another node, with a fingerprint check.
 *
 * 1. The owner of this node enters the address of another node. This node reads the signed
 *    "where to reach me" document of that node (ReachDocument) within a short wait. The document
 *    carries the node id and the public key, and it is signed with that key.
 * 2. This node sends a signed request to the other node. Both nodes now hold one row with the
 *    same wire_id, the key of the other node, and the same fingerprint.
 * 3. The fingerprint is made from BOTH public keys in a fixed order, so both nodes show the same
 *    digits. The owners read them to each other and each one confirms, or refuses.
 * 4. The other node becomes a known node (a trusted federation_peers row, made by PeerService)
 *    only when both owners confirmed. A refusal, a key that changed or digits that do not match
 *    end the request and make no known-node row.
 *
 * After that, join requests (JoinLinks) can travel between the two nodes.
 *
 * Every message carries the sender's public key and is signed with it. On a request the
 * signature proves the sender holds the key. On every later message the key must be the one this
 * node stored with the request. The answer to a confirmation carries a signed proof, so a node
 * behind a router learns that the other owner confirmed when it asks.
 *
 * Methods that change something return null when they succeed, or one plain sentence that says
 * why they did not.
 */
class NodeConnect
{
    /** The path on the other node that takes every connect message. */
    public const WIRE_PATH = '/api/federation/node-connect';

    /** The label mixed into the fingerprint, so these digits never match a digest made for another purpose. */
    private const FINGERPRINT_LABEL = "cga-node-link-v1\0";

    /** The reasons a request ends without a link. */
    public const REASONS = ['refused', 'mismatch', 'key_changed', 'not_found', 'other_class', 'replaced'];

    private const LIST_LIMIT = 50;

    /**
     * The most requests from other nodes this node keeps when its owner has not confirmed them.
     * A node that is not known yet can send a request, so the older ones beyond this count go.
     */
    private const KEPT_INCOMING = 100;

    public function __construct(
        private readonly InstanceIdentityService $identity,
        private readonly FederationClient $client,
        private readonly ReachDocument $reach,
    ) {}

    /** True when this node holds the table. A box before its database update has none. */
    public function ready(): bool
    {
        return Schema::hasTable('node_connections') && Schema::hasTable('federation_peers');
    }

    // ── The fingerprint ──────────────────────────────────────────────────────────────────────

    /**
     * The short fingerprint of two public keys: six groups of four digits. The keys are put in
     * a fixed order first (the smaller byte string first), so both nodes get the same digits
     * whichever node computes them. Returns null when a key is not a valid public key.
     */
    public static function fingerprint(string $keyA, string $keyB): ?string
    {
        $a = self::rawKey($keyA);
        $b = self::rawKey($keyB);
        if ($a === null || $b === null) {
            return null;
        }
        [$first, $second] = strcmp($a, $b) <= 0 ? [$a, $b] : [$b, $a];
        $digest = hash('sha256', self::FINGERPRINT_LABEL.$first.$second, true);
        $groups = [];
        for ($i = 0; $i < 6; $i++) {
            $n = (ord($digest[2 * $i]) << 8) | ord($digest[2 * $i + 1]);
            $groups[] = str_pad((string) ($n % 10000), 4, '0', STR_PAD_LEFT);
        }

        return implode(' ', $groups);
    }

    /** The raw bytes of a base64 public key, or null when the text is not a public key. */
    private static function rawKey(string $b64): ?string
    {
        if ($b64 === '' || strlen($b64) > 100) {
            return null;
        }
        try {
            $raw = sodium_base642bin($b64, SODIUM_BASE64_VARIANT_ORIGINAL);
        } catch (\Throwable) {
            return null;
        }

        return strlen($raw) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $raw : null;
    }

    /** The text a node signs to prove that its owner confirmed this request. */
    public static function proofText(string $wireId, string $fingerprint, string $signerServerId): string
    {
        return "cga-node-connect\nconfirmed\n".strtolower($wireId)."\n".$fingerprint."\n".strtolower($signerServerId);
    }

    // ── What the page shows ──────────────────────────────────────────────────────────────────

    /** The requests of this node, newest first, and what this person may do with each. */
    public function view(bool $operator): array
    {
        $out = [
            'ready' => $this->ready(), 'enabled' => false, 'operator' => $operator,
            'this_box' => ['address' => $this->selfUrl(), 'name' => $this->reach->treeName()], 'connections' => [],
        ];
        if (! $out['ready']) {
            return $out;
        }
        $out['enabled'] = $this->federationOn();
        $out['connections'] = DB::table('node_connections')->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get()
            ->map(fn ($r) => $this->shape($r, $operator))->values()->all();

        return $out;
    }

    private function shape(object $r, bool $operator): array
    {
        $pending = $r->status === 'pending';

        return [
            'id' => $r->id, 'direction' => $r->direction, 'node' => (string) ($r->peer_name ?: $r->peer_url ?: $r->peer_server_id),
            'address' => $r->peer_url, 'fingerprint' => $r->fingerprint, 'status' => $r->status,
            'confirmed_here' => $r->confirmed_here_at !== null, 'confirmed_by' => $r->confirmed_by_name,
            'confirmed_there' => $r->confirmed_there_at !== null,
            'refused_side' => $r->refused_side, 'reason' => $r->reason,
            'at' => self::iso($r->created_at), 'decided_at' => self::iso($r->decided_at), 'not_told' => $r->owed !== null,
            'can_confirm' => $operator && $pending && $r->confirmed_here_at === null && $r->owed !== 'request',
            'can_refuse' => $operator && $pending,
            'can_resend' => $operator && ($r->owed !== null || ($pending && $r->confirmed_here_at !== null)),
        ];
    }

    /** One request as the page shows it, or null (lane start-point, S3: the first-start screen reads its own request). */
    public function one(string $id, bool $operator): ?array
    {
        $row = $this->row($id);

        return $row === null ? null : $this->shape($row, $operator);
    }

    // ── Actions of the owner ─────────────────────────────────────────────────────────────────

    /** The owner allows links to other nodes. The node makes its key when it has none. */
    public function allow(bool $operator): ?string
    {
        if (! $operator) {
            return __('Only the owner of this box can do this.');
        }
        try {
            $this->identity->ensureIdentity();
            $this->identity->setEnabled(true);
            $this->reach->forgetEnvelope();
        } catch (\Throwable) {
            return __('This box could not make its key. Ask for help with the setup of this box.');
        }

        return null;
    }

    /**
     * The owner enters the address of another node. This node reads its document and sends the request.
     * $by is null only on the first-start screen of a box that has no account yet (lane start-point, S3):
     * the first visitor of such a box holds the owner's rights, so the caller passes $operator true.
     */
    public function start(?User $by, bool $operator, string $address): ?string
    {
        if (! $operator) {
            return __('Only the owner of this box can connect it to another box.');
        }
        if (! $this->ready()) {
            return __('This box is not ready for links yet.');
        }
        if (! $this->federationOn()) {
            return __('Links to other boxes are switched off on this box. Switch them on first.');
        }
        $base = self::baseUrl($address);
        if ($base === null) {
            return __('Enter an address such as https://box.example.org.');
        }

        try {
            $response = $this->client->get($base, ReachDocument::WELL_KNOWN_PATH, [], $this->waitSeconds());
        } catch (\Throwable) {
            return __('No box answered at that address. Check the address and try again.');
        }
        if (! $response->successful()) {
            return __('No box answered at that address, or it does not allow links. Check the address and try again.');
        }
        $envelope = $response->json();
        $doc = is_array($envelope) && is_string($envelope['payload'] ?? null) ? json_decode($envelope['payload'], true) : null;
        $serverId = is_array($doc) && is_string($doc['server_id'] ?? null) ? $doc['server_id'] : '';
        $key = is_array($doc) && is_string($doc['public_key'] ?? null) ? $doc['public_key'] : '';
        if (! Str::isUuid($serverId) || self::rawKey($key) === null) {
            return __('The answer at that address is not a box of this kind.');
        }
        // The document must be signed with the key it carries, and still be in date.
        $opened = $this->reach->open($envelope, $serverId, $key);
        if ($opened['document'] === null) {
            return __('The answer at that address did not pass the check. Nothing was saved.');
        }
        $serverId = strtolower($serverId);
        $mine = $this->identity->publicKey();
        if ($serverId === strtolower($this->identity->serverId()) || $key === $mine) {
            return __('That address is this box.');
        }
        // A waiting request under another key (a node that only claims this id) does not block the owner.
        if (DB::table('node_connections')->where('peer_server_id', $serverId)->where('status', 'pending')
            ->where(fn ($q) => $q->where('direction', 'outgoing')->orWhere('peer_public_key', $key))->exists()) {
            return __('A request to that box is already waiting. Compare the numbers below.');
        }
        $known = FederationPeer::query()->where('server_id', $serverId)->first();
        if ($known !== null && $known->isTrusted() && (string) $known->public_key === $key) {
            return __('This box already knows that box.');
        }
        $fingerprint = self::fingerprint($mine, $key);
        if ($fingerprint === null) {
            return __('This box has no key yet. Switch on links to other boxes first.');
        }

        $id = (string) Str::uuid();
        DB::table('node_connections')->insert([
            'id' => $id, 'wire_id' => $id, 'direction' => 'outgoing', 'peer_server_id' => $serverId,
            'peer_name' => mb_substr((string) ($opened['document']['name'] ?: parse_url($base, PHP_URL_HOST) ?: $base), 0, 160),
            'peer_url' => $base, 'peer_public_key' => $key, 'fingerprint' => $fingerprint, 'status' => 'pending',
            'started_by_user_id' => $by !== null ? (string) $by->id : null, 'owed' => 'request', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->deliver($id);

        $row = DB::table('node_connections')->where('id', $id)->first();
        if ($row !== null && $row->status === 'refused') {
            return $row->reason === 'other_class'
                ? __('That box is a different kind of box (a demo and a real box do not link). Nothing was saved there.')
                : __('The other box did not take the request.');
        }
        if ($row !== null && $row->owed === 'request') {
            return __('The other box did not take the request yet. The request is saved. Press Send again later.');
        }

        return null;
    }

    /**
     * The owner says the digits match. The link starts when the other owner has said the same.
     * $by is null only on the first-start screen of a box that has no account yet (see start()).
     */
    public function confirm(?User $by, bool $operator, string $id): ?string
    {
        $row = $this->row($id);
        if ($row === null || ! $operator) {
            return __('Only the owner of this box can confirm.');
        }
        if ($row->status !== 'pending') {
            return __('This request is already decided.');
        }
        if ($row->owed === 'request') {
            return __('The other box has not received the request yet. Press Send again first.');
        }
        // The digits are made again from the key this node holds now. A key that changed gives other digits.
        if (self::fingerprint($this->identity->publicKey(), (string) $row->peer_public_key) !== $row->fingerprint) {
            $this->close($row, 'here', 'key_changed', 'refuse');
            $this->deliver((string) $row->id);

            return __('The key of this box changed, so the numbers changed. Start again.');
        }
        $changed = DB::table('node_connections')->where('id', $row->id)->where('status', 'pending')->whereNull('confirmed_here_at')->update([
            'confirmed_here_at' => now(), 'confirmed_by_user_id' => $by !== null ? (string) $by->id : null,
            'confirmed_by_name' => $by !== null ? mb_substr((string) (($by->display_name ?? null) ?: $by->name), 0, 160) : null,
            'owed' => 'confirm', 'updated_at' => now(),
        ]);
        if ($changed !== 1) {
            return __('You already confirmed this request.');
        }
        $this->approveIfBoth((string) $row->id);
        JoinAlerts::endAnswered();
        $this->deliver((string) $row->id);

        return null;
    }

    /** The owner refuses, or says the digits do not match. No known-node row is made. */
    public function refuse(bool $operator, string $id, bool $mismatch): ?string
    {
        $row = $this->row($id);
        if ($row === null || ! $operator) {
            return __('Only the owner of this box can refuse.');
        }
        if ($row->status !== 'pending') {
            return __('This request is already decided.');
        }
        if (! $this->close($row, 'here', $mismatch ? 'mismatch' : 'refused', 'refuse')) {
            return __('This request is already decided.');
        }
        $this->deliver((string) $row->id);

        return null;
    }

    /** Sends the owed message again, or asks the other node again whether its owner confirmed. */
    public function resend(bool $operator, string $id): ?string
    {
        $row = $this->row($id);
        if ($row === null || ! $operator) {
            return __('Only the owner of this box can do this.');
        }
        if ($row->owed === null) {
            if ($row->status !== 'pending' || $row->confirmed_here_at === null) {
                return __('Nothing waits to be sent.');
            }
            DB::table('node_connections')->where('id', $row->id)->update(['owed' => 'confirm', 'updated_at' => now()]);
        }

        return $this->deliver((string) $row->id) ? null : __('The other box did not answer. Try again later.');
    }

    // ── Lane join (W-0780): the connect half of a setup step that links a box and then asks to join ──

    /**
     * Where the connect half of a chained setup page stands. The newest request to $address (or,
     * with no address, the newest outgoing or incoming request that is not refused) decides it:
     *
     *   connect  no request yet, or the last one ended without a link: type the address
     *   confirm  a request waits: compare the digits and confirm
     *   join     the link exists and the other node is a known node: the join half comes next
     *
     * Reads only. The page asks again after each action, so each half resumes where it stopped.
     *
     * @return array{half: string, links_on: bool, operator: bool, address: ?string, this_box: string, connection: ?array, peer_id: ?string, peer_name: ?string}
     */
    public function chain(bool $operator, ?string $address = null): array
    {
        $base = $address !== null && trim($address) !== '' ? self::baseUrl($address) : null;
        $out = ['half' => 'connect', 'links_on' => false, 'operator' => $operator, 'address' => $base,
            'this_box' => $this->selfUrl(), 'connection' => null, 'peer_id' => null, 'peer_name' => null];
        if (! $this->ready()) {
            return $out;
        }
        $out['links_on'] = $this->federationOn();
        $q = DB::table('node_connections')->where('status', '!=', 'refused');
        $row = $base !== null
            ? (clone $q)->where('peer_url', $base)->orderByDesc('created_at')->first()
            : (clone $q)->orderByDesc('created_at')->first();
        if ($row === null) {
            return $out;
        }
        $out['connection'] = $this->shape($row, $operator);
        $out['address'] = $out['address'] ?? ($row->peer_url !== null ? (string) $row->peer_url : null);
        if ($row->status === 'pending') {
            $out['half'] = 'confirm';

            return $out;
        }
        $peer = FederationPeer::query()->where('server_id', strtolower((string) $row->peer_server_id))->first();
        if ($peer !== null && $peer->isTrusted()) {
            $out['half'] = 'join';
            $out['peer_id'] = (string) $peer->id;
            $out['peer_name'] = (string) ($peer->name ?: $peer->url ?: $row->peer_name);
        }

        return $out;
    }

    // ── Messages from another node ───────────────────────────────────────────────────────────

    /**
     * Takes one connect message. The middleware already checked that the request is signed with
     * the public key in the body. $senderId is the node id in the signed headers.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function receive(string $senderId, array $body): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        $wire = strtolower((string) ($body['wire_id'] ?? ''));
        $sender = strtolower(trim($senderId));
        $key = (string) ($body['public_key'] ?? '');
        if (! Str::isUuid($wire) || ! Str::isUuid($sender) || strtolower((string) ($body['server_id'] ?? '')) !== $sender || self::rawKey($key) === null) {
            return [422, ['state' => 'invalid']];
        }
        if ($sender === strtolower($this->identity->serverId())) {
            return [422, ['state' => 'invalid']];
        }

        return match ((string) ($body['type'] ?? '')) {
            'request' => $this->receiveRequest($sender, $wire, $key, $body),
            'confirm' => $this->receiveConfirm($sender, $wire, $key, $body),
            'refuse' => $this->receiveRefuse($sender, $wire, $key, $body),
            default => [422, ['state' => 'invalid']],
        };
    }

    private function receiveRequest(string $sender, string $wire, string $key, array $body): array
    {
        $existing = DB::table('node_connections')->where('wire_id', $wire)->first();
        if ($existing !== null) {
            // The same request again makes no second row.
            return $existing->direction === 'incoming' && (string) $existing->peer_server_id === $sender && (string) $existing->peer_public_key === $key
                ? [200, ['state' => $existing->status]]
                : [409, ['state' => 'conflict']];
        }
        // A demo node links only with demo nodes, and a real node only with real nodes.
        if (! InstanceClass::federatesWith($body['instance_class'] ?? null)) {
            return [403, ['state' => 'other_class']];
        }
        $fingerprint = self::fingerprint($this->identity->publicKey(), $key);
        if ($fingerprint === null) {
            return [503, ['state' => 'not_ready']];
        }
        // An older waiting request from the same node under the same key ends. The newest one is the
        // one the owners compare. A request this node sent, or one under another key, stays: the
        // sender id alone is not proof, so it must not end a request of the real node.
        foreach (DB::table('node_connections')->where('peer_server_id', $sender)->where('direction', 'incoming')
            ->where('peer_public_key', $key)->where('status', 'pending')->limit(20)->get() as $old) {
            $this->close($old, 'there', 'replaced', null);
        }
        $url = is_string($body['url'] ?? null) ? self::baseUrl($body['url']) : null;
        $name = mb_substr(trim((string) ($body['name'] ?? '')), 0, 160);
        try {
            DB::table('node_connections')->insert([
                'id' => (string) Str::uuid(), 'wire_id' => $wire, 'direction' => 'incoming', 'peer_server_id' => $sender,
                'peer_name' => $name !== '' ? $name : ($url !== null ? (string) parse_url($url, PHP_URL_HOST) : null),
                'peer_url' => $url, 'peer_public_key' => $key, 'fingerprint' => $fingerprint, 'status' => 'pending',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // The same message arrived twice at the same moment. The first one made the row.
            if (! DB::table('node_connections')->where('wire_id', $wire)->where('peer_server_id', $sender)->exists()) {
                throw $e;
            }
        }
        $this->pruneIncoming();
        JoinAlerts::connection($wire);

        return [200, ['state' => 'pending']];
    }

    private function receiveConfirm(string $sender, string $wire, string $key, array $body): array
    {
        $row = DB::table('node_connections')->where('wire_id', $wire)->where('peer_server_id', $sender)->first();
        if ($row === null) {
            return [404, ['state' => 'not_found']];
        }
        if ($row->status !== 'pending') {
            return [200, $this->answerFor($row)];
        }
        // The key must be the one this node stored with the request. A changed key ends the request.
        if ((string) $row->peer_public_key !== $key) {
            $this->close($row, 'there', 'key_changed', null);

            return [409, ['state' => 'refused', 'reason' => 'key_changed']];
        }
        // Both nodes must hold the same digits, made from the keys they hold now.
        $now = self::fingerprint($this->identity->publicKey(), $key);
        if ((string) ($body['fingerprint'] ?? '') !== $row->fingerprint || $now !== $row->fingerprint) {
            $this->close($row, 'there', 'mismatch', null);

            return [409, ['state' => 'refused', 'reason' => 'mismatch']];
        }
        DB::table('node_connections')->where('id', $row->id)->where('status', 'pending')->whereNull('confirmed_there_at')
            ->update(['confirmed_there_at' => now(), 'updated_at' => now()]);
        $this->approveIfBoth((string) $row->id);

        return [200, $this->answerFor(DB::table('node_connections')->where('id', $row->id)->first())];
    }

    private function receiveRefuse(string $sender, string $wire, string $key, array $body): array
    {
        $row = DB::table('node_connections')->where('wire_id', $wire)->where('peer_server_id', $sender)->first();
        if ($row === null) {
            return [404, ['state' => 'not_found']];
        }
        if ((string) $row->peer_public_key !== $key) {
            // A refusal under another key is not from the node that asked. It changes nothing.
            return [409, ['state' => 'conflict']];
        }
        $reason = in_array($body['reason'] ?? null, self::REASONS, true) ? (string) $body['reason'] : 'refused';
        $this->close($row, 'there', $reason, null);

        return [200, ['state' => (string) DB::table('node_connections')->where('id', $row->id)->value('status')]];
    }

    /**
     * Keeps the table small. Any node can send a request before it is known, so the requests that
     * the owner of this node never confirmed are kept only up to a fixed count, newest first.
     */
    private function pruneIncoming(): void
    {
        $old = DB::table('node_connections')->where('direction', 'incoming')->whereNull('confirmed_here_at')
            ->where('status', '!=', 'approved')->orderByDesc('created_at')->orderByDesc('id')
            ->offset(self::KEPT_INCOMING)->limit(200)->pluck('id')->all();
        if ($old !== []) {
            DB::table('node_connections')->whereIn('id', $old)->whereNull('confirmed_here_at')->where('status', '!=', 'approved')->delete();
        }
    }

    /** The answer to a confirmation: the state, and a signed proof when the owner of this node has confirmed. */
    private function answerFor(object $row): array
    {
        $answer = ['state' => (string) $row->status];
        if ($row->confirmed_here_at !== null && $row->status !== 'refused') {
            $answer['confirmed'] = true;
            $answer['proof'] = $this->identity->sign(self::proofText((string) $row->wire_id, (string) $row->fingerprint, $this->identity->serverId()));
        }

        return $answer;
    }

    // ── Delivery to the other node ───────────────────────────────────────────────────────────

    /** Delivers the message a row owes. True when the other node has it. */
    private function deliver(string $id): bool
    {
        $row = $this->row($id);
        if ($row === null || $row->owed === null || ! $this->federationOn()) {
            return false;
        }
        $url = trim((string) $row->peer_url);
        if ($url === '') {
            // The other node gave no address. It learns the answer when it asks again.
            return false;
        }
        $mine = ['wire_id' => $row->wire_id, 'server_id' => $this->identity->serverId(), 'public_key' => $this->identity->publicKey()];
        $payload = match ($row->owed) {
            'request' => ['type' => 'request'] + $mine + [
                'name' => $this->nodeName(), 'url' => $this->selfUrl(), 'instance_class' => InstanceClass::current(),
            ],
            'confirm' => ['type' => 'confirm'] + $mine + ['fingerprint' => $row->fingerprint],
            'refuse' => ['type' => 'refuse'] + $mine + ['reason' => (string) ($row->reason ?? 'refused')],
            default => null,
        };
        if ($payload === null) {
            return false;
        }
        $answer = $this->tell($url, $payload);
        if ($answer === null) {
            DB::table('node_connections')->where('id', $id)->whereNotNull('owed')->update(['updated_at' => now()]);

            return false;
        }
        [$status, $json] = $answer;
        $state = is_string($json['state'] ?? null) ? $json['state'] : '';

        if ($row->owed === 'request') {
            if ($status >= 200 && $status < 300 && $state === 'pending') {
                DB::table('node_connections')->where('id', $id)->where('owed', 'request')->update(['owed' => null, 'updated_at' => now()]);

                return true;
            }
            if (in_array($state, ['other_class', 'invalid', 'conflict'], true)) {
                $this->close($row, 'there', $state === 'other_class' ? 'other_class' : 'refused', null);

                return true;
            }

            return false;
        }
        if ($row->owed === 'confirm') {
            if ($state === 'refused' || $state === 'not_found') {
                $reason = in_array($json['reason'] ?? null, self::REASONS, true) ? (string) $json['reason'] : ($state === 'not_found' ? 'not_found' : 'refused');
                $this->close($row, 'there', $reason, null);

                return true;
            }
            if ($status < 200 || $status >= 300) {
                return false;
            }
            DB::table('node_connections')->where('id', $id)->where('owed', 'confirm')->update(['owed' => null, 'updated_at' => now()]);
            // A signed proof says the other owner confirmed too. It is checked with the key stored for that node.
            $proof = is_string($json['proof'] ?? null) ? $json['proof'] : '';
            if ($proof !== '' && InstanceIdentityService::verify((string) $row->peer_public_key, self::proofText((string) $row->wire_id, (string) $row->fingerprint, (string) $row->peer_server_id), $proof)) {
                DB::table('node_connections')->where('id', $id)->where('status', 'pending')->whereNull('confirmed_there_at')
                    ->update(['confirmed_there_at' => now(), 'updated_at' => now()]);
                $this->approveIfBoth($id);
            }

            return true;
        }
        // A refusal: the other node has it, or holds no such request.
        if (($status >= 200 && $status < 300) || $state === 'not_found') {
            DB::table('node_connections')->where('id', $id)->where('owed', 'refuse')->update(['owed' => null, 'updated_at' => now()]);

            return true;
        }

        return false;
    }

    /**
     * Posts one signed message to the other node within a short wait. The node is not known yet,
     * so the message goes to the address stored with the request. Returns the HTTP status and the
     * answer, or null when the node was not reached.
     *
     * @return array{0: int, 1: array<string, mixed>}|null
     */
    private function tell(string $baseUrl, array $payload): ?array
    {
        try {
            $body = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $at = now()->timestamp;
            $url = rtrim($baseUrl, '/').self::WIRE_PATH;
            $request = Http::withHeaders([
                'X-Federation-Server-Id' => $this->identity->serverId(),
                'X-Federation-Timestamp' => (string) $at,
                'X-Federation-Signature' => $this->identity->sign(FederationClient::signingString('POST', self::WIRE_PATH, $at, $body)),
            ])->timeout($this->waitSeconds())->acceptJson();
            // The same proxy rule as every other message between nodes (an .onion address, or a set proxy).
            $proxy = $this->client->proxyFor($url);
            if ($proxy !== null) {
                $request = $request->withOptions(['proxy' => $proxy]);
            }
            $response = $request->withBody($body, 'application/json')->post($url);
            $json = $response->json();

            return [$response->status(), is_array($json) ? $json : []];
        } catch (\Throwable) {
            return null;
        }
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /**
     * Makes the other node a known node when both owners confirmed. The request turns approved
     * and the trusted peer row is made in the same step. PeerService is the one owner of that row.
     */
    private function approveIfBoth(string $id): void
    {
        DB::transaction(function () use ($id) {
            $changed = DB::table('node_connections')->where('id', $id)->where('status', 'pending')
                ->whereNotNull('confirmed_here_at')->whereNotNull('confirmed_there_at')
                ->update(['status' => 'approved', 'decided_at' => now(), 'updated_at' => now()]);
            if ($changed !== 1) {
                return;
            }
            $row = DB::table('node_connections')->where('id', $id)->first();
            app(PeerService::class)->upsertTrustedPeer((string) $row->peer_server_id, (string) $row->peer_public_key, [
                'name' => $row->peer_name, 'url' => $row->peer_url ?? '',
            ], FederationPeer::RELATION_SOVEREIGN, 'connected');
        });
        $this->reach->forgetEnvelope();
    }

    /** Ends a waiting request with a reason. $owed names the message the other node still needs. True when it changed. */
    private function close(object $row, string $side, string $reason, ?string $owed): bool
    {
        return DB::table('node_connections')->where('id', $row->id)->where('status', 'pending')->update([
            'status' => 'refused', 'refused_side' => $side, 'reason' => $reason, 'decided_at' => now(),
            'owed' => $owed, 'updated_at' => now(),
        ]) === 1;
    }

    private function row(string $id): ?object
    {
        return Str::isUuid($id) && $this->ready() ? DB::table('node_connections')->where('id', $id)->first() : null;
    }

    /**
     * The base address of a node from what the owner typed. A missing scheme means https. Only
     * http and https are taken. A user name or a password in the address is refused.
     */
    public static function baseUrl(string $address): ?string
    {
        $a = trim($address);
        if ($a === '' || strlen($a) > 300) {
            return null;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $a) !== 1) {
            $a = 'https://'.$a;
        }
        $p = parse_url($a);
        if (! is_array($p) || ! isset($p['host']) || $p['host'] === '' || isset($p['user']) || isset($p['pass'])) {
            return null;
        }
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $port = isset($p['port']) ? ':'.(int) $p['port'] : '';
        $path = rtrim((string) ($p['path'] ?? ''), '/');

        return $scheme.'://'.strtolower((string) $p['host']).$port.$path;
    }

    /** A stored time as ISO 8601 text, so every browser reads it. Null stays null. */
    private static function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return \Illuminate\Support\Carbon::parse((string) $value)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    /** How long this node waits for the other node, in seconds. */
    private function waitSeconds(): int
    {
        return max(2, min(30, (int) config('cga.connect.wait_seconds', 8)));
    }

    /**
     * The address this node states to the other node. Lane join (W-0777): the saved reach address
     * first, then the address in the settings file (both through SelfAddress::url()), then the box
     * home-network address the installer wrote (BoxAddress::lan()), then the application address
     * (config app.url). Never the host of a page request: BoxAddress::base() is not used here,
     * because with no request it falls back to url('/'), which follows the page host.
     */
    private function selfUrl(): string
    {
        $url = trim((string) SelfAddress::url());
        if ($url === '') {
            $url = (string) (BoxAddress::lan() ?? '');
        }
        if ($url === '') {
            $url = trim((string) config('app.url'));
        }

        return rtrim($url, '/');
    }

    private function nodeName(): string
    {
        $name = Schema::hasTable('instance_settings') ? (string) DB::table('instance_settings')->whereNull('deleted_at')->value('instance_name') : '';

        return mb_substr(trim($name) !== '' ? trim($name) : ($this->reach->treeName() ?? ''), 0, 160);
    }

    private function federationOn(): bool
    {
        try {
            return $this->identity->isEnabled();
        } catch (\Throwable) {
            return false;
        }
    }
}
