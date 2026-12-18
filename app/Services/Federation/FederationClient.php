<?php

namespace App\Services\Federation;

use App\Services\Mesh\PeerContact;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Signed server-to-server HTTP client for the federation mesh (Phase F).
 *
 * Every outbound peer request is signed with this instance's Ed25519 key over a
 * canonical string the receiving VerifyPeerSignature middleware reconstructs
 * BYTE-FOR-BYTE:
 *
 *   METHOD \n REQUEST_TARGET \n TIMESTAMP \n sha256(raw_body)
 *
 * where REQUEST_TARGET is the path plus query (no host), so any in-transit
 * mutation of the method, path, query, or body invalidates the signature.
 */
class FederationClient
{
    public function __construct(private readonly InstanceIdentityService $identity) {}

    /**
     * `stream` => true in $options leaves the body unread: the caller reads as much as it allows
     * (a map file page, W-0794). The contact note then reads the status only.
     *
     * @param  array{stream?: bool}  $options
     */
    public function get(string $baseUrl, string $path, array $query = [], ?int $timeoutSeconds = null, array $options = []): Response
    {
        $target = $path.($query !== [] ? '?'.http_build_query($query) : '');

        return $this->send('GET', $baseUrl, $target, '', $timeoutSeconds, ($options['stream'] ?? false) === true);
    }

    /** A caller that must not wait long passes its own timeout in seconds. Null keeps the default. */
    public function post(string $baseUrl, string $path, array $payload = [], ?int $timeoutSeconds = null): Response
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->send('POST', $baseUrl, $path, (string) $body, $timeoutSeconds);
    }

    /**
     * The canonical string both sides sign/verify. MUST stay byte-identical
     * with VerifyPeerSignature::signingString().
     */
    public static function signingString(string $method, string $requestTarget, int $timestamp, string $body): string
    {
        return strtoupper($method)."\n".$requestTarget."\n".$timestamp."\n".hash('sha256', $body);
    }

    /**
     * The transport seam (Phase G, G8): the SAME signed bytes travel over any
     * channel. A `.onion` base URL is dialled through the configured SOCKS proxy
     * (a local Tor daemon); everything else (https, a tailnet address) is reached
     * directly unless a global proxy is set. Null = direct (the default).
     */
    public function proxyFor(string $url): ?string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($host !== '' && str_ends_with($host, '.onion')) {
            $socks = config('cga.federation_socks_proxy');

            return $socks !== null && $socks !== '' ? (string) $socks : null;
        }

        $proxy = config('cga.federation_proxy');

        return $proxy !== null && $proxy !== '' ? (string) $proxy : null;
    }

    private function send(string $method, string $baseUrl, string $requestTarget, string $body, ?int $timeoutSeconds = null, bool $stream = false): Response
    {
        // Lane node-block-receipts (W-0691): nothing is signed or sent to a node this node blocked.
        // The caller's queue keeps the message owed, as for a node that cannot be reached.
        if (\App\Services\Mesh\PeerBlocks::blocksAddress($baseUrl)) {
            throw new \App\Services\Mesh\PeerBlocked($this->audienceFor($baseUrl));
        }
        $timestamp = now()->timestamp;
        // W-0658 (lane sec-hostile-node): with cga.federation_sign_v2 on, the request is signed in the
        // second form, which names the node it is for and carries a nonce taken once only.
        $v2 = (bool) config('cga.federation_sign_v2', false);
        $nonce = $v2 ? bin2hex(random_bytes(16)) : '';
        $audience = $v2 ? $this->audienceFor($baseUrl) : '';
        $signature = $this->identity->sign($v2
            ? PeerSignatureV2::signingString($method, $requestTarget, $timestamp, $nonce, $audience, $body)
            : self::signingString($method, $requestTarget, $timestamp, $body));

        $headers = [
            'X-Federation-Server-Id' => $this->identity->serverId(),
            'X-Federation-Timestamp' => (string) $timestamp,
            'X-Federation-Signature' => $signature,
        ];
        if ($v2) {
            $headers[PeerSignatureV2::NONCE_HEADER] = $nonce;
            $headers[PeerSignatureV2::AUDIENCE_HEADER] = $audience;
        }

        $url = rtrim($baseUrl, '/').$requestTarget;

        // WAN-tunable (Phase G, G8b): a real cross-NAT link needs more than the LAN
        // 20s. An explicit override lets a cheap maintenance probe use a SHORT timeout
        // (CLK-20) so a dead rung never spends the full tail budget. The signing seam is
        // unchanged either way — only how long we wait for the survivor.
        $timeout = max(1, $timeoutSeconds ?? (int) config('cga.federation_http_timeout_seconds', 60));
        $request = Http::withHeaders($headers)->timeout($timeout)->acceptJson();

        // Route .onion (and any globally-proxied) traffic through the SOCKS seam.
        // Default config is null → no proxy option → existing calls are unchanged.
        $proxy = $this->proxyFor($url);
        if ($proxy !== null) {
            $request = $request->withOptions(['proxy' => $proxy]);
        }
        if ($stream) {
            $request = $request->withOptions(['stream' => true]);
        }

        // mesh-health lane (W-0619): the answer or the failure of the other node is noted on its row for the mesh health page.
        try {
            $response = $method === 'GET' ? $request->get($url) : $request->withBody($body, 'application/json')->post($url);
        } catch (\Throwable $e) {
            PeerContact::failed($baseUrl, $e);
            throw $e;
        }
        PeerContact::answered($baseUrl, $response, ! $stream);

        return $response;
    }

    /**
     * W-0658 (lane sec-hostile-node): the server id of the known node at this address, or an empty
     * text when no known node has it (a first contact). The address is compared with and without
     * its last slash, as the peer table stores both forms.
     */
    private function audienceFor(string $baseUrl): string
    {
        try {
            $url = rtrim($baseUrl, '/');
            $server = \App\Models\FederationPeer::query()->whereIn('url', [$url, $url.'/'])->value('server_id');
            if ($server === null && \Illuminate\Support\Facades\Schema::hasTable('federation_transports')) {
                $server = \Illuminate\Support\Facades\DB::table('federation_transports')->where('is_self', false)
                    ->whereIn('address', [$url, $url.'/'])->value('server_id');
            }

            return $server !== null ? (string) $server : '';
        } catch (\Throwable) {
            return '';
        }
    }
}
