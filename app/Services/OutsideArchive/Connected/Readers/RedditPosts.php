<?php

namespace App\Services\OutsideArchive\Connected\Readers;

use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\Connected\AccountPosts;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;

/** W-1114. Own posts of a Reddit account, with their pictures. Comments are not read. */
class RedditPosts extends AccountPosts
{
    public function platform(): string
    {
        return 'reddit';
    }

    public function start(PendingRequest $client, array $config): array
    {
        $name = self::text($config['_account'] ?? null);

        return ['name' => $name !== '' ? $name : self::need($this->ask($client, '/api/v1/me'), 'name')];
    }

    public function page(PendingRequest $client, array $about, ?string $at, Carbon $since): array
    {
        $json = $this->ask($client, '/user/'.rawurlencode($about['name']).'/submitted', ['sort' => 'new', 'limit' => 100, 'raw_json' => 1] + ($at !== null ? ['after' => $at] : []));
        $posts = [];
        foreach (self::many(data_get($json, 'data.children')) as $c) {
            $p = self::many($c['data'] ?? null);
            $id = self::text($p['id'] ?? null);
            if ($id === '') {
                continue;
            }
            $url = self::link($p['url'] ?? null);
            $files = array_map(fn ($m) => self::file(data_get($m, 's.u') ?? data_get($m, 's.gif')), array_values(self::many($p['media_metadata'] ?? null)));
            $files[] = self::file(data_get($p, 'secure_media.reddit_video.fallback_url'));
            $picture = $url !== null && preg_match('#^https://i\.redd\.it/#i', $url) === 1;
            $files[] = $picture ? self::file($url) : null;
            $files = array_values(array_filter($files));
            // A post of another person that was shared again keeps its address, not its files.
            $again = self::many($p['crosspost_parent_list'] ?? null) !== [];
            $sub = self::text($p['subreddit'] ?? null);
            $posts[] = new ArchivedPost(
                basis: 'post'."\0".$id, at: self::date(isset($p['created_utc']) ? (int) $p['created_utc'] : null), text: $again ? '' : self::text($p['selftext'] ?? null), media: $again ? [] : $files,
                outsideId: $id, title: self::text($p['title'] ?? null) ?: null, link: self::link('https://www.reddit.com'.self::text($p['permalink'] ?? null)),
                sharedLink: ! ($p['is_self'] ?? false) && ($again || $files === []) ? $url : null, place: $sub !== '' ? 'r/'.$sub : null,
            );
        }

        return ['posts' => $posts, 'next' => self::text(data_get($json, 'data.after')) ?: null];
    }
}
