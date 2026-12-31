<?php

namespace App\Http\Controllers\Federation;

use App\Exceptions\Federation\CrossClassPeeringException;
use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Federation\BrokerAuthorizationService;
use App\Services\Federation\CapabilityService;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\PeerService;
use App\Services\Federation\TransportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Server-to-server federation endpoints (Phase F, WF-JUR-06). Reached only by
 * other instances under the VerifyPeerSignature middleware — never a browser.
 */
class PeerController extends Controller
{
    public function __construct(
        private readonly InstanceIdentityService $identity,
        private readonly PeerService $peers,
        private readonly TransportService $transports,
        private readonly CapabilityService $capabilities,
        private readonly BrokerAuthorizationService $brokerAuth,
    ) {}

    /** GET /api/federation/identity (public) — our advertised identity + transports + capabilities. */
    public function identity(): JsonResponse
    {
        return response()->json(
            $this->identity->handshakePayload() + [
                'url' => \App\Services\Node\SelfAddress::url(), // first-run-links (W-0613): the saved outside address first
                // G8b — every channel we are reachable over, so a discoverer populates
                // its failover ladder up front (not just our single legacy url).
                'transports' => $this->transports->selfEndpoints(),
                // Mesh Roles ★4 — our capability manifest (the role set we offer), signed with this payload.
                'capabilities' => $this->capabilities->selfCapabilities(),
                // Mesh Roles ★8/A1 — our broker-routing attestations, so a peer learns which boxes the mesh
                // trusts to broker under each domain (each fact verified against its authority's pinned key).
                'broker_authorizations' => $this->brokerAuth->wire(),
            ]
        );
    }

    /** POST /api/federation/handshake (TOFU) — a peer introduces itself. */
    public function handshake(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'server_id' => ['required', 'uuid'],
            'public_key' => ['required', 'string'],
            'name' => ['nullable', 'string'],
            'url' => ['nullable', 'string'],
            'schema_version' => ['nullable', 'string'],
            'constitutional_version' => ['nullable', 'string'],
            'app_release' => ['nullable', 'string'],
            // K3-C / Phase 5 — the peer's Matrix homeserver server_name (for the federation whitelist).
            'matrix_server_name' => ['nullable', 'string'],
            // Class-scoped federation (ruling 2026-07-25) + demo-mesh (game_mode). These ride the
            // SIGNED body; without whitelisting them here validate() STRIPS them and
            // receiveHandshake() never sees the peer's declared class/mode — it would read null →
            // production, letting a demo peer leak into a production mesh and making a demo receiver
            // falsely refuse a real demo peer. handshakePayload() already sends both.
            'instance_class' => ['nullable', 'string'],
            'game_mode' => ['nullable', 'string'],
            // G8b — the peer's reachable channels (learned into the ladder).
            'transports' => ['nullable', 'array'],
            'transports.*.transport' => ['nullable', 'string'],
            'transports.*.url' => ['nullable', 'string'],
            'transports.*.priority' => ['nullable', 'integer'],
            // Mesh Roles ★4 — the peer's capability manifest (the role set it advertises).
            'capabilities' => ['nullable', 'array'],
            'capabilities.*.capability' => ['nullable', 'string'],
            'capabilities.*.priority' => ['nullable', 'integer'],
            'capabilities.*.granted_by_server_id' => ['nullable', 'string'],
            'capabilities.*.grant_signature' => ['nullable', 'string'],
            'capabilities.*.grant_expires_at' => ['nullable', 'integer'],
            // Mesh Roles ★8/A1 — the peer's broker-routing attestations (verified against each authority's key).
            'broker_authorizations' => ['nullable', 'array'],
            'broker_authorizations.*.domain' => ['nullable', 'string'],
            'broker_authorizations.*.broker_server_id' => ['nullable', 'string'],
            'broker_authorizations.*.authority_server_id' => ['nullable', 'string'],
            'broker_authorizations.*.authority_pubkey' => ['nullable', 'string'],
            'broker_authorizations.*.signature' => ['nullable', 'string'],
            'broker_authorizations.*.issued_at' => ['nullable', 'integer'],
            // join-approval lane (W-0615): the body the node asks to join. Kept here, or validate() strips it.
            'join' => ['nullable', 'array'],
            'join.wire_id' => ['nullable', 'string', 'max:64'],
            'join.kind' => ['nullable', 'string', 'max:20'],
            'join.target_ref' => ['nullable', 'string', 'max:190'],
            'join.scopes' => ['nullable', 'array', 'max:10'],
            'join.scopes.*' => ['nullable', 'string', 'max:20'],
            'join.message' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            return response()->json($this->peers->receiveHandshake($payload));
        } catch (CrossClassPeeringException $e) {
            // A cross-class refusal is a lawful POLICY conflict between two well-formed
            // instances (a demo introduced itself to a real node, or vice versa) — not our
            // fault and not malformed input. Answer 409 Conflict, never a 500, so the initiator
            // learns "declined, wrong class" cleanly instead of reading us as broken. The class
            // names are already public (each rides GET /identity), so naming both leaks nothing.
            return response()->json([
                'error' => 'cross_class_peering_refused',
                'message' => $e->getMessage(),
                'our_class' => $e->ourClass,
                'peer_class' => $e->peerClass,
            ], 409);
        }
    }

    /** POST /api/federation/heartbeat (pinned) — liveness ping. */
    public function heartbeat(Request $request): JsonResponse
    {
        /** @var FederationPeer $peer */
        $peer = $request->attributes->get('peer');

        $this->peers->recordHeartbeat($peer);
        rescue(fn () => $this->peers->learnName($peer, $request->input('name')), null, false);

        // W-1116: the two versions of this node, so the mesh status page of the other node can say that one is older.
        return response()->json(['ok' => true, 'at' => now()->toIso8601String(), 'name' => PeerService::ownName(),
            'rules_version' => rescue(fn () => \App\Models\InstanceSettings::current()->constitutionalVersion(), null, false), 'app_release' => config('cga.app_release')]);
    }
}
