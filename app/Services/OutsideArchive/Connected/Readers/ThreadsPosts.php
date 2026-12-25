<?php

namespace App\Services\OutsideArchive\Connected\Readers;

use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\Connected\AccountPosts;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;

/** W-1114. Own posts of a Threads account. A repost of another person's post is left out. */
class ThreadsPosts extends AccountPosts
{
    public function platform(): string
    {
        return 'threads';
    }

    public function start(PendingRequest $client, array $config): array
    {
        return [];
    }

    public function page(PendingRequest $client, array $about, ?string $at, Carbon $since): array
    {
        $json = $this->ask($client, '/me/threads', [
            'fields' => 'id,media_type,media_url,permalink,text,timestamp,alt_text,link_attachment_url,children{media_url,media_type,alt_text}', 'limit' => 50, 'since' => $since->getTimestamp(),
        ] + ($at !== null ? ['after' => $at] : []));
        $posts = [];
        foreach (self::many($json['data'] ?? null) as $p) {
            $id = self::text($p['id'] ?? null);
            if ($id === '' || ($p['media_type'] ?? '') === 'REPOST_FACADE') {
                continue;
            }
            $files = self::many(data_get($p, 'children.data')) ?: [$p];
            $posts[] = new ArchivedPost(
                basis: 'post'."\0".$id, at: self::date($p['timestamp'] ?? null), text: self::text($p['text'] ?? null),
                media: array_values(array_filter(array_map(fn ($f) => self::file($f['media_url'] ?? null, $f['alt_text'] ?? null), $files))),
                outsideId: $id, link: self::link($p['permalink'] ?? null), sharedLink: self::link($p['link_attachment_url'] ?? null),
            );
        }

        return ['posts' => $posts, 'next' => self::metaNext($json)];
    }
}
