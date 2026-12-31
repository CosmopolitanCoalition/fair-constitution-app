<?php

namespace App\Services\Federation;

use App\Exceptions\Federation\CrossClassPeeringException;
use App\Models\FederationPeer;
use App\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use App\Support\GameMode;
use App\Support\InstanceClass;

/**
 * Federation peer lifecycle (Phase F, WF-JUR-06).
 *
 * Discovery (GET the peer's public identity) → handshake (mutual TOFU exchange
 * of server_id + Ed25519 public key) → trust_established. Heartbeats keep the
 * mesh liveness fresh (CLK-20). Every edge is recorded on the audit chain.
 */
class PeerService
{
    /** The name of a box that nobody has named yet. */
    private const NO_NAME = 'Unnamed Instance';

    /** Allowed ESM-20 status edges. */
    private const EDGES = [
        FederationPeer::STATUS_DISCOVERED => ['handshake', 'trust_established', 'departed'],
        FederationPeer::STATUS_HANDSHAKE => ['trust_established', 'discovered', 'departed'],
        FederationPeer::STATUS_TRUST_ESTABLISHED => ['syncing', 'conflict_resolution', 'border_settled', 'merged', 'departed'],
        FederationPeer::STATUS_SYNCING => ['trust_established', 'conflict_resolution', 'departed'],
        FederationPeer::STATUS_CONFLICT_RESOLUTION => ['trust_established', 'syncing', 'departed'],
        FederationPeer::STATUS_BORDER_SETTLED => ['trust_established', 'departed'],
        FederationPeer::STATUS_MERGED => ['departed'],
        FederationPeer::STATUS_DEPARTED => [],
    ];

    public function __construct(
        private readonly InstanceIdentityService $identity,
        private readonly FederationClient $client,
        private readonly AuditService $audit,
        private readonly TransportService $transports,
        private readonly MultiplexClient $multiplex,
        private readonly CapabilityService $capabilities,
        private readonly BrokerAuthorizationService $brokerAuth,
    ) {}

    /**
     * Discover a peer by URL: read its public identity and record it. Idempotent
     * — re-discovering a known peer refreshes its key/url without downgrading
     * an already-trusted status.
     */
    public function discover(string $url): FederationPeer
    {
        $url = rtrim($url, '/');

        $response = $this->client->get($url, '/api/federation/identity');

        if (! $response->successful()) {
            throw new RuntimeException(__('Peer at :url did not return an identity (HTTP :status).', ['url' => $url, 'status' => $response->status()]));
        }

        $remote = (array) $response->json();
        $serverId = (string) ($remote['server_id'] ?? '');
        $publicKey = (string) ($remote['public_key'] ?? '');

        if ($serverId === '' || $publicKey === '') {
            throw new RuntimeException(__('Peer at :url returned an incomplete identity.', ['url' => $url]));
        }
        if ($serverId === $this->identity->serverId()) {
            throw new RuntimeException(__('Refusing to peer with self.'));
        }

        // Phase O (operator ruling 2026-07-25) — CLASS-SCOPED FEDERATION.
        // A demo instance federates, but only with other demo instances: "it's
        // gonna be its own federation." The rule is SYMMETRIC — a production
        // instance refuses a demo peer and a demo refuses a production peer — so
        // unconsented synthetic records can never cross into a consent-bearing
        // mesh under Full Faith & Credit.
        //
        // Enforced at BOTH ends of the handshake because a remote instance cannot
        // see our local `instance_class` column: the class rides the signed
        // payload and is checked on ingest. A peer advertising nothing is read as
        // production — the old, consent-bearing default, which is the fail-closed
        // direction for a demo.
        $this->assertSameClass(InstanceClass::normalize($remote['instance_class'] ?? null), $url);

        $peer = FederationPeer::query()->where('server_id', $serverId)->first()
            ?? new FederationPeer(['server_id' => $serverId, 'status' => FederationPeer::STATUS_DISCOVERED]);

        $peer->fill([
            'name' => $remote['name'] ?? null,
            'url' => $url,
            'public_key' => $publicKey,
            'metadata' => [
                'schema_version' => $remote['schema_version'] ?? null,
                'matrix_server_name' => $remote['matrix_server_name'] ?? ($peer->metadata['matrix_server_name'] ?? null),
                'instance_class' => InstanceClass::normalize($remote['instance_class'] ?? null),
                // The peer's DECLARED game mode (ruling §10 item 4) — only an
                // affirmative sandbox/production declaration is stored; absence
                // stays null (undeclared = real to the dev-time rail).
                'game_mode' => GameMode::normalize($remote['game_mode'] ?? null),
            ],
            'constitutional_version' => $remote['constitutional_version'] ?? null,
            'app_release' => $remote['app_release'] ?? null,
        ]);
        $peer->status ??= FederationPeer::STATUS_DISCOVERED;
        $peer->save();

        // Learn every channel the peer advertises (G8b) — the multiplex ladder's
        // primary source. Pre-G8b peers advertise no transports → ladder = legacy url.
        $this->transports->recordPeerTransports($serverId, (array) ($remote['transports'] ?? []));
        // Mesh Roles ★4 — learn the peer's capability manifest alongside its transports.
        $this->capabilities->recordPeerCapabilities($serverId, (array) ($remote['capabilities'] ?? []));
        // Mesh Roles ★8/A1 — learn the peer's broker-routing facts (each verified against its authority's key).
        $this->brokerAuth->ingest((array) ($remote['broker_authorizations'] ?? []), $peer);

        $this->audit->append('federation', 'peer.discovered',
            ['peer_server_id' => $serverId, 'url' => $url], 'WF-JUR-06');

        return $peer;
    }

