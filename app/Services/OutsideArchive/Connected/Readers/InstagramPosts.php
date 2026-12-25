<?php

namespace App\Services\OutsideArchive\Connected\Readers;

use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\Connected\AccountPosts;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;

/** W-1114. Own posts and reels of an Instagram account, with their pictures and videos. */
class InstagramPosts extends AccountPosts
{
    public function platform(): string
    {
        return 'instagram';
    }

    public function start(PendingRequest $client, array $config): array
    {
        $id = self::text($config['ig_user_id'] ?? null);
        foreach ($id === '' ? self::many($this->ask($client, '/me/accounts', ['fields' => 'instagram_business_account', 'limit' => 100])['data'] ?? null) : [] as $page) {
            $id = $id !== '' ? $id : self::text(data_get($page, 'instagram_business_account.id'));
        }

        return ['id' => self::need(['id' => $id], 'id')];
    }

    public function page(PendingRequest $client, array $about, ?string $at, Carbon $since): array
    {
        $json = $this->ask($client, '/'.rawurlencode($about['id']).'/media', [
            'fields' => 'id,caption,media_type,media_product_type,media_url,permalink,timestamp,children{media_url,media_type}', 'limit' => 50,
        ] + ($at !== null ? ['after' => $at] : []));
        $posts = [];
        foreach (self::many($json['data'] ?? null) as $p) {
            $id = self::text($p['id'] ?? null);
            if ($id === '') {
                continue;
            }
            $files = self::many(data_get($p, 'children.data')) ?: [$p];
            $posts[] = new ArchivedPost(
                basis: 'post'."\0".$id, at: self::date($p['timestamp'] ?? null), text: self::text($p['caption'] ?? null),
                kind: self::text($p['media_product_type'] ?? null) === 'REELS' ? 'video' : 'post',
                media: array_values(array_filter(array_map(fn ($f) => self::file($f['media_url'] ?? null), $files))), outsideId: $id, link: self::link($p['permalink'] ?? null),
            );
        }

        return ['posts' => $posts, 'next' => self::metaNext($json)];
    }
}
