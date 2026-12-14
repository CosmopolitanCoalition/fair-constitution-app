<?php

namespace App\Services\Sites;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane sites (W-0748): the posts a site shows to a visitor who is not signed in.
 *
 * Only a post its author gave the audience "public" is shown. A reply, a deleted post and a post
 * that was taken down are never shown. A post to a household, an organization, a circle, a
 * community or only the author never reaches a site. The read takes the newest posts of one
 * author through the author index, so it never scans the posts table.
 *
 * A post belongs to a person. A household, an organization or a community has no post of its own
 * yet, so its site shows no posts. The long-posts lane extends forOwner() for those owners.
 */
class SitePublicPosts
{
    public const MAX = 20;

    private const MAX_CHARS = 2000;

    /** @return list<array{lines: list<string>, date: string|null}> */
    public function forOwner(string $ownerType, string $ownerId, int $count): array
    {
        if ($ownerType !== 'user' || ! Str::isUuid($ownerId) || ! Schema::hasTable('feed_posts')) {
            return [];
        }

        return DB::table('feed_posts')->where('author_id', $ownerId)->whereNull('parent_id')->where('scope', 'public')
            ->whereNull('deleted_at')->whereNull('taken_down_at')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(max(1, min(self::MAX, $count)))
            ->get(['body', 'created_at'])
            ->map(fn ($p) => [
                'lines' => array_values(array_filter(array_map('trim', explode("\n", mb_substr((string) $p->body, 0, self::MAX_CHARS))), fn ($l) => $l !== '')),
                'date' => $p->created_at === null ? null : Carbon::parse($p->created_at)->toDateString(),
            ])->values()->all();
    }
}
