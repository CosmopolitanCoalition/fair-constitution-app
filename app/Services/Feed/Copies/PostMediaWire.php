<?php

namespace App\Services\Feed\Copies;

use App\Services\Federation\InstanceIdentityService;
use App\Services\Feed\PostReach;

/**
 * Lane media-copies (W-0754). The words both nodes use for post media copies.
 *
 * The owner's node answers a permit or a check with the same sealed answer as the posts list
 * (PostReach::seal): the payload names the protocol, the owner's node, the link, a one-time value
 * from the asking node and the time, and it is signed with the owner's node key. open() checks
 * every one of those before it reads the data.
 *
 * A reader is named to the owner's node by an opaque value made from the link and the reader's
 * id on the reading node. The owner's node never learns the id.
 */
final class PostMediaWire
{
    public const PERMIT_PATH = '/api/federation/post-media/permit';

    public const RANGE_PATH = '/api/federation/post-media/range';

    public const CHECK_PATH = '/api/federation/post-media/check';

    public const NOTICE_PATH = '/api/federation/post-media/notice';

    /** The answers of the owner's node that end the post on the reading node. */
    public const GONE = ['gone', 'no_link', 'no_grant', 'not_offered', 'not_found'];

    /** An answer dated this far from this node's clock, in seconds, is refused. */
    private const CLOCK_SLACK_SECONDS = 300;

    /** The largest sealed answer this node reads, in bytes. */
    public const MAX_ANSWER_BYTES = 262144;

    /** The most items one check or one notice names. */
    public const MAX_ITEMS = 100;

    /** The opaque value that names one reader under one link. */
    public static function readerRef(string $wireId, string $userId): string
    {
        return hash('sha256', 'cga-post-reader|'.strtolower($wireId).'|'.strtolower($userId));
    }

    public static function wellFormedRef(mixed $ref): bool
    {
        return is_string($ref) && preg_match('/^[0-9a-f]{64}$/', $ref) === 1;
    }

    public static function wellFormedNonce(mixed $nonce): bool
    {
        return is_string($nonce) && preg_match('/^[A-Za-z0-9]{16,64}$/', $nonce) === 1;
    }

    /**
     * Opens a sealed answer of the owner's node. Null when any check fails.
     *
     * @return array<string, mixed>|null the data of the answer
     */
    public static function open(mixed $envelope, string $serverId, string $publicKey, string $wireId, string $nonce): ?array
    {
        if (! is_array($envelope) || ($envelope['protocol'] ?? null) !== PostReach::PROTOCOL
            || ! is_string($envelope['payload'] ?? null) || ! is_string($envelope['signature'] ?? null)
            || strlen($envelope['payload']) > self::MAX_ANSWER_BYTES) {
            return null;
        }
        if ($publicKey === '' || ! InstanceIdentityService::verify($publicKey, $envelope['payload'], $envelope['signature'])) {
            return null;
        }
        $doc = json_decode($envelope['payload'], true);
        if (! is_array($doc) || ($doc['protocol'] ?? null) !== PostReach::PROTOCOL || (int) ($doc['version'] ?? 0) !== PostReach::VERSION
            || strtolower((string) ($doc['server_id'] ?? '')) !== strtolower($serverId)
            || ($doc['link'] ?? null) !== $wireId || ! is_string($doc['nonce'] ?? null) || ! hash_equals($nonce, $doc['nonce'])
            || abs(now()->timestamp - (int) ($doc['issued_at'] ?? 0)) > self::CLOCK_SLACK_SECONDS
            || ! is_array($doc['data'] ?? null)) {
            return null;
        }

        return $doc['data'];
    }

    /** The key of one file of one post in a check: "post:file". */
    public static function itemKey(string $postId, string $fileId): string
    {
        return strtolower($postId).':'.strtolower($fileId);
    }
}
