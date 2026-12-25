<?php

namespace App\Services\OutsideArchive\Connected\Readers;

use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\Connected\AccountPosts;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;

/** W-1114. The public videos of a TikTok account. TikTok gives the text and the address of a video this way, not its file. */
class TikTokPosts extends AccountPosts
{
    public function platform(): string
    {
        return 'tiktok';
    }

    public function start(PendingRequest $client, array $config): array
    {
        return [];
    }

    public function page(PendingRequest $client, array $about, ?string $at, Carbon $since): array
    {
        $json = $this->ask($client, '/video/list/', ['fields' => 'id,title,video_description,create_time,share_url'], ['max_count' => 20] + ($at !== null ? ['cursor' => (int) $at] : []));
        $posts = [];
        foreach (self::many(data_get($json, 'data.videos')) as $v) {
            $id = self::text($v['id'] ?? null);
            if ($id === '') {
                continue;
            }
            $link = self::link($v['share_url'] ?? null);
            $posts[] = new ArchivedPost(
                basis: 'video'."\0".$id, at: self::date($v['create_time'] ?? null), text: self::text($v['video_description'] ?? null) ?: self::text($v['title'] ?? null), kind: 'video',
                media: $link !== null ? [['link' => $link]] : [], outsideId: $id, link: $link,
            );
        }

        return ['posts' => $posts, 'next' => data_get($json, 'data.has_more') === true ? (self::text(data_get($json, 'data.cursor')) ?: null) : null];
    }
}