    /**
     * Initiate the handshake: present OUR identity to the peer's /handshake and
     * pin the identity it returns. Promotes the peer to trust_established.
     */
    public function initiateHandshake(FederationPeer $peer, ?array $join = null, ?string $requesterUserId = null): FederationPeer
    {
        // The multiplex resolves the ladder by server_id, so the peer must be discovered
        // first (discover() pins the remote server_id + learns its transports). Guard with
        // a clear message rather than letting an empty ladder surface as NoSurvivingTransport.
        if ((string) $peer->server_id === '') {
            throw new RuntimeException(__('Cannot handshake a peer with no server_id — discover it first.'));
        }

        $payload = $this->identity->handshakePayload();
        $payload['url'] = \App\Services\Node\SelfAddress::url(); // first-run-links (W-0613): the saved outside address first
        $payload['transports'] = $this->transports->selfEndpoints();
        $payload['capabilities'] = $this->capabilities->selfCapabilities(); // ★4 — advertise our role set, signed with the payload
        $payload['broker_authorizations'] = $this->brokerAuth->wire(); // ★8/A1 — advertise our broker-routing facts
        // join-approval lane (W-0615): the handshake names the body this node asks to join. With none named it asks for the other node's community.
        $joinApproval = app(\App\Services\Links\JoinApproval::class);
        $payload['join'] = $joinApproval->joinBlock($join);

        // Handshake over the multiplex ladder (G8b) — the peer's transports learned at
        // discovery are already in the ladder, so a handshake survives a down clearnet.
        $response = $this->multiplex->reach((string) $peer->server_id, 'POST', '/api/federation/handshake', $payload);

        if (! $response->successful()) {
            throw new RuntimeException(__('Handshake with :url failed (HTTP :status).', ['url' => $peer->url, 'status' => $response->status()]));
        }

        $remote = (array) $response->json();
        $remoteServerId = (string) ($remote['server_id'] ?? '');
        $remotePublicKey = (string) ($remote['public_key'] ?? '');

        if ($remoteServerId === '' || $remotePublicKey === '') {
            throw new RuntimeException(__('Handshake response was incomplete.'));
        }
        if ($peer->server_id !== null && $peer->server_id !== $remoteServerId) {
            throw new RuntimeException(__('Handshake server_id does not match the discovered peer.'));
        }

        $peer->fill([
            'server_id' => $remoteServerId,
            'public_key' => $remotePublicKey,
            'name' => $remote['name'] ?? $peer->name,
            'status' => FederationPeer::STATUS_TRUST_ESTABLISHED,
            'trust_established_at' => now(),
            'constitutional_version' => $remote['constitutional_version'] ?? $peer->constitutional_version,
            'app_release' => $remote['app_release'] ?? $peer->app_release,
        ]);
        $peer->save();

        // Learn the peer's full transport set + capability manifest from its handshake response (G8b/★4).
        $this->transports->recordPeerTransports($remoteServerId, (array) ($remote['transports'] ?? []));
        $this->capabilities->recordPeerCapabilities($remoteServerId, (array) ($remote['capabilities'] ?? []));
        $this->brokerAuth->ingest((array) ($remote['broker_authorizations'] ?? []), $peer); // ★8/A1

        $this->audit->append('federation', 'peer.trust_established',
            ['peer_server_id' => $remoteServerId, 'url' => $peer->url, 'direction' => 'initiated'], 'WF-JUR-06');
        // join-approval lane (W-0615): keep the other node's answer, so its later decision has a request to land on.
        $joinApproval->recordAnswer($peer, $payload['join'], is_array($remote['join'] ?? null) ? $remote['join'] : [], $requesterUserId);

        return $peer;
    }

