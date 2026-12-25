<?php

namespace App\Services\OutsideArchive\Readers;

use App\Services\OutsideArchive\ExportSource;

/**
 * W-1114. What the exports of Facebook and Instagram share: the form of the text, the files a post
 * names, and the private messages.
 */
abstract class MetaExport extends ExportReader
{
    /** The name of the owner in the export. Without it no message is known as the owner's own. */
    protected ?string $me = null;

    public function wrongForm(ExportSource $source): bool
    {
        return $source->matching('/\.json$/i') === [] && $source->matching('/\.html$/i') !== [];
    }

    /**
     * The text of an export. Meta writes each byte of a letter as its own character ("Ã©" for "é").
     * A text that is right already is not changed.
     */
    public static function fix(mixed $value): string
    {
        $text = self::text($value);
        if ($text === '' || preg_match('/[\x{0080}-\x{00FF}]/u', $text) !== 1 || preg_match('/[^\x{0000}-\x{00FF}]/u', $text) === 1) {
            return $text;
        }
        $bytes = mb_convert_encoding($text, 'ISO-8859-1', 'UTF-8');

        return is_string($bytes) && mb_check_encoding($bytes, 'UTF-8') ? $bytes : $text;
    }

    /** @return array{path: string, description?: string}|null one file of a post */
    protected static function file(mixed $media): ?array
    {
        $uri = is_array($media) ? self::text($media['uri'] ?? null) : '';
        if ($uri === '') {
            return null;
        }
        if (self::link($uri) !== null) {
            return ['link' => $uri];
        }
        $about = self::fix($media['description'] ?? null);

        return ['path' => $uri] + ($about !== '' ? ['description' => $about] : []);
    }

    /**
     * One private message: {sender_name, timestamp_ms, content, photos, videos, audio_files}.
     *
     * @return list<\App\Services\OutsideArchive\ArchivedPost>
     */
    protected function message(array $part, array $m): array
    {
        $at = self::date($m['timestamp_ms'] ?? null);
        $text = self::fix($m['content'] ?? null);
        $files = [];
        foreach (['photos', 'videos', 'audio_files', 'gifs'] as $kind) {
            foreach (self::many($m[$kind] ?? null) as $f) {
                $files[] = self::file($f);
            }
        }
        $files = array_values(array_filter($files));
        $from = self::fix($m['sender_name'] ?? null);
        $mine = $this->me !== null && $from === $this->me;
        // The folder of a conversation is named after the people in it, with a number behind.
        $thread = mb_scrub(basename(dirname($part['entry'])));

        return [new \App\Services\OutsideArchive\ArchivedPost(
            basis: self::basis('message:'.$thread, $at, $from."\0".$text."\0".($m['timestamp_ms'] ?? ''), $files[0]['path'] ?? null),
            at: $at, text: $text, kind: 'message', media: $files, sharedLink: self::link($m['share']['link'] ?? null),
            place: mb_substr((string) preg_replace('/_\d+$/', '', $thread), 0, 200), byOther: ! $mine, author: $mine ? null : $from,
        )];
    }

    /** @return list<array<string, mixed>> the parts that hold private messages */
    protected function messageParts(ExportSource $source): array
    {
        return array_map(fn ($e) => self::part($e, 'message', ['messages'], 'messages'), $source->matching('#(^|/)messages/[^/]+/[^/]+/message_\d+\.json$#i'));
    }
}
