<?php

namespace App\Services\Publishing\Platforms;

use Illuminate\Http\Client\Response;

/**
 * Lane platform-posts (W-0643). The error codes of Meta's Graph interface (Facebook Pages,
 * Instagram, Threads) as plain sentences. Meta answers {"error": {"message", "code", "error_subcode"}}.
 * The codes come from Meta's public list of error codes. Unverified until a test account is used.
 */
final class MetaErrors
{
    /** Code => [sentence, whether a later try can help]. ":name" is the platform's name. */
    private const CODES = [
        190 => [':name no longer accepts the sign-in of this account. Sign in again on the connections page.', false],
        102 => [':name no longer accepts the sign-in of this account. Sign in again on the connections page.', false],
        10 => [':name says the account lacks a permission this post needs. Sign in again and allow every permission the node asks for.', false],
        200 => [':name says the account lacks a permission this post needs. Sign in again and allow every permission the node asks for.', false],
        4 => [':name says the app sent too many requests. The node tries again later.', true],
        17 => [':name says the account sent too many requests. The node tries again later.', true],
        32 => [':name says the Page sent too many requests. The node tries again later.', true],
        613 => [':name says the account sent too many requests. The node tries again later.', true],
        9007 => [':name has not finished the file yet. The node tries again later.', true],
        368 => [':name blocked this post for now under its rules on misuse.', false],
        506 => [':name refuses a post that repeats an earlier post.', false],
        324 => [':name could not read the picture file.', false],
        352 => [':name does not take this video format.', false],
        100 => [':name refused a value of the post. Check the Page ID or account ID on the connections page.', false],
    ];

    /** @return array{0: string, 1: bool}|null */
    public static function known(Response $r, string $name): ?array
    {
        $code = $r->json('error.code');
        if (! is_numeric($code) || ! isset(self::CODES[(int) $code])) {
            return null;
        }
        [$sentence, $retry] = self::CODES[(int) $code];

        return [str_replace(':name', $name, $sentence), $retry];
    }
}
