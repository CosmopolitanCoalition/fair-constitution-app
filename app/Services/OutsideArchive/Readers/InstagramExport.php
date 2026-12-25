<?php

namespace App\Services\OutsideArchive\Readers;

use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\ExportSource;

/**
 * W-1114. The export "Download your information" of Instagram, in the form JSON.
 *
 * posts_1.json is a list of {media: [{uri, creation_timestamp, title}], title, creation_timestamp}.
 * Reels, long videos and archived posts have the same form under a name of their own. A story is one
 * file with its own date. Own comments come in as answers.
 */
class InstagramExport extends MetaExport
{
    public function platform(): string
    {
        return 'instagram';
    }

    public function prepare(ExportSource $source): void
    {
        foreach ($source->matching('#(^|/)personal_information\.json$#i') as $entry) {
            $j = json_decode((string) $source->text($entry), true);
            $this->me = self::fix($j['profile_user'][0]['string_map_data']['Name']['value'] ?? null) ?: $this->me;
        }
    }

    public function parts(ExportSource $source): array
    {
        $in = fn (string $file) => $source->matching('#(^|/)'.$file.'$#i');

        return [
            ...array_map(fn ($e) => self::part($e, 'post'), $in('(media|content)/posts_\d+\.json')),
            ...array_map(fn ($e) => self::part($e, 'video', ['ig_reels_media']), $in('(media|content)/reels(_\d+)?\.json')),
            ...array_map(fn ($e) => self::part($e, 'video', ['ig_igtv_media']), $in('(media|content)/igtv_videos\.json')),
            ...array_map(fn ($e) => self::part($e, 'post', ['ig_archived_post_media']), $in('(media|content)/archived_posts\.json')),
            ...array_map(fn ($e) => self::part($e, 'story', ['ig_stories']), $in('(media|content)/stories(_\d+)?\.json')),
            ...array_map(fn ($e) => self::part($e, 'comment', ['', 'comments_media_comments', 'comments_reels_comments']), $in('comments/post_comments(_\d+)?\.json')),
            ...array_map(fn ($e) => self::part($e, 'comment', ['comments_reels_comments']), $in('comments/reels_comments\.json')),
            ...$this->messageParts($source),
        ];
    }

    public function read(array $part, array $item, ?string $key): array
    {
        if ($part['role'] === 'message') {
            return $this->message($part, $item);
        }
        if ($part['role'] === 'comment') {
            $values = self::many($item['string_map_data'] ?? null);
            $at = self::date($values['Time']['timestamp'] ?? null);
            $text = self::fix($values['Comment']['value'] ?? null);

            return [new ArchivedPost(basis: self::basis('comment', $at, $text), at: $at, text: $text, kind: 'answer')];
        }
        $media = isset($item['media']) ? self::many($item['media']) : [$item];
        $files = array_values(array_filter(array_map(fn ($m) => self::file($m), $media)));
        // A post of one file has its text and its date on the file.
        $first = self::many($media[0] ?? null);
        $text = self::fix($item['title'] ?? null) ?: self::fix($first['title'] ?? null);
        $at = self::date($item['creation_timestamp'] ?? null) ?? self::date($first['creation_timestamp'] ?? null);

        return [new ArchivedPost(basis: self::basis('post', $at, $text, $files[0]['path'] ?? null), at: $at, text: $text, kind: $part['role'], media: $files)];
    }
}
