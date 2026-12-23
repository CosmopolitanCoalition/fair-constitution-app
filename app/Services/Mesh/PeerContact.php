<?php

namespace App\Services\Mesh;

use App\Models\FederationPeer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0619 - notes each contact with a known node on that node's own row, for the mesh health page.
 *
 *   answered   the other node answered a message from this node (any answer)
 *   failed     the other node did not answer, or its answer was a fault
 *   received   the other node sent this node a signed message
 *
 * The peer channel calls these steps (FederationClient for the messages this node sends,
 * VerifyPeerSignature for the messages it takes). A note never stops a message: every step
 * catches its own errors. A good contact is written at most once in each half minute, so a
 * busy link adds few writes. An error is always written. The writes touch one small row by key.
 */
class PeerContact
{
    /** A good contact closer to the last one than this is not written again. */
    private const QUIET_SECONDS = 30;

    /** Whether the columns exist, kept for each application instance. */
    private static ?\WeakMap $hasColumns = null;

    /** True when the node rows hold the contact columns. A box before its database update has none. */
    public static function ready(): bool
    {
        $app = app();
        self::$hasColumns ??= new \WeakMap;
        if (! isset(self::$hasColumns[$app])) {
            try {
                self::$hasColumns[$app] = Schema::hasTable('federation_peers') && Schema::hasColumn('federation_peers', 'last_error_at');
            } catch (\Throwable) {
                return false;
            }
        }

        return (bool) self::$hasColumns[$app];
    }

    /** The other node at $baseUrl answered. An answer that is a fault is noted as an error. */
    public static function answered(string $baseUrl, Response $response, bool $readBody = true): void
    {
        try {
            if (! self::ready()) {
                return;
            }
            $url = rtrim($baseUrl, '/');
            $status = $response->status();
            // A streamed answer is read by the caller only, so its body is not read here.
            $state = $readBody ? $response->json('state') : null;
            // An answer that carries a state is the endpoint speaking, even with a 404 or a 409.
            $problem = is_string($state) && $state !== '' ? null : self::problemOf($status);
            if ($problem !== null) {
                self::noteError($url, $problem);

                return;
            }
            // An answer after an error is always written, so the page shows at once that the node is back.
            DB::table('federation_peers')->whereIn('url', [$url, $url.'/'])
                ->where(fn ($q) => $q->whereNull('last_answer_at')->orWhere('last_answer_at', '<', now()->subSeconds(self::QUIET_SECONDS))
                    ->orWhereColumn('last_error_at', '>=', 'last_answer_at'))
                ->update(['last_answer_at' => now()]);
        } catch (\Throwable) {
            // A note is never a reason for a message to fail.
        }
    }

    /** Sending to the other node at $baseUrl failed before any answer came back. */
    public static function failed(string $baseUrl, \Throwable $e): void
    {
        try {
            if (! self::ready()) {
                return;
            }
            self::noteError(rtrim($baseUrl, '/'), $e instanceof ConnectionException
                ? __('The other node did not answer. It may be switched off, or its address may have changed.')
                : __('This node could not send a message to the other node.'));
        } catch (\Throwable) {
            // A note is never a reason for a message to fail.
        }
    }

    /** A known node sent this node a signed message that passed the check. */
    public static function received(FederationPeer $peer): void
    {
        try {
            if (! self::ready()) {
                return;
            }
            DB::table('federation_peers')->where('id', $peer->id)
                ->where(fn ($q) => $q->whereNull('last_received_at')->orWhere('last_received_at', '<', now()->subSeconds(self::QUIET_SECONDS)))
                ->update(['last_received_at' => now()]);
        } catch (\Throwable) {
            // A note is never a reason for a message to fail.
        }
    }

    /** The plain sentence for an answer that is a fault, or null when the answer is not one. */
    public static function problemOf(int $status): ?string
    {
        return match (true) {
            $status >= 200 && $status < 400 => null,
            $status === 401, $status === 403 => __('The other node did not accept the signature of this node. Its trust in this node may have ended.'),
            $status === 404 => __('The other node does not take this kind of message, or its links to other nodes are switched off.'),
            $status === 429 => __('The other node asked this node to send fewer messages for a while.'),
            $status >= 500 => __('The other node had a fault and did not take the message.'),
            default => __('The other node refused the message.'),
        };
    }

    private static function noteError(string $url, string $problem): void
    {
        // The stored address of a node may end with a slash. Both forms are the same node.
        DB::table('federation_peers')->whereIn('url', [$url, $url.'/'])->update(['last_error' => mb_substr($problem, 0, 300), 'last_error_at' => now()]);
    }
}
