<?php

namespace App\Http\Middleware;

use App\Models\FederationPeer;
use App\Models\InstanceSettings;
use App\Services\AuditService;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\PeerSignatureV2;
use App\Services\Mesh\PeerBlocks;
use App\Services\Mesh\PeerContact;
use App\Services\Mesh\PeerRefusals;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates server-to-server federation requests by Ed25519 signature
 * (Phase F). NOT session/user auth — peers are other instances, not browsers.
 *
 * Three modes (route argument):
 *   public  — only assert federation is enabled (e.g. GET /identity). No sig.
 *   tofu    — first-contact handshake: verify the signature against the public
 *             key carried in the request body (trust-on-first-use; the
 *             controller pins it). No peer row need exist yet.
 *   pinned  — (default) an established, trusted peer: look it up by server_id,
 *             verify against its PINNED public key, and bind it into the request.
 *
 * When federation is disabled the endpoints 404 — off is indistinguishable from
 * absent (the DevToolsEnabled posture).
 *
 * W-0658 (lane sec-hostile-node): every refusal is recorded (App\Services\Mesh\PeerRefusals) and
 * shows on the mesh health page with the node, the time and the reason. A body larger than
 * cga.federation_max_body_bytes is refused before it is read as data. A request in the second
 * signed form (PeerSignatureV2) is checked with its nonce, taken once only, and its audience,
 * which must be this node. Each linked node has its own count of requests per minute
 * (cga.federation_peer_requests_per_minute); past it the node is told to wait, and the count ends
 * by itself after the minute. Local pages and other nodes are not counted with it. A message
 * whose body has the wrong shape for its route is answered "invalid" instead of a fault.
 */
class VerifyPeerSignature
{
    /** Faults that come from a body of the wrong shape: a list where text was expected, a missing key. */
    private const SHAPE_FAULTS = [\ErrorException::class, \TypeError::class, \ValueError::class, \JsonException::class];

    /** A controller sets this on the request when its "no" is the everyday answer to a routine question, not a refused message. */
    public const ORDINARY = 'peer.ordinary_answer';

    public function __construct(private readonly AuditService $audit) {}

