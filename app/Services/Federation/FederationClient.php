<?php

namespace App\Services\Federation;

use App\Services\Mesh\PeerContact;
use App\Services\PrivateNetwork\PrivatePath;
use Illuminate\Http\Client\ConnectionException;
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
     * W-1112: a message to a linked box goes over the private network when that box is there, and over the
     * given address when it is not. `exact` => true sends it to the given address only. The transport ladder
     * uses that, because it tries each address itself.
     *
     * @param  array{stream?: bool, exact?: bool}  $options
     */
    public function get(string $baseUrl, string $path, array $query = [], ?int $timeoutSeconds = null, array $options = []): Response
    {
        $target = $path.($query !== [] ? '?'.http_build_query($query) : '');

        return $this->send('GET', $baseUrl, $target, '', $timeoutSeconds, ($options['stream'] ?? false) === true, ($options['exact'] ?? false) === true);
    }

    /** A caller that must not wait long passes its own timeout in seconds. Null keeps the default. For $options see get(). */
    public function post(string $baseUrl, string $path, array $payload = [], ?int $timeoutSeconds = null, array $options = []): Response
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->send('POST', $baseUrl, $path, (string) $body, $timeoutSeconds, false, ($options['exact'] ?? false) === true);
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
        if (PrivatePath::addressIn($url) !== null) {
            return PrivatePath::proxy();
        }

        $proxy = config('cga.federation_proxy');

        return $proxy !== null && $proxy !== '' ? (string) $proxy : null;
    }

    private function send(string $method, string $baseUrl, string $requestTarget, string $body, ?int $timeoutSeconds = null, bool $stream = false, bool $exact = false): Response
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

        // WAN-tunable (Phase G, G8b): a real cross-NAT link needs more than the LAN
        // 20s. An explicit override lets a cheap maintenance probe use a SHORT timeout
        // (CLK-20) so a dead rung never spends the full tail budget. The signing seam is
        // unchanged either way — only how long we wait for the survivor.
        $timeout = max(1, $timeoutSeconds ?? (int) config('cga.federation_http_timeout_seconds', 60));

        // mesh-health lane (W-0619): the answer or the failure of the other node is noted on its row for the mesh health page.
        try {
            // W-1112: the private network first. The same signed bytes go over the given address when nothing was sent there.
            // A long file keeps the given address: a stream that breaks half way cannot change its way.
            $private = $exact || $stream ? null : app(PrivatePath::class)->routeFor($baseUrl, $requestTarget);
            $response = ($private === null ? null : $this->tryPrivate($method, $private, $requestTarget, $headers, $body, $timeout))
                ?? $this->dial($method, $baseUrl, $requestTarget, $headers, $body, $timeout, $stream);
        } catch (\Throwable $e) {
            PeerContact::failed($baseUrl, $e);
            throw $e;
        }
        PeerContact::answered($baseUrl, $response, ! $stream);

        return $response;
    }

    /** One request over one address. */
    private function dial(string $method, string $baseUrl, string $requestTarget, array $headers, string $body, int $timeout, bool $stream = false): Response
    {
        $url = rtrim($baseUrl, '/').$requestTarget;
        $request = Http::withHeaders($headers)->timeout($timeout)->acceptJson();

        // Route .onion (and any globally-proxied) traffic through the SOCKS seam.
        // Default config is null → no proxy option → existing calls are unchanged.
        $proxy = $this->proxyFor($url);
        if ($proxy !== null) {
            $request = $request->withOptions(['proxy' => $proxy]);
        }
        if (PrivatePath::addressIn($url) !== null) {
            // The private network answers fast or not at all. The given address must still get its turn.
            $request = $request->connectTimeout(min(5, $timeout));
        }
        if ($stream) {
            $request = $request->withOptions(['stream' => true]);
        }

        return $method === 'GET' ? $request->get($url) : $request->withBody($body, 'application/json')->post($url);
    }

    /**
     * W-1112: the request over the private network, or null when it did not reach the other box. A request
     * that was sent and got no answer is not sent a second time: the other box may have done it already.
     */
    private function tryPrivate(string $method, string $url, string $requestTarget, array $headers, string $body, int $timeout): ?Response
    {
        try {
            $response = $this->dial($method, $url, $requestTarget, $headers, $body, $timeout);
            // The guard of the other box answers 503 in its own words when its web server is away. The app answers in JSON.
            if ($response->status() !== 503 || str_contains(strtolower($response->header('Content-Type')), 'json')) {
                return $response;
            }
        } catch (ConnectionException $e) {
            $cause = $e->getPrevious();
            $context = $cause instanceof \GuzzleHttp\Exception\ConnectException || $cause instanceof \GuzzleHttp\Exception\RequestException ? $cause->getHandlerContext() : [];
            if ($method !== 'GET' && ($context['request_size'] ?? 0) > 0) {
                app(PrivatePath::class)->rest($url);
                throw $e;
            }
        }
        app(PrivatePath::class)->rest($url);

        return null;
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
