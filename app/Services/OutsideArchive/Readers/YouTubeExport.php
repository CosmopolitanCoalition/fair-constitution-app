<?php

namespace App\Services\OutsideArchive\Readers;

use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\ExportSource;

/**
 * W-1114. The export of YouTube from Google Takeout.
 *
 * The videos are described in CSV files of the folder "video metadata" (videos.csv, videos(1).csv),
 * one row for each video. The film itself is in the folder "videos" and is named after the title of
 * the video, so it is found by its title. Google splits a large export into several files: the films
 * of one part come in when that part is read. Posts and own comments are CSV files too.
 *
 * Google writes the names of the folders in the language of the account. The files are therefore
 * known by the names of their columns, which are read in English.
 */
class YouTubeExport extends ExportReader
{
    /** What the names of the columns hold. Google adds a word behind some of them. */
    private const CREATED = 'create timestamp';

    private const PUBLISHED = 'publish timestamp';

    private const TITLE = 'video title';

    private const ABOUT = 'video description';

    private const POST = 'post text';

    private const COMMENT = 'comment text';

    /** @var array<string, list<string>>|null the films, by the letters and digits of their name */
    private ?array $films = null;

    /** @var array<string, true> names that Google numbered because several films have one title */
    private array $shared = [];

    public function platform(): string
    {
        return 'youtube';
    }

    public function parts(ExportSource $source): array
    {
        $out = ['video' => [], 'post' => [], 'comment' => []];
        foreach ($source->matching('#\.csv$#i') as $entry) {
            $role = self::role($source, $entry);
            if ($role !== null) {
                $out[$role][] = self::part($entry, $role, [], null, 'csv');
            }
        }

        return array_merge(...array_values($out));
    }

    /**
     * The film of a title. Google changes some signs of a title and cuts a long one, so the letters
     * and digits are compared. When two films could be meant, none is taken: a wrong film under a
     * post is worse than a missing one.
     */
    public function locate(ExportSource $source, ?string $path, ?string $title): ?string
    {
        if ($title === null) {
            return parent::locate($source, $path, $title);
        }
        if ($this->films === null) {
            $this->films = [];
            foreach ($source->matching('#\.(mp4|mov|m4v|webm|mkv|avi|3gp)$#i') as $name) {
                $stem = pathinfo($name, PATHINFO_FILENAME);
                $this->films[self::letters($stem)][] = $name;
                if (preg_match('/^(.+)\(\d+\)$/', $stem, $m) === 1) {
                    $this->shared[self::letters($m[1])] = true;
                }
            }
        }
        $want = self::letters($title);
        $found = $this->films[$want] ?? [];
        if ($found === []) {
            foreach ($this->films as $letters => $names) {
                if (mb_strlen((string) $letters) >= 20 && str_starts_with($want, (string) $letters)) {
                    $want = isset($this->shared[$letters]) ? (string) $letters : $want;
                    array_push($found, ...$names);
                }
            }
        }

        return count($found) === 1 && ! isset($this->shared[$want]) ? $found[0] : null;
    }

    private static function letters(string $text): string
    {
        return mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $text));
    }

    /** What a CSV file holds, from its first line. */
    private static function role(ExportSource $source, string $entry): ?string
    {
        $stream = $source->stream($entry);
        $head = mb_strtolower(mb_scrub((string) fgets($stream, 8192)));
        fclose($stream);

        return match (true) {
            str_contains($head, 'comment id') && str_contains($head, 'comment text') => 'comment',
            str_contains($head, 'video id') && str_contains($head, 'video title') => 'video',
            str_contains($head, 'post id') && str_contains($head, 'post text') => 'post',
            default => null,
        };
    }

    public function read(array $part, array $item, ?string $key): array
    {
        return match ($part['role']) {
            'comment' => $this->comment($item),
            'post' => $this->post($item),
            default => $this->video($item),
        };
    }

    /** The first column whose name holds every one of the words, in the order the names are tried. */
    private static function column(array $row, string ...$names): string
    {
        foreach ($names as $name) {
            foreach ($row as $column => $value) {
                if (str_contains((string) $column, $name) && ! str_contains((string) $column, 'language') && self::text($value) !== '') {
                    return self::text($value);
                }
            }
        }

        return '';
    }

    private function video(array $row): array
    {
        $id = self::text($row['video id'] ?? null);
        if ($id === '') {
            return [];
        }
        $title = self::column($row, self::TITLE);
        $who = self::column($row, 'privacy');

        return [new ArchivedPost(
            basis: 'video'."\0".$id, at: self::date(self::column($row, self::PUBLISHED, self::CREATED)), text: self::column($row, self::ABOUT),
            kind: 'video', media: $title !== '' ? [['title' => $title]] : [], outsideId: $id, title: $title !== '' ? $title : null,
            link: 'https://www.youtube.com/watch?v='.rawurlencode($id), audience: $who !== '' ? $who : null,
        )];
    }

    private function post(array $row): array
    {
        $id = self::text($row['post id'] ?? null);

        return $id === '' ? [] : [new ArchivedPost(
            basis: 'post'."\0".$id, at: self::date(self::column($row, self::CREATED, self::PUBLISHED)), text: self::words(self::column($row, self::POST)),
            outsideId: $id, link: 'https://www.youtube.com/post/'.rawurlencode($id),
        )];
    }

    private function comment(array $row): array
    {
        $id = self::text($row['comment id'] ?? null);

        return $id === '' ? [] : [new ArchivedPost(
            basis: 'comment'."\0".$id, at: self::date(self::column($row, self::CREATED)), text: self::words(self::column($row, self::COMMENT)), kind: 'answer', outsideId: $id,
        )];
    }

    /** Google writes a text as pieces: {"text":"One "},{"text":"two"}. */
    private static function words(string $text): string
    {
        $pieces = str_starts_with($text, '{') ? json_decode('['.$text.']', true) : null;

        return is_array($pieces) ? self::text(implode('', array_map(fn ($p) => is_array($p) && is_string($p['text'] ?? null) ? $p['text'] : '', $pieces))) : $text;
    }
}