    public function handle(Request $request, Closure $next, string $mode = 'pinned'): Response
    {
        if (! (bool) InstanceSettings::current()->federation_enabled) {
            abort(404);
        }

        if ($mode === 'public') {
            return $next($request);
        }

        $serverId = (string) $request->header('X-Federation-Server-Id');
        $timestamp = (int) $request->header('X-Federation-Timestamp');
        $signature = (string) $request->header('X-Federation-Signature');
        $nonce = (string) $request->header(PeerSignatureV2::NONCE_HEADER);
        $audience = (string) $request->header(PeerSignatureV2::AUDIENCE_HEADER);

        // A body past the limit is refused before it is hashed or read as data.
        $maxBytes = max(1024, (int) config('cga.federation_max_body_bytes', 33554432));
        if ((int) $request->header('Content-Length', '0') > $maxBytes || strlen((string) $request->getContent()) > $maxBytes) {
            $this->refuse($request, $serverId, 'too_large', 413, __('Federation request body too large.'));
        }

        if ($serverId === '' || $signature === '' || $timestamp === 0) {
            $this->refuse($request, $serverId, 'missing_headers', 401, __('Missing federation signature headers.'));
        }

        $window = (int) config('cga.federation_replay_window', 300);
        if (abs(now()->timestamp - $timestamp) > $window) {
            $this->refuse($request, $serverId, 'stale_time', 401, __('Federation request timestamp outside the replay window.'));
        }

        if ($nonce !== '') {
            // The second form: the nonce and the audience are signed too.
            if (! PeerSignatureV2::wellFormedNonce($nonce)) {
                $this->refuse($request, $serverId, 'bad_signature', 401, __('Federation request nonce malformed.'));
            }
            if ($audience !== '' && strtolower($audience) !== strtolower(app(InstanceIdentityService::class)->serverId())) {
                $this->refuse($request, $serverId, 'wrong_audience', 401, __('Federation request addressed to another box.'));
            }
            $signingString = PeerSignatureV2::signingString($request->getMethod(), $request->getRequestUri(), $timestamp, $nonce, $audience, $request->getContent());
        } else {
            if ($mode === 'pinned' && (bool) config('cga.federation_require_v2', false)) {
                $this->refuse($request, $serverId, 'old_signature', 401, __('Federation request must carry a nonce and an audience.'));
            }
            $signingString = FederationClient::signingString(
                $request->getMethod(),
                $request->getRequestUri(),
                $timestamp,
                $request->getContent(),
            );
        }

        if ($mode === 'tofu') {
            // First contact: verify against the body's public key; the
            // controller upserts/pins the peer on success.
            $publicKey = (string) $request->input('public_key');

            if ($publicKey === '' || ! InstanceIdentityService::verify($publicKey, $signingString, $signature)) {
                $this->refuse($request, $serverId, 'bad_signature', 401, __('Federation handshake signature invalid.'));
            }
            // Lane node-block-receipts (W-0691): a blocked node cannot come back under a new key either.
            if (PeerBlocks::blocks($serverId)) {
                $this->refuse($request, $serverId, 'blocked', 403, __(PeerBlocks::ANSWER));
            }
            if ($nonce !== '' && ! PeerSignatureV2::claimNonce($serverId, $nonce)) {
                $this->refuse($request, $serverId, 'replayed', 401, __('Federation request already received.'));
            }

            return $this->after($request, $serverId, $next($request));
        }

        // pinned — an established, trusted peer.
        $peer = FederationPeer::query()->where('server_id', $serverId)->first();

        if ($peer === null || $peer->public_key === null) {
            $this->refuse($request, $serverId, 'unknown_node', 401, __('Unknown or untrusted federation peer.'));
        }
        if (! $peer->isTrusted()) {
            $this->refuse($request, $serverId, 'not_linked', 401, __('Unknown or untrusted federation peer.'));
        }

        if (! InstanceIdentityService::verify((string) $peer->public_key, $signingString, $signature)) {
            // A KNOWN peer presenting a bad signature is suspicious — chain it. A flood of bad
            // signatures under one node's id adds to one record row; the chain gets one entry per row.
            // A box before its database update has no record table: it chains every one, as before.
            if (PeerRefusals::record($serverId, 'bad_signature', $request->path()) || ! PeerRefusals::ready()) {
                $this->audit->append('federation', 'peer.signature_rejected', [
                    'peer_server_id' => $serverId,
                    'path' => $request->path(),
                ], 'WF-JUR-06', null, null, true, 'Peer signature verification failed.');
            }

            abort(401, __('Federation peer signature invalid.'));
        }

        // Lane node-block-receipts (W-0691): a blocked node gets one answer to every signed request.
        // The check is made at arrival, so a request signed before the block is refused too.
        if (PeerBlocks::blocks($serverId)) {
            $this->refuse($request, $serverId, 'blocked', 403, __(PeerBlocks::ANSWER));
        }

        if ($nonce !== '' && ! PeerSignatureV2::claimNonce($serverId, $nonce)) {
            $this->refuse($request, $serverId, 'replayed', 401, __('Federation request already received.'));
        }

        // Each linked node has its own count. The count ends by itself after the minute.
        $perMinute = (int) config('cga.federation_peer_requests_per_minute', 600);
        if ($perMinute > 0) {
            $key = 'fed-peer-rate:'.strtolower($serverId);
            if (RateLimiter::tooManyAttempts($key, $perMinute)) {
                $this->refuse($request, $serverId, 'flood', 429, __('Too many federation requests from this box.'), ['Retry-After' => (string) max(1, RateLimiter::availableIn($key))]);
            }
            RateLimiter::hit($key, 60);
        }

        $request->attributes->set('peer', $peer);
        // mesh-health lane (W-0619): the time of the last signed message from this node, for the mesh health page.
        PeerContact::received($peer);

        return $this->after($request, $serverId, $next($request));
    }

    /**
     * Looks at the answer of the route. A fault caused by a body of the wrong shape becomes the
     * answer "invalid", and is recorded. An entry the route refused (403, 409 or 422) is recorded,
     * but not an answer the route marked as an ordinary one (ORDINARY).
     */
    private function after(Request $request, string $serverId, Response $response): Response
    {
        $status = $response->getStatusCode();
        $fault = property_exists($response, 'exception') ? $response->exception : null;
        if ($status >= 500 && $fault !== null && $this->isShapeFault($fault)) {
            PeerRefusals::record($serverId, 'bad_shape', $request->path());

            return response()->json(['state' => 'invalid'], 422);
        }
        if (in_array($status, [403, 409, 422], true) && ! $request->attributes->get(self::ORDINARY, false)) {
            PeerRefusals::record($serverId, 'refused_entry', $request->path(), 'answer '.$status);
        }

        return $response;
    }

    private function isShapeFault(\Throwable $fault): bool
    {
        foreach (self::SHAPE_FAULTS as $class) {
            if ($fault instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /** Records the refusal and ends the request with the status. */
    private function refuse(Request $request, string $serverId, string $reason, int $status, string $message, array $headers = []): never
    {
        PeerRefusals::record($serverId, $reason, $request->path());

        abort($status, $message, $headers);
    }
}
