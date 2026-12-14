<?php

namespace App\Services\Federation;

use Illuminate\Support\Facades\Cache;

/**
 * W-0658 (lane sec-hostile-node) - the second form of the signed peer request.
 *
 * The first form signs METHOD, path, time and body. It does not name the node the request is for,
 * and it carries no single-use value. So a node that received a signed request could send the same
 * bytes on to a third node that also trusts the sender, within the time window, and the same
 * request could be sent again unchanged.
 *
 * The second form adds two headers and signs them too:
 *   X-Federation-Nonce     a random value that the receiver takes once only
 *   X-Federation-Audience  the server id of the node the request is for (empty when the sender
 *                          does not know it yet, for example the first contact)
 *
 * The receiver checks the second form whenever the nonce header is present. A request in the
 * second form cannot be turned into the first form: the signature covers other bytes. The sender
 * uses the second form when cga.federation_sign_v2 is on. The receiver refuses the first form on
 * pinned routes when cga.federation_require_v2 is on. Both are off by default, so a mesh with
 * older nodes keeps working; the run sheet in docs/operations/SECURITY_RUN.md turns them on.
 */
class PeerSignatureV2
{
    public const NONCE_HEADER = 'X-Federation-Nonce';

    public const AUDIENCE_HEADER = 'X-Federation-Audience';

    /** The exact bytes both sides sign and check. */
    public static function signingString(string $method, string $requestTarget, int $timestamp, string $nonce, string $audience, string $body): string
    {
        return "cga-v2\n".strtoupper($method)."\n".$requestTarget."\n".$timestamp."\n".$nonce."\n".strtolower($audience)."\n".hash('sha256', $body);
    }

    /** A nonce is 16 to 64 letters, digits, dashes or underscores. */
    public static function wellFormedNonce(string $nonce): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{16,64}$/', $nonce) === 1;
    }

    /**
     * Takes a nonce of one sender. True the first time, false when the same sender used it before
     * within the time it is kept. The keep time covers the whole time window on both sides.
     */
    public static function claimNonce(string $serverId, string $nonce): bool
    {
        $window = max(1, (int) config('cga.federation_replay_window', 300));

        return Cache::add('fed-nonce:'.hash('sha256', strtolower($serverId).'|'.$nonce), 1, 2 * $window + 60);
    }
}
