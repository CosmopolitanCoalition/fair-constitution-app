<?php

namespace App\Services\Matrix;

use App\Models\User;
use App\Services\Rooms\PublicRoomNames;

/**
 * Phase K-3 (K3-J) / Phase 5 — the LiveKit (MatrixRTC SFU) access-token minter. Voice/video in a
 * jurisdiction's public commons is participation, so it is gated EXACTLY like speech: the commons is
 * OPEN (Art. I — any authenticated player, resident or visitor; never karma/age/reputation), reusing
 * MatrixPostingGateService::assertMayAccessCommons. The token's identity is the player's PSEUDONYM
 * (@u-<handle>), never the legal name. The token is ROOM-SCOPED (a VideoGrant for one room), SHORT-LIVED
 * (a bounded exp), grants NO admin/recording rights, and is signed by the APPSERVICE alone (HS256 over
 * the LiveKit api_secret — hand-rolled, no extra dependency).
 *
 * The SFU itself (the livekit-server container) + the real media path are dev-stack / scaling concerns;
 * this service is the constitutional surface: who may get a token, as whom, for how long, for what room.
 */
class LiveKitTokenService
{
    /** Hard ceiling on a call token's lifetime — a token is a short-lived join grant, not a session. */
    public const MAX_TTL_SECONDS = 21600; // 6h

    public const DEFAULT_TTL_SECONDS = 3600; // 1h

    public function __construct(
        private readonly MatrixPostingGateService $posting,
        private readonly PublicRoomNames $names,
    ) {}

    /**
     * Mint a room-scoped LiveKit join token for a player in $jurisdictionId's OPEN public commons.
     *
     * @return array{token:string,url:string,identity:string,room:string}
     *
     * @throws \App\Domain\Engine\ConstitutionalViolation only if the player is under a social-feature
     *                                                    limitation (Layer 3) — never for non-residency (Art. I)
     */
    public function mintFor(User $caller, string $jurisdictionId, string $roomName, ?int $ttlSeconds = null): array
    {
        // The public commons is OPEN — the SAME assertion as speech. A visitor is NOT refused (Art. I);
        // residency gates governance POWERS (which the game enforces), not access. The room-scope floor
        // still applies: a token mints only for THIS jurisdiction's public square / halls call room, never
        // an org / institution / private room the caller might name (assertMayAccessCommons fails closed).
        $this->posting->assertMayAccessCommons($caller, $jurisdictionId, $roomName);

        $identity = $this->posting->matrixUserId($caller);  // pseudonym — never the legal name
        $ttl = min(max(60, $ttlSeconds ?? self::DEFAULT_TTL_SECONDS), self::MAX_TTL_SECONDS);

        return [
            'token' => $this->mintJwt($identity, $roomName, $ttl),
            'url' => (string) config('matrix.livekit.url'),
            'identity' => $identity,
            'room' => $roomName,
        ];
    }

    /**
     * Mint a room-scoped LiveKit join token for an ALREADY-AUTHORIZED identity — the GATE is the CALLER's
     * responsibility. Used by the attestation-gated cross-node path (TravelingVoiceTokenService): a capable
     * peer mints for a TRAVELING player it has already verified via a home-signed attestation, signing with
     * THIS box's own api_secret (which never leaves the box). Returns the EXTERNALLY-reachable SFU url so the
     * remote browser can dial it directly. Identity must be the PSEUDONYM (never a legal name).
     *
     * @return array{token:string,url:string,identity:string,room:string}
     */
    public function mintAccessToken(string $identity, string $roomName, ?int $ttlSeconds = null): array
    {
        $ttl = min(max(60, $ttlSeconds ?? self::DEFAULT_TTL_SECONDS), self::MAX_TTL_SECONDS);

        return [
            'token' => $this->mintJwt($identity, $roomName, $ttl),
            'url' => (string) config('matrix.livekit.public_url', config('matrix.livekit.url')),
            'identity' => $identity,
            'room' => $roomName,
        ];
    }

    /** Setup flow 17 (W-0782): a guest pass lives 15 minutes. The guest page asks for a new one. */
    public const GUEST_TTL_SECONDS = 900;

    /** The sources a guest may publish. No screen share for guests at first (step G8). */
    public const GUEST_SOURCES = ['microphone', 'camera'];

