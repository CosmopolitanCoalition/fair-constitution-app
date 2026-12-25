<?php

namespace App\Services\OutsideArchive\Connected;

use App\Services\OutsideArchive\Connected\Readers\FacebookPosts;
use App\Services\OutsideArchive\Connected\Readers\InstagramPosts;
use App\Services\OutsideArchive\Connected\Readers\MastodonPosts;
use App\Services\OutsideArchive\Connected\Readers\RedditPosts;
use App\Services\OutsideArchive\Connected\Readers\ThreadsPosts;
use App\Services\OutsideArchive\Connected\Readers\TikTokPosts;
use App\Services\OutsideArchive\Connected\Readers\XPosts;
use App\Services\OutsideArchive\Connected\Readers\YouTubePosts;

/**
 * W-1114. The services whose connected account gives its own posts. A new reader is one line here.
 * LinkedIn and Discord do not give an app the own posts of a person: their export file is the way.
 */
final class AccountReaders
{
    /** @var array<string, class-string<AccountPosts>> */
    public const ALL = [
        'facebook' => FacebookPosts::class,
        'instagram' => InstagramPosts::class,
        'threads' => ThreadsPosts::class,
        'tiktok' => TikTokPosts::class,
        'youtube' => YouTubePosts::class,
        'x' => XPosts::class,
        'mastodon' => MastodonPosts::class,
        'reddit' => RedditPosts::class,
    ];

    public static function make(string $platform): ?AccountPosts
    {
        $class = self::ALL[$platform] ?? null;

        return $class !== null ? new $class : null;
    }
}
