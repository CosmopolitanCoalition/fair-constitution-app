<?php

namespace App\Services\OutsideArchive\Readers;

use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\ExportSource;

/**
 * W-1114. The export "Download your data" of TikTok, in the form JSON: one file user_data.json (or
 * user_data_tiktok.json).
 *
 * The file lists each video with its date, its title and an address. It does not hold the video
 * itself, so the address is kept as a link and no file is fetched. Dates are UTC.
 */
class TikTokExport extends ExportReader
{
    public function platform(): string
    {
        return 'tiktok';
    }

    public function wrongForm(ExportSource $source): bool
    {
        return $this->files($source) === [] && $source->matching('#(^|/)(Posts?|Video|Activity|user_data[^/]*)\.txt$#i') !== [];
    }

    /** @return list<string> */
    private function files(ExportSource $source): array
    {
        return $source->matching('#(^|/)user_data[^/]*\.json$#i');
    }

    public function parts(ExportSource $source): array
    {
        $out = [];
        foreach ($this->files($source) as $e) {
            $out[] = self::part($e, 'video', ['Video.Videos.VideoList', 'Post.Posts.VideoList']);
            $out[] = self::part($e, 'comment', ['Comment.Comments.CommentsList']);
            $out[] = self::part($e, 'message', ['Direct Messages.Chat History.ChatHistory.{}', 'Direct Message.Direct Messages.ChatHistory.{}'], 'messages');
        }

        return $out;
    }

    public function read(array $part, array $item, ?string $key): array
    {
        if ($part['role'] === 'message') {
            return $this->messages($item, (string) $key);
        }
        $at = self::date($item['Date'] ?? $item['date'] ?? null);
        if ($part['role'] === 'comment') {
            $text = self::text($item['Comment'] ?? $item['comment'] ?? null);

            return [new ArchivedPost(basis: self::basis('comment', $at, $text), at: $at, text: $text, kind: 'answer')];
        }
        $link = self::link($item['Link'] ?? $item['link'] ?? null);
        $page = $link !== null && preg_match('#^https://(www\.)?tiktok\.com/.*?/(?:video|photo)/(\d+)#i', $link, $m) === 1 ? $m[2] : null;
        $title = self::text($item['Title'] ?? $item['title'] ?? null);
        $who = self::text($item['WhoCanView'] ?? $item['whoCanView'] ?? null);

        // A download address changes in each export, so the date is what stays the same.
        return [new ArchivedPost(
            basis: $page !== null ? 'video'."\0".$page : self::basis('video', $at, ''), at: $at, text: $title, kind: 'video',
            media: $link !== null && $page === null ? [['link' => $link]] : [], outsideId: $page, link: $page !== null ? $link : null,
            sharedLink: null, audience: $who !== '' ? $who : null,
        )];
    }

    /** One conversation: its name is "Chat History with <person>:". A message of that person is written by another person. */
    private function messages(array $item, string $key): array
    {
        $with = trim((string) preg_replace('/^Chat History with\s+|:$/i', '', trim($key)));
        $out = [];
        foreach ($item as $m) {
            if (! is_array($m)) {
                continue;
            }
            $at = self::date($m['Date'] ?? null);
            $text = self::text($m['Content'] ?? null);
            $from = self::text($m['From'] ?? null);
            $other = $from === '' || $from === $with;
            $out[] = new ArchivedPost(basis: self::basis('message:'.$with, $at, $from."\0".$text), at: $at, text: $text, kind: 'message', place: $with,
                byOther: $other, author: $other ? $from : null);
        }

        return $out;
    }
}
