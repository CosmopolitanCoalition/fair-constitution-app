<?php

namespace App\Services\OutsideArchive\Connected\Readers;

use App\Services\Import\Kinds\PostsImporter;
use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\Connected\AccountPosts;
use App\Services\OutsideArchive\Connected\ReadRefused;
use App\Services\ProfileCard\ProofFetcher;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;

/**
 * W-1114. Own posts of a Mastodon account. A sign-in without the permission read:statuses still
 * gives the posts that everyone can read, from the public address of the server.
 */
class MastodonPosts extends AccountPosts
{
    private bool $public = false;

    public function platform(): string
    {
        return 'mastodon';
    }

    public function start(PendingRequest $client, array $config): array
    {
        $this->public = false;
        $id = self::text($config['_account_id'] ?? null);

        return ['id' => $id !== '' ? $id : self::need($this->ask($client, '/accounts/verify_credentials'), 'id'), 'server' => rtrim(self::text($config['base_url'] ?? null), '/')];
    }

    public function page(PendingRequest $client, array $about, ?string $at, Carbon $since): array
    {
        $path = '/accounts/'.rawurlencode($about['id']).'/statuses';
        $query = ['limit' => 20, 'exclude_reblogs' => 'true'] + ($at !== null ? ['max_id' => $at] : []);
        $list = null;
        if (! $this->public) {
            try {
                $list = $this->ask($client, $path, $query);
            } catch (ReadRefused $e) {
                if ($e->status !== 'permission') {
                    throw $e;
                }
                $this->public = true;
            }
        }
        if ($list === null) {
            $address = $about['server'].'/api/v1'.$path;
            foreach ([20, 5, 1] as $limit) { // long posts can make one page larger than a public read takes
                $got = app(ProofFetcher::class)->fetch(implode('?', [$address, http_build_query(['limit' => $limit] + $query)]));
                if ($got['ok'] || ($got['reason'] ?? '') !== 'too_large') {
                    break;
                }
            }
            if (! $got['ok']) {
                throw match (true) {
                    ($got['status'] ?? 0) === 429 => new ReadRefused('limit', 'limit'),
                    ($got['reason'] ?? '') === 'unreachable' || ($got['status'] ?? 0) >= 500 => new ReadRefused('refused', 'no_answer'),
                    default => new ReadRefused('permission', 'permission'),
                };
            }
            $list = self::many(json_decode((string) $got['body'], true));
        }
        $posts = [];
        $last = null;
        foreach ($list as $s) {
            $id = self::text($s['id'] ?? null);
            if ($id === '') {
                continue;
            }
            $last = $id;
            $who = self::text($s['visibility'] ?? null);
            if ($who === 'direct' || ($s['reblog'] ?? null) !== null) {
                continue;
            }
            $text = PostsImporter::plain((string) ($s['content'] ?? ''));
            $warning = self::text($s['spoiler_text'] ?? null);
            $link = self::link($s['url'] ?? null);
            $posts[] = new ArchivedPost(
                basis: 'post'."\0".(self::text($s['uri'] ?? null) ?: $about['server'].' '.$id), at: self::date($s['created_at'] ?? null),
                text: $warning !== '' ? trim($warning."\n\n".$text) : $text, kind: ($s['in_reply_to_id'] ?? null) !== null ? 'answer' : 'post',
                media: array_values(array_filter(array_map(fn ($m) => self::file($m['url'] ?? null, $m['description'] ?? null), self::many($s['media_attachments'] ?? null)))),
                outsideId: $id, link: $link, sharedLink: self::link($s['card']['url'] ?? null), audience: $who !== '' ? $who : null,
            );
        }

        return ['posts' => $posts, 'next' => $last];
    }
}