    /**
     * Refuse a cross-class peering. See the CLASS-SCOPED FEDERATION note in
     * discover(). Kept as one method so both ends of the handshake enforce
     * byte-identical semantics.
     */
    private function assertSameClass(string $peerClass, string $where): void
    {
        $ourClass = InstanceClass::current();

        if ($peerClass === $ourClass) {
            return;
        }

        throw new CrossClassPeeringException(
            $ourClass,
            $peerClass,
            $where,
            __('Refusing to peer across instance classes: this instance is \':our_class\' but :where advertises \':peer_class\'. A demo federates only with demos, and a real instance only with real instances.', ['our_class' => $ourClass, 'where' => $where, 'peer_class' => $peerClass])
        );
    }

    /**
     * Server side of POST /api/federation/handshake (signature already TOFU-
     * verified by the middleware). Pins the caller and returns OUR identity.
     *
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    public function receiveHandshake(array $payload): array
    {
        $serverId = (string) ($payload['server_id'] ?? '');
        $publicKey = (string) ($payload['public_key'] ?? '');

        if ($serverId === '' || $publicKey === '') {
            throw new RuntimeException(__('Handshake payload incomplete.'));
        }
        if ($serverId === $this->identity->serverId()) {
            throw new RuntimeException(__('Refusing to peer with self.'));
        }

        // The same class rule, on the receiving side (see discover()).
        $this->assertSameClass(
            InstanceClass::normalize($payload['instance_class'] ?? null),
            (string) ($payload['url'] ?? 'the calling peer')
        );

        $attrs = [
            'name' => $payload['name'] ?? null,
            'url' => $payload['url'] ?? null,
            'schema_version' => $payload['schema_version'] ?? null,
            'constitutional_version' => $payload['constitutional_version'] ?? null,
            'app_release' => $payload['app_release'] ?? null,
            'matrix_server_name' => $payload['matrix_server_name'] ?? null,
            'instance_class' => InstanceClass::normalize($payload['instance_class'] ?? null),
            'game_mode' => GameMode::normalize($payload['game_mode'] ?? null),
        ];

        // join-approval lane (W-0615, ruling 2026-12-13): a node this node does not know yet, or a
        // known node with a new key, is not trusted here. Its join request waits for the body it
        // names. A node that is known with the same key stays known.
        $join = null;
        $keyChange = false;
        $gate = app(\App\Services\Links\JoinApproval::class);
        $known = FederationPeer::query()->where('server_id', $serverId)->first();
        // Lane sec-hostile-node (W-0658): a known node moves only to an address SelfAddress::mayMove
        // allows, the rule of the signed reach document. Its transports follow the same rule. A
        // linked node can then not point this node's messages at this machine or its own network.
        if ($known !== null && trim((string) $known->url) !== '') {
            $attrs['url'] = \App\Services\Mesh\PeerAddressGuard::url((string) $known->url, $attrs['url'] ?? null);
            $payload['transports'] = \App\Services\Mesh\PeerAddressGuard::transports((string) $known->url, $payload['transports'] ?? []);
        }
        if ($gate->nodeGateOn() && ! ($known !== null && $known->isTrusted() && (string) $known->public_key === $publicKey)) {
            $keyChange = $known !== null && $known->isTrusted();
            $join = $gate->openNodeJoin($serverId, $publicKey, (string) ($attrs['name'] ?? $attrs['url'] ?? ''), $keyChange, (array) ($payload['join'] ?? []));
            if ($join['state'] === 'pending' && ! $keyChange) {
                $this->upsertWaitingPeer($serverId, $publicKey, $attrs);
            }
        }
        $trusted = $join === null || $join['state'] === 'approved';
        if ($trusted) {
            $this->upsertTrustedPeer($serverId, $publicKey, $attrs, FederationPeer::RELATION_SOVEREIGN, 'received');
        }

        // Learn the introducing peer's transports (G8b), and advertise ours back so
        // the initiator's ladder is populated symmetrically. A node that waits for approval
        // gives only its addresses; its roles count after approval, on its next handshake.
        // A known node that shows a new key changes nothing here until the new key is approved.
        if ($trusted || ($join['state'] === 'pending' && ! $keyChange)) {
            $this->transports->recordPeerTransports($serverId, (array) ($payload['transports'] ?? []));
        }
        if ($trusted) {
            $this->capabilities->recordPeerCapabilities($serverId, (array) ($payload['capabilities'] ?? []));
        }
        $fromPeer = FederationPeer::query()->where('server_id', $serverId)->whereNull('deleted_at')->first();
        if ($fromPeer !== null && $fromPeer->isTrusted() && $trusted) {
            $this->brokerAuth->ingest((array) ($payload['broker_authorizations'] ?? []), $fromPeer); // ★8/A1
        }

        return $this->identity->handshakePayload() + [
            'url' => \App\Services\Node\SelfAddress::url(), // first-run-links (W-0613): the saved outside address first
            'transports' => $this->transports->selfEndpoints(),
            'capabilities' => $this->capabilities->selfCapabilities(), // ★4 — advertise our role set back, symmetrically
            'broker_authorizations' => $this->brokerAuth->wire(), // ★8/A1 — advertise our broker-routing facts back
        ] + ($join !== null ? ['join' => $join] : []);
    }

    /**
     * join-approval lane (W-0615): records a node that asked to join and waits for approval. The
     * row holds what the node said about itself, in the "handshake" status, which is not trusted.
     * A pinned request from it is refused until the body approves it.
     *
     * @param  array<string,mixed>  $attrs
     */
    private function upsertWaitingPeer(string $serverId, string $publicKey, array $attrs): FederationPeer
    {
        $peer = FederationPeer::query()->where('server_id', $serverId)->first()
            ?? new FederationPeer(['server_id' => $serverId]);
        $old = (array) ($peer->metadata ?? []);
        $peer->fill([
            'name' => $attrs['name'] ?? $peer->name,
            'url' => $attrs['url'] ?? $peer->url ?? '',
            'public_key' => $publicKey,
            'relation' => $peer->relation ?: FederationPeer::RELATION_SOVEREIGN,
            'status' => FederationPeer::STATUS_HANDSHAKE,
            'metadata' => [
                'schema_version' => $attrs['schema_version'] ?? null,
                'matrix_server_name' => $attrs['matrix_server_name'] ?? ($old['matrix_server_name'] ?? null),
                'instance_class' => $attrs['instance_class'] ?? ($old['instance_class'] ?? null),
                'game_mode' => $attrs['game_mode'] ?? ($old['game_mode'] ?? null),
            ],
            'constitutional_version' => $attrs['constitutional_version'] ?? $peer->constitutional_version,
            'app_release' => $attrs['app_release'] ?? $peer->app_release,
        ]);
        $peer->save();

        $this->audit->append('federation', 'peer.join_requested', ['peer_server_id' => $serverId], 'WF-JUR-06');

        return $peer;
    }

