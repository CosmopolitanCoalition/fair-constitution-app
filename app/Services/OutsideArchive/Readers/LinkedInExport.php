<?php

namespace App\Services\OutsideArchive\Readers;

use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\ExportSource;

/**
 * W-1114. The export "Get a copy of your data" of LinkedIn: a zip of CSV files.
 *
 * Shares.csv holds the posts (Date, ShareLink, ShareCommentary, SharedUrl, MediaUrl, Visibility),
 * Comments.csv the own comments, messages.csv the private messages. Pictures are named by their
 * address only, so the address is kept as a link and no file is fetched. Dates are UTC.
 */
class LinkedInExport extends ExportReader
{
    private string $me = '';

    public function platform(): string
    {
        return 'linkedin';
    }

    public function prepare(ExportSource $source): void
    {
        foreach ($source->matching('#(^|/)Profile\.csv$#i') as $entry) {
            foreach (\App\Services\OutsideArchive\CsvItems::read($source->stream($entry), 0, 1048576) as $row) {
                $this->me = trim(self::text($row['first name'] ?? null).' '.self::text($row['last name'] ?? null));
                break;
            }
        }
    }

    public function parts(ExportSource $source): array
    {
        $in = fn (string $file, string $role, ?string $needs = null) => array_map(fn ($e) => self::part($e, $role, [], $needs, 'csv'), $source->matching('#(^|/)'.$file.'\.csv$#i'));

        return [...$in('Shares(_\d+)?', 'post'), ...$in('Comments(_\d+)?', 'comment'), ...$in('messages', 'message', 'messages')];
    }

    /** LinkedIn puts a quotation mark at the end and the start of each line of a text. */
    private static function lines(mixed $value): string
    {
        return self::text(str_replace("\"\n\"", "\n", self::text($value)));
    }

    public function read(array $part, array $item, ?string $key): array
    {
        $at = self::date(preg_replace('/ UTC$/', '', self::text($item['date'] ?? null)));
        if ($part['role'] === 'message') {
            $from = self::text($item['from'] ?? null);
            $text = self::text($item['content'] ?? null);
            $mine = $this->me !== '' && $from === $this->me;
            $with = self::text($item['conversation title'] ?? null) ?: self::text($item['to'] ?? null);

            return [new ArchivedPost(basis: self::basis('message:'.self::text($item['conversation id'] ?? null), $at, $from."\0".$text), at: $at, text: $text, kind: 'message',
                title: self::text($item['subject'] ?? null) ?: null, place: $with, byOther: ! $mine, author: $mine ? null : $from)];
        }
        if ($part['role'] === 'comment') {
            $text = self::lines($item['message'] ?? null);

            return [new ArchivedPost(basis: self::basis('comment', $at, $text), at: $at, text: $text, kind: 'answer', link: self::link($item['link'] ?? null))];
        }
        $text = self::lines($item['sharecommentary'] ?? null);
        $link = self::link($item['sharelink'] ?? null);
        $picture = self::link($item['mediaurl'] ?? null);
        $id = $link !== null && preg_match('/(?:share|ugcPost|activity)[:%A-Fa-f0-9-]*?(\d{12,})/', $link, $m) === 1 ? $m[1] : null;
        $who = self::text($item['visibility'] ?? null);

        return [new ArchivedPost(
            basis: $id !== null ? 'post'."\0".$id : self::basis('post', $at, $text), at: $at, text: $text, media: $picture !== null ? [['link' => $picture]] : [],
            outsideId: $id, link: $link, sharedLink: self::link($item['sharedurl'] ?? null), audience: $who !== '' ? $who : null,
        )];
    }
}
