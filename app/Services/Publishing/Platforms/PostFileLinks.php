<?php

namespace App\Services\Publishing\Platforms;

use App\Services\Publishing\PostDraft;
use Illuminate\Support\Facades\URL;

/**
 * Lane platform-posts (W-0643). Short-lived signed links to the files of a post.
 *
 * Instagram and Threads take no file in the call. They fetch each file from a web address. The node
 * gives them a signed link that works for a short time, and only while the post is being sent
 * (OutsidePostFileController checks both). The link names the post and the place of the file in the
 * post. It holds no key and no token of any platform. The node must be reachable from the internet
 * at its own address (APP_URL), for example through its tunnel.
 */
final class PostFileLinks
{
    public const ROUTE = 'outside-posts.file';

    /** The signed link to file number $index of the post, or null when the post has no id. */
    public static function url(PostDraft $draft, int $index): ?string
    {
        if ($draft->id === null) {
            return null;
        }
        $minutes = max(5, (int) config('outside_platforms.file_link_minutes', 60));

        // The signature covers the path and the query only. The node's public address (APP_URL) goes in
        // front, because a queued send has no request whose host could be used.
        $path = URL::temporarySignedRoute(self::ROUTE, now()->addMinutes($minutes), ['id' => $draft->id, 'n' => $index], false);

        return rtrim((string) config('app.url', ''), '/').$path;
    }

    /** True when the node's own address can be reached from the internet: https and a public name. */
    public static function publicNode(): bool
    {
        $url = (string) config('app.url', '');
        $p = parse_url($url);
        $host = strtolower((string) ($p['host'] ?? ''));
        if (($p['scheme'] ?? '') !== 'https' || $host === '' || ! str_contains($host, '.')) {
            return false;
        }
        foreach (['.localhost', '.local', '.lan', '.internal', '.home.arpa'] as $end) {
            if (str_ends_with($host, $end)) {
                return false;
            }
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }

        return true;
    }

    /** The sentence for a platform that must fetch files from a node it cannot reach. */
    public static function notPublic(string $platform): string
    {
        return __(':platform fetches the files of a post from this box. This box is not reachable from the internet at a secure address yet. Set up public access for this box first.', ['platform' => $platform]);
    }
}