    /**
     * Find-or-create a trusted peer and pin it (trust-on-first-use). The single
     * source of truth for promoting a peer to trust_established — the sovereign
     * handshake AND the mirror host/mirror edges (Phase G) all land here.
     * `relation` discriminates the edge; the default `sovereign` keeps the Phase F
     * handshake byte-identical (same row shape, same audit payload).
     *
     * @param  array<string,mixed>  $attrs  name / url / schema_version overrides
     */
    public function upsertTrustedPeer(
        string $serverId,
        string $publicKey,
        array $attrs = [],
        string $relation = FederationPeer::RELATION_SOVEREIGN,
        string $direction = 'received',
    ): FederationPeer {
        $peer = FederationPeer::query()->where('server_id', $serverId)->first()
            ?? new FederationPeer(['server_id' => $serverId]);

        $peer->fill([
            'name' => $attrs['name'] ?? $peer->name,
            'url' => $attrs['url'] ?? $peer->url ?? '',
            'public_key' => $publicKey,
            'relation' => $relation,
            'status' => FederationPeer::STATUS_TRUST_ESTABLISHED,
            'trust_established_at' => now(),
            'metadata' => [
                'schema_version' => $attrs['schema_version'] ?? null,
                // Preserve a previously-learned Matrix domain when this upsert doesn't carry one.
                'matrix_server_name' => $attrs['matrix_server_name'] ?? ($peer->metadata['matrix_server_name'] ?? null),
                // The peer's DECLARED class (class-scoped federation, ruling
                // 2026-07-25). receiveHandshake() validates and passes it;
                // before 2026-07-28 this fill silently DROPPED it, so inbound
                // rows never recorded demo-ness and the dev-time rail
                // (ruling §10 item 4: a demo mesh may time-travel) could
                // never open. Preserved across upserts that carry none — the
                // adoption exchange sends no class — and absent still reads
                // as production downstream: fail closed.
                'instance_class' => $attrs['instance_class'] ?? ($peer->metadata['instance_class'] ?? null),
                // The peer's DECLARED game mode (ruling §10 item 4) — same
                // preserve-across-classless-upserts semantics as the class:
                // a later exchange that carries none must not erase an earlier
                // signed declaration. Absent still reads as real downstream.
                'game_mode' => $attrs['game_mode'] ?? ($peer->metadata['game_mode'] ?? null),
            ],
            // G-VER — pin the peer's tracked versions (gate counted sync, provenance).
            'constitutional_version' => $attrs['constitutional_version'] ?? $peer->constitutional_version,
            'app_release' => $attrs['app_release'] ?? $peer->app_release,
        ]);
        $peer->save();

        $this->audit->append('federation', 'peer.trust_established',
            ['peer_server_id' => $serverId, 'direction' => $direction], 'WF-JUR-06');

        return $peer;
    }