    /**
     * Setup flow 17 (W-0782): a guest pass for ONE room. The guest has no account, so the caller
     * (App\Services\Rooms\GuestCalls) checks the admitted seat first. The pass lives 15 minutes, has
     * no admin, record or room-list right, may not change its own name or metadata, and publishes only
     * when $canPublish is true, and then only the microphone and the camera.
     *
     * @return array{token:string,url:string,identity:string,room:string,can_publish:bool,sources:list<string>,expires_in:int}
     */
    public function mintGuestPass(string $identity, string $displayName, string $roomName, bool $canPublish = true): array
    {
        $video = [
            'room' => $roomName,
            'roomJoin' => true,
            'canSubscribe' => true,
            'canPublish' => $canPublish,
            'canPublishData' => false,
            'canUpdateOwnMetadata' => false,
        ];
        if ($canPublish) {
            $video['canPublishSources'] = self::GUEST_SOURCES;
        }

        return [
            'token' => $this->mintJwt($identity, $roomName, self::GUEST_TTL_SECONDS, $displayName, $video, ['guest' => true]),
            'url' => (string) config('matrix.livekit.public_url', config('matrix.livekit.url')),
            'identity' => $identity,
            'room' => $roomName,
            'can_publish' => $canPublish,
            'sources' => $canPublish ? self::GUEST_SOURCES : [],
            'expires_in' => self::GUEST_TTL_SECONDS,
        ];
    }

    /**
     * Setup flow 18 (W-0783): a short server token for the call server's room service, for ONE room.
     * It carries roomAdmin for that room only; it is never given to a browser.
     */
    public function adminToken(string $roomName, int $ttlSeconds = 60): string
    {
        return $this->sign([
            'iss' => (string) config('matrix.livekit.api_key'),
            'sub' => 'statecraft-room-admin',
            'nbf' => now()->timestamp,
            'exp' => now()->timestamp + min(max(10, $ttlSeconds), 300),
            'video' => ['room' => $roomName, 'roomAdmin' => true],
        ]);
    }

    /** W-1118: a short server token that lets the box place one call of the telephone part of the call server. It opens no room and is never given to a browser. */
    public function phoneToken(): string
    {
        return $this->sign([
            'iss' => (string) config('matrix.livekit.api_key'),
            'sub' => 'statecraft-phone',
            'nbf' => now()->timestamp,
            'exp' => now()->timestamp + 60,
            'sip' => ['call' => true],
        ]);
    }

    /**
     * Work row W-1119, lane 5: a short server token for the ingress calls of the call server, which bring a stream of
     * another tool into a room (App\Services\Rooms\LiveKitIngress). It is never given to a browser.
     */
    public function ingressToken(int $ttlSeconds = 60): string
    {
        return $this->sign([
            'iss' => (string) config('matrix.livekit.api_key'),
            'sub' => 'statecraft-ingress',
            'nbf' => now()->timestamp,
            'exp' => now()->timestamp + min(max(10, $ttlSeconds), 300),
            'video' => ['ingressAdmin' => true],
        ]);
    }

    /**
     * Build + sign the LiveKit JWT (HS256 over api_secret). Room-scoped VideoGrant, bounded lifetime.
     * A signed-in pass keeps the grant it always had; a guest pass gives its own grant and name.
     */
    private function mintJwt(string $identity, string $roomName, int $ttl, ?string $name = null, ?array $video = null, ?array $metadata = null): string
    {
        $now = now()->timestamp;

        $claims = [
            'iss' => (string) config('matrix.livekit.api_key'), // LiveKit identifies the signer by api_key
            'sub' => $identity,         // the participant identity = the pseudonym
            // The public social pseudonym is a label, never the token's identity or a legal name.
            'name' => $name ?? ($this->names->forHandles([$identity])[$identity] ?? $identity),
            'nbf' => $now,
            'exp' => $now + $ttl,       // bounded — a join grant, not a session
            'video' => $video ?? [        // the VideoGrant: ONE room, join only, no admin/record rights
                'room' => $roomName,
                'roomJoin' => true,
                'canPublish' => true,
                'canSubscribe' => true,
            ],
        ];
        if ($metadata !== null) {
            $claims['metadata'] = $this->json($metadata);
        }

        return $this->sign($claims);
    }

    private function sign(array $claims): string
    {
        $header = ['alg' => 'HS256', 'typ' => 'JWT'];
        $signingInput = $this->b64url($this->json($header)).'.'.$this->b64url($this->json($claims));
        $signature = hash_hmac('sha256', $signingInput, (string) config('matrix.livekit.api_secret'), true);

        return $signingInput.'.'.$this->b64url($signature);
    }

    /** Verify + decode a token against the configured api_secret (fails closed). For callers/tests. */
    public function verify(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }
        [$h, $p, $s] = $parts;

        $expected = $this->b64url(hash_hmac('sha256', $h.'.'.$p, (string) config('matrix.livekit.api_secret'), true));
        if (! hash_equals($expected, $s)) {
            return null; // signature mismatch — not minted by this appservice
        }

        $claims = json_decode($this->b64urlDecode($p), true);

        return is_array($claims) ? $claims : null;
    }

    private function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function b64urlDecode(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/'));
    }
}
