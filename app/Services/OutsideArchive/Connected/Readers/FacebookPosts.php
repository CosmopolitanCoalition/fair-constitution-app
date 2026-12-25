<?php

namespace App\Services\OutsideArchive\Connected\Readers;

use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\Connected\AccountPosts;
use App\Services\OutsideArchive\Connected\ReadRefused;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;

/**
 * W-1114. The posts of a Facebook Page. Facebook gives the posts of a personal profile only in its
 * export file. The key of the Page is asked for in each run and is never saved.
 */
class FacebookPosts extends AccountPosts
{
    public function platform(): string
    {
        return 'facebook';
    }

    public function start(PendingRequest $client, array $config): array
    {
        $page = (string) preg_replace('/\D/', '', self::text($config['page_id'] ?? null));
        if ($page === '') {
            throw new ReadRefused('setting', 'setting', 'page_id');
        }
        $client->withToken(self::need($this->ask($client, '/'.$page, ['fields' => 'access_token']), 'access_token'));

        return ['id' => $page];
    }

    public function page(PendingRequest $client, array $about, ?string $at, Carbon $since): array
    {
        $json = $this->ask($client, '/'.rawurlencode($about['id']).'/published_posts', [
            'fields' => 'id,message,created_time,permalink_url,attachments{media_type,media,url,unshimmed_url,description,subattachments{media_type,media,url,description}}',
            'limit' => 50, 'since' => $since->getTimestamp(),
        ] + ($at !== null ? ['after' => $at] : []));
        $posts = [];
        foreach (self::many($json['data'] ?? null) as $p) {
            $id = self::text($p['id'] ?? null);
            if ($id === '') {
                continue;
            }
            $files = [];
            $shared = null;
            $kind = 'post';
            foreach (self::many(data_get($p, 'attachments.data')) as $a) {
                $type = self::text($a['media_type'] ?? null);
                if (in_array($type, ['link', 'share'], true)) { // the picture belongs to the shared page
                    $shared ??= self::link($a['unshimmed_url'] ?? $a['url'] ?? null);

                    continue;
                }
                $kind = $type === 'video' ? 'video' : $kind;
                foreach (self::many(data_get($a, 'subattachments.data')) ?: [$a] as $f) {
                    $files[] = self::file(data_get($f, 'media.source') ?? data_get($f, 'media.image.src'));
                }
            }
            $posts[] = new ArchivedPost(
                basis: 'post'."\0".$id, at: self::date($p['created_time'] ?? null), text: self::text($p['message'] ?? null), kind: $kind,
                media: array_values(array_filter($files)), outsideId: $id, link: self::link($p['permalink_url'] ?? null), sharedLink: $shared,
            );
        }

        return ['posts' => $posts, 'next' => self::metaNext($json)];
    }
}