    public function recordHeartbeat(FederationPeer $peer): void
    {
        $peer->last_heartbeat_at = now();
        $peer->save();
    }

    /** The name of this box as the linked boxes read it, or null while it has none. */
    public static function ownName(): ?string
    {
        $name = trim((string) rescue(fn () => DB::table('instance_settings')->whereNull('deleted_at')->value('instance_name'), '', false));

        return $name === '' || $name === self::NO_NAME ? null : mb_substr($name, 0, 160);
    }

    /**
     * A linked box says its name with the heartbeat and with the answer to one. A box is often linked before
     * it has a name, so the first real name takes the place of an empty name or of a plain address. A later
     * change of name is taken only from an own box of the person here: another node keeps the name it was
     * approved with. Returns true when the name changed.
     */
    public function learnName(FederationPeer $peer, mixed $said): bool
    {
        $name = is_string($said) ? mb_substr(trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $said)), 0, 160) : '';
        $old = trim((string) $peer->name);
        if ($name === '' || $name === self::NO_NAME || $name === $old) {
            return false;
        }
        $links = Schema::hasTable('peer_links') ? DB::table('peer_links')->where('peer_server_id', (string) $peer->server_id) : null;
        $none = $old === '' || $old === self::NO_NAME || $old === (string) $peer->url || $old === (string) parse_url((string) $peer->url, PHP_URL_HOST);
        $own = $links !== null && Schema::hasColumn('peer_links', 'own_box') && (clone $links)->where('own_box', true)->where('status', 'active')->exists();
        if (! $none && ! $own) {
            return false;
        }
        $peer->name = $name;
        $peer->save();
        $links?->update(['peer_name' => $name]);
        if (Schema::hasTable('node_connections')) {
            DB::table('node_connections')->where('peer_server_id', (string) $peer->server_id)->update(['peer_name' => $name]);
        }

        return true;
    }

    /** Guarded ESM-20 transition; every edge is chained. */
    public function transition(FederationPeer $peer, string $toStatus): void
    {
        $from = (string) $peer->status;
        $allowed = self::EDGES[$from] ?? [];

        if (! in_array($toStatus, $allowed, true)) {
            throw new RuntimeException(__('Illegal peer transition :from → :to_status.', ['from' => $from, 'to_status' => $toStatus]));
        }

        $peer->status = $toStatus;
        if ($toStatus === FederationPeer::STATUS_TRUST_ESTABLISHED && $peer->trust_established_at === null) {
            $peer->trust_established_at = now();
        }
        $peer->save();

        $this->audit->append('federation', 'peer.transition',
            ['peer_server_id' => $peer->server_id, 'from' => $from, 'to' => $toStatus], 'WF-JUR-06');
    }
}
