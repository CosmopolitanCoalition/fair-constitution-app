<?php

namespace App\Services\Publishing;

/**
 * Lane post-queue (W-0642). What one send gave back: the id of the post on the platform, or one
 * plain failure sentence. $retry says whether a later try can help (the platform did not answer)
 * or not (the platform refused the post).
 */
final class PostResult
{
    private function __construct(
        public readonly bool $sent,
        public readonly ?string $outsideId,
        public readonly ?string $url,
        public readonly ?string $failure,
        public readonly bool $retry,
    ) {}

    /** The platform took the post. $url is the public address of the post, when the platform gives one. */
    public static function sent(string $outsideId, ?string $url = null): self
    {
        return new self(true, mb_substr($outsideId, 0, 200), $url !== null ? mb_substr($url, 0, 500) : null, null, false);
    }

    /** The post did not go. The sentence is shown to the owner. It never holds a key, a token or an account name. */
    public static function failed(string $sentence, bool $retry = true): self
    {
        return new self(false, null, null, mb_substr($sentence, 0, 400), $retry);
    }
}
