<?php

namespace App\Services\OutsideArchive\Readers;

use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\ExportSource;

/**
 * W-1114. The export "Download your information" of Facebook, in the form JSON.
 *
 * Posts: your_posts_1.json (also "your_posts__check_ins__photos_and_videos_1.json"), a list of
 * {timestamp, data: [{post}], attachments: [{data: [{media: {uri}}, {external_context: {url}}]}]}.
 * Beside them: videos, photos with no album, albums, posts in groups, own comments. Posts of other
 * people on the owner's page and private messages come in only when the owner asked for them.
 */
class FacebookExport extends MetaExport
{
    public function platform(): string
    {
        return 'facebook';
    }

    public function prepare(ExportSource $source): void
    {
        foreach ($source->matching('#(^|/)profile_information\.json$#i') as $entry) {
            $j = json_decode((string) $source->text($entry), true);
            $name = $j['profile_v2']['name']['full_name'] ?? $j['profile']['name']['full_name'] ?? null;
            $this->me = self::fix($name) ?: $this->me;
        }
    }

    public function parts(ExportSource $source): array
    {
        $in = fn (string $file) => $source->matching('#(^|/)'.$file.'$#i');

        return [
            ...array_map(fn ($e) => self::part($e, 'post'), $in('posts/your_posts[^/]*\.json')),
            ...array_map(fn ($e) => self::part($e, 'post', ['group_posts_v2', 'group_posts.activity_log_data', '']), $in('groups/your_posts_in_groups[^/]*\.json')),
            ...array_map(fn ($e) => self::part($e, 'video', ['videos_v2', 'videos']), $in('posts/your_videos\.json')),
            ...array_map(fn ($e) => self::part($e, 'photo', ['other_photos_v2', 'other_photos']), $in('posts/your_uncategorized_photos\.json')),
            ...array_map(fn ($e) => self::part($e, 'photo', ['photos']), $in('posts/album/\d+\.json')),
            ...array_map(fn ($e) => self::part($e, 'comment', ['comments_v2', 'comments']), $in('comments(_and_reactions)?/comments\.json')),
            ...array_map(fn ($e) => self::part($e, 'guest', ['wall_posts_sent_to_you.activity_log_data', 'wall_posts_sent_to_you'], 'others'), $in('posts/other_people[^/]*timeline\.json')),
            ...$this->messageParts($source),
        ];
    }

    public function read(array $part, array $item, ?string $key): array
    {
        return match ($part['role']) {
            'message' => $this->message($part, $item),
            'video', 'photo' => $this->single($part['role'], $item),
            'comment' => $this->comment($item),
            default => $this->post($part['role'], $item),
        };
    }

    /** @return list<ArchivedPost> */
    private function post(string $role, array $item): array
    {
        $at = self::date($item['timestamp'] ?? null);
        $texts = [];
        $shared = null;
        foreach (self::many($item['data'] ?? null) as $d) {
            $t = is_array($d) ? self::fix($d['post'] ?? null) : '';
            if ($t !== '') {
                $texts[] = $t;
            }
        }
        $files = [];
        foreach (self::many($item['attachments'] ?? null) as $a) {
            foreach (self::many($a['data'] ?? null) as $d) {
                $file = self::file($d['media'] ?? null);
                if ($file !== null) {
                    $files[] = $file;
                }
                $shared ??= self::link($d['external_context']['url'] ?? null);
            }
        }
        $text = implode("\n\n", $texts);

        return [new ArchivedPost(
            basis: self::basis('post', $at, $text, $files[0]['path'] ?? null), at: $at, text: $text,
            media: $files, sharedLink: $shared, byOther: $role === 'guest',
            covers: array_map(fn ($f) => self::fileBasis($f), $files),
        )];
    }

    /** A photo or a video that stands alone. The same file in a post is that post, so it is not kept twice. */
    private function single(string $role, array $item): array
    {
        $file = self::file($item);
        $at = self::date($item['creation_timestamp'] ?? null);
        $text = self::fix($item['description'] ?? null);
        $title = self::fix($item['title'] ?? null);

        return $file === null ? [] : [new ArchivedPost(
            basis: self::fileBasis($file), at: $at, text: $text,
            kind: $role === 'video' ? 'video' : 'post', media: [$file], title: $title !== '' ? $title : null,
        )];
    }

    private static function fileBasis(array $file): string
    {
        return 'file'."\0".strtolower(pathinfo((string) ($file['path'] ?? $file['link'] ?? ''), PATHINFO_FILENAME));
    }

    /** An own comment. The name of the person it answers is not kept. */
    private function comment(array $item): array
    {
        $c = $item['data'][0]['comment'] ?? null;
        if (! is_array($c)) {
            return [];
        }
        $at = self::date($c['timestamp'] ?? ($item['timestamp'] ?? null));
        $text = self::fix($c['comment'] ?? null);
        $group = self::fix($c['group'] ?? null);

        return [new ArchivedPost(basis: self::basis('comment', $at, $text), at: $at, text: $text, kind: 'answer', place: $group !== '' ? $group : null)];
    }
}
