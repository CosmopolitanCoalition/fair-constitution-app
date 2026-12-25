<?php

namespace App\Services\OutsideArchive\Connected\Readers;

use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\Connected\AccountPosts;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;

/**
 * W-1114. The videos of a YouTube channel, with their titles and descriptions. YouTube gives no video
 * file this way: the file waits under its title, and an export from Google Takeout brings it.
 */
class YouTubePosts extends AccountPosts
{
    public function platform(): string
    {
        return 'youtube';
    }

    public function start(PendingRequest $client, array $config): array
    {
        return ['list' => self::need($this->ask($client, '/channels', ['part' => 'contentDetails', 'mine' => 'true']), 'items.0.contentDetails.relatedPlaylists.uploads')];
    }

    public function page(PendingRequest $client, array $about, ?string $at, Carbon $since): array
    {
        $json = $this->ask($client, '/playlistItems', ['part' => 'snippet,contentDetails,status', 'playlistId' => $about['list'], 'maxResults' => 50] + ($at !== null ? ['pageToken' => $at] : []));
        $posts = [];
        foreach (self::many($json['items'] ?? null) as $v) {
            $id = self::text(data_get($v, 'contentDetails.videoId') ?? data_get($v, 'snippet.resourceId.videoId'));
            if ($id === '') {
                continue;
            }
            $title = self::text(data_get($v, 'snippet.title'));
            $posts[] = new ArchivedPost(
                basis: 'video'."\0".$id, at: self::date(data_get($v, 'contentDetails.videoPublishedAt') ?? data_get($v, 'snippet.publishedAt')), text: self::text(data_get($v, 'snippet.description')),
                kind: 'video', media: $title !== '' ? [['title' => $title]] : [], outsideId: $id, title: $title !== '' ? $title : null,
                link: 'https://www.youtube.com/watch?v='.rawurlencode($id), audience: self::text(data_get($v, 'status.privacyStatus')) ?: null,
            );
        }

        return ['posts' => $posts, 'next' => self::text($json['nextPageToken'] ?? null) ?: null];
    }
}
