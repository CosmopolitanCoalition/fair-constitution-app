<?php

namespace App\Services\Reach;

use App\Models\FederationPeer;
use App\Services\Federation\FederationClient;
use App\Services\Node\PublicAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane S2 (wn-reach-check) - whether ports 80 and 443 reach this box from outside.
 *
 * No third-party account is used. A linked node of the mesh is asked, by a signed request, to try.
 * The linked node tries only the address the request came from, only ports 80 and 443, and only
 * the open check path (/reach-check). This box puts a one-time value behind that path while the
 * question runs, so an answer from the router or from another site never counts as this box.
 *
 * ask() is the side of this box. answerFor() is the side of the linked node that tries.
 */
class PeerPortCheck
{
    public const WIRE_PATH = '/api/federation/reach-probe';

    public const PORTS = [80 => 'http', 443 => 'https'];

    public function __construct(private readonly FederationClient $client) {}

    /**
     * Null when no linked node can be asked. Otherwise one of:
     *   ['state' => 'silent']                                   no linked node answered
     *   ['state' => 'private', 'seen' => ip]                    the linked node saw a home-network address
     *   ['state' => 'done', 'seen' => ip, 'ports' => [80 => bool, 443 => bool]]
     *
     * @return array<string, mixed>|null
     */
    public function ask(): ?array
    {
        $peers = $this->peers();
        if ($peers === []) {
            return null;
        }
        $nonce = Str::random(40);
        Cache::put(PublicAccess::CACHE_KEY, $nonce, 90);
        $timeout = (int) ceil(max(1.0, (float) config('cga.network_check.timeout_seconds', 5)) * 3);
        try {
            foreach ($peers as $peer) {
                try {
                    $res = $this->client->post((string) $peer->url, self::WIRE_PATH, [], $timeout);
                } catch (\Throwable) {
                    continue;
                }
                if (! $res->successful()) {
                    continue;
                }
                $body = $res->json();
                if (is_array($body)) {
                    return self::read($body, $nonce);
                }
            }
        } finally {
            Cache::forget(PublicAccess::CACHE_KEY);
        }

        return ['state' => 'silent'];
    }

    /**
     * Reads a linked node's answer. A port counts only when the check path answered with the hash of
     * this run's one-time value.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public static function read(array $body, string $nonce): array
    {
        $seen = filter_var($body['seen'] ?? null, FILTER_VALIDATE_IP) ? (string) $body['seen'] : null;
        if (($body['state'] ?? null) === 'private') {
            return ['state' => 'private', 'seen' => $seen];
        }
        if (($body['state'] ?? null) !== 'done' || ! is_array($body['ports'] ?? null)) {
            return ['state' => 'silent'];
        }
        $want = hash('sha256', $nonce);
        $ports = [];
        foreach (array_keys(self::PORTS) as $port) {
            $p = $body['ports'][$port] ?? $body['ports'][(string) $port] ?? null;
            $reach = is_array($p) ? ($p['reach'] ?? null) : null;
            $ports[$port] = is_string($reach) && hash_equals($want, $reach);
        }

        return ['state' => 'done', 'seen' => $seen, 'ports' => $ports];
    }

    /**
     * The side of the linked node. Tries the caller's own address on ports 80 and 443 at the check
     * path and returns what answered. A home-network or reserved address is not tried.
     *
     * @return array<string, mixed>
     */
    public static function answerFor(string $callerIp): array
    {
        if (! NetworkCheck::isPublic($callerIp)) {
            return ['state' => 'private', 'seen' => filter_var($callerIp, FILTER_VALIDATE_IP) ? $callerIp : null];
        }
        $host = str_contains($callerIp, ':') ? '['.$callerIp.']' : $callerIp;
        $timeout = max(1.0, (float) config('cga.network_check.timeout_seconds', 5));
        $ports = [];
        foreach (self::PORTS as $port => $scheme) {
            try {
                // One request per port. No redirect is followed. An address has no certificate for its own name.
                $res = Http::timeout($timeout)->connectTimeout($timeout)->withoutRedirecting()->withoutVerifying()
                    ->withHeaders(['User-Agent' => 'network-check'])->acceptJson()->get("$scheme://$host".PublicAccess::CHECK_PATH);
                $reach = null;
                try {
                    $reach = $res->json('reach');
                } catch (\Throwable) {
                    // Not JSON: another site answered.
                }
                $ports[$port] = ['answered' => true, 'reach' => is_string($reach) ? mb_substr($reach, 0, 128) : null];
            } catch (\Throwable) {
                $ports[$port] = ['answered' => false, 'reach' => null];
            }
        }

        return ['state' => 'done', 'seen' => $callerIp, 'ports' => $ports];
    }

    /** @return list<FederationPeer> trusted peers with an address and a key, the most recently heard first */
    private function peers(): array
    {
        try {
            if (! Schema::hasTable('federation_peers')) {
                return [];
            }
            $limit = max(1, (int) config('cga.network_check.peer_limit', 2));

            return FederationPeer::query()->orderByDesc('last_heartbeat_at')->limit(25)->get()
                ->filter(fn ($p) => $p->isTrusted() && trim((string) $p->url) !== '' && trim((string) $p->public_key) !== '')
                ->take($limit)->values()->all();
        } catch (\Throwable) {
            return [];
        }
    }
}
