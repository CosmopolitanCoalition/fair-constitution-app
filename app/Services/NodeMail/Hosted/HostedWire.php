<?php

namespace App\Services\NodeMail\Hosted;

use App\Models\FederationPeer;
use App\Services\Federation\FederationClient;
use App\Services\Node\BoxResolver;
use App\Services\Node\ReachDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0508: the links and the keys of the hosted inboxes. Both sides use it.
 */
class HostedWire
{
    public function __construct(private readonly FederationClient $client, private readonly BoxResolver $boxes) {}

    /** Does an active community link stand with this box? */
    public function linked(string $server): bool
    {
        return Schema::hasTable('peer_links')
            && DB::table('peer_links')->where('peer_server_id', $server)->where('kind', 'community')->where('status', 'active')->exists();
    }

    /** The place of a box in the tree, from its signed reach document. */
    public static function placeOf(FederationPeer $peer): ?string
    {
        $name = ((array) (($peer->metadata ?? [])['reach'] ?? []))['name'] ?? null;

        return ReachDocument::normalizeName(is_string($name) ? $name : null);
    }

    /**
     * The place of a linked box. A reach document that was never read here, or was read more than a
     * day ago, is read again now. When the box does not answer, the place known before stays.
     */
    public function readPlace(FederationPeer $peer): ?string
    {
        if (self::isOld($peer) && rescue(fn () => $this->boxes->refreshPeer((string) $peer->server_id), false, false)) {
            $peer->refresh();
        }

        return self::placeOf($peer);
    }

    private static function isOld(FederationPeer $peer): bool
    {
        $read = strtotime((string) (((array) (($peer->metadata ?? [])['reach'] ?? []))['read_at'] ?? ''));

        return $read === false || $read < now()->subDay()->timestamp;
    }

    /**
     * The linked boxes with a place above this one, nearest first.
     *
     * @param  list<string>  $roots
     * @return array<string, string> server id => place
     */
    public function above(string $mine, array $roots): array
    {
        if (! Schema::hasTable('peer_links')) {
            return [];
        }
        $servers = DB::table('peer_links')->where('kind', 'community')->where('status', 'active')->whereNotNull('peer_server_id')
            ->orderBy('created_at')->limit(500)->pluck('peer_server_id')->unique()->all();
        $out = [];
        $unread = 5; // The most reach documents one call reads.
        foreach (FederationPeer::query()->whereIn('server_id', $servers)->get() as $peer) {
            if (! $peer->isTrusted()) {
                continue;
            }
            $place = self::isOld($peer) && $unread-- > 0 ? $this->readPlace($peer) : self::placeOf($peer);
            if ($place !== null && HostedAddress::between($mine, $place, $roots) !== null) {
                $out[(string) $peer->server_id] = $place;
            }
        }
        uasort($out, fn ($a, $b) => (in_array($a, $roots, true) <=> in_array($b, $roots, true)) ?: (strlen($b) <=> strlen($a)));

        return $out;
    }

    /** The linked box to ask for a place above: that box itself, or the nearest one on the way. */
    public function boxAbove(string $mine, string $place, array $roots): ?string
    {
        foreach ($this->above($mine, $roots) as $server => $at) {
            if ($at === $place || HostedAddress::between($at, $place, $roots) !== null) {
                return $server;
            }
        }

        return null;
    }

    /**
     * Sends one message to a linked box. Null when it did not answer.
     *
     * @return array{0: int, 1: array<string, mixed>}|null
     */
    public function tell(string $server, array $payload): ?array
    {
        try {
            $peer = FederationPeer::query()->where('server_id', $server)->first();
            if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '' || ! $this->linked($server)) {
                return null;
            }
            $response = $this->client->post((string) $peer->url, HostedInboxHost::WIRE_PATH, $payload);
            $body = $response->json();

            return is_array($body) && isset($body['state']) ? [$response->status(), $body] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    // ── Keys ─────────────────────────────────────────────────────────────────────────────────

    /** @return array{public: string, secret: string} one signing pair; the seal key comes from it */
    public static function newKey(): array
    {
        $pair = sodium_crypto_sign_keypair();

        return ['public' => base64_encode(sodium_crypto_sign_publickey($pair)), 'secret' => base64_encode(sodium_crypto_sign_secretkey($pair))];
    }

    public static function sign(string $text, string $secret): string
    {
        return base64_encode(sodium_crypto_sign_detached($text, (string) base64_decode($secret, true)));
    }

    public static function signedBy(string $text, string $signature, string $public): bool
    {
        $signature = base64_decode($signature, true);
        $public = base64_decode($public, true);

        return is_string($signature) && is_string($public) && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES && strlen($public) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && sodium_crypto_sign_verify_detached($signature, $text, $public);
    }

    public static function sealTo(string $public, string $text): ?string
    {
        try {
            return sodium_crypto_box_seal($text, sodium_crypto_sign_ed25519_pk_to_curve25519((string) base64_decode($public, true)));
        } catch (\SodiumException) {
            return null;
        }
    }

    public static function openWith(string $secret, string $sealed): ?string
    {
        try {
            $secret = (string) base64_decode($secret, true);
            $pair = sodium_crypto_box_keypair_from_secretkey_and_publickey(
                sodium_crypto_sign_ed25519_sk_to_curve25519($secret),
                sodium_crypto_sign_ed25519_pk_to_curve25519(sodium_crypto_sign_publickey_from_secretkey($secret)),
            );
            $text = sodium_crypto_box_seal_open($sealed, $pair);

            return $text === false ? null : $text;
        } catch (\SodiumException) {
            return null;
        }
    }
}
