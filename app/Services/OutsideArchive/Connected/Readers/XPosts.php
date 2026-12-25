<?php

namespace App\Services\OutsideArchive\Connected\Readers;

use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\Connected\AccountPosts;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;

/** W-1114. Own posts of an X account. X can charge the app for each post read, so only posts after the date are asked for. */
class XPosts extends AccountPosts
{
    public function platform(): string
    {
        return 'x';
    }

    public function overlapSeconds(): int
    {
        return 3600;
    }

    public function start(PendingRequest $client, array $config): array
    {
        $id = self::text($config['_account_id'] ?? null);

        return ['id' => $id !== '' ? $id : self::need($this->ask($client, '/users/me'), 'data.id')];
    }

    public function page(PendingRequest $client, array $about, ?string $at, Carbon $since): array
    {
        $json = $this->ask($client, '/users/'.rawurlencode($about['id']).'/tweets', [
            'max_results' => 100, 'exclude' => 'retweets', 'start_time' => $since->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'tweet.fields' => 'created_at,entities,note_tweet,referenced_tweets,attachments', 'expansions' => 'attachments.media_keys', 'media.fields' => 'url,type,alt_text,variants',
        ] + ($at !== null ? ['pagination_token' => $at] : []));
        $media = [];
        foreach (self::many(data_get($json, 'includes.media')) as $m) {
            $media[self::text($m['media_key'] ?? null)] = self::file($this->address($m), $m['alt_text'] ?? null);
        }
        $posts = [];
        foreach (self::many($json['data'] ?? null) as $t) {
            $id = self::text($t['id'] ?? null);
            $refs = array_column(self::many($t['referenced_tweets'] ?? null), 'type');
            if ($id === '' || in_array('retweeted', $refs, true)) {
                continue;
            }
            $long = is_array($t['note_tweet'] ?? null) && isset($t['note_tweet']['text']) ? $t['note_tweet'] : $t;
            $text = (string) ($long['text'] ?? '');
            $shared = null;
            foreach (self::many($long['entities']['urls'] ?? null) as $u) {
                $full = self::link($u['expanded_url'] ?? null);
                $short = self::text($u['url'] ?? null);
                if ($full === null || $short === '') {
                    continue;
                }
                $own = isset($u['media_key']) || preg_match('#^https://(x|twitter)\.com/\w+/status/'.$id.'/(photo|video)/\d+$#i', $full) === 1; // the address of its own picture
                $text = str_replace($short, $own ? '' : $full, $text);
                $shared ??= $own ? null : $full;
            }
            $posts[] = new ArchivedPost(
                basis: 'post'."\0".$id, at: self::date($t['created_at'] ?? null), text: self::text(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                kind: in_array('replied_to', $refs, true) ? 'answer' : 'post',
                media: array_values(array_filter(array_map(fn ($k) => $media[(string) $k] ?? null, self::many($t['attachments']['media_keys'] ?? null)))),
                outsideId: $id, link: 'https://x.com/i/web/status/'.rawurlencode($id), sharedLink: $shared,
            );
        }

        return ['posts' => $posts, 'next' => self::text(data_get($json, 'meta.next_token')) ?: null];
    }

    /** The address of a file: a picture has one, a video has several forms and its best MP4 form is taken. */
    private function address(array $m): ?string
    {
        $best = -1;
        $address = $m['url'] ?? null;
        foreach (self::many($m['variants'] ?? null) as $v) {
            if (($v['content_type'] ?? '') === 'video/mp4' && (int) ($v['bit_rate'] ?? 0) > $best) {
                $best = (int) ($v['bit_rate'] ?? 0);
                $address = $v['url'] ?? null;
            }
        }

        return is_string($address) ? $address : null;
    }
}
