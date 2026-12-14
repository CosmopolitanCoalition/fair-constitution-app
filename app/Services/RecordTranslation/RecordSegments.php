<?php

namespace App\Services\RecordTranslation;

/**
 * Lane record-translation (W-0705). Splits a public record into segments: the title, then each
 * paragraph of the body. A paragraph ends at an empty line.
 *
 * Each segment carries the sha256 of its text. The translation memory is keyed by that hash, so
 * the same paragraph in a corrected record or a new version of a law finds its translation again.
 */
final class RecordSegments
{
    /**
     * @return list<array{part: string, text: string, hash: string}>
     */
    public static function split(?string $title, ?string $body): array
    {
        $out = [];
        $title = self::clean((string) $title);
        if ($title !== '') {
            $out[] = ['part' => 'title', 'text' => $title, 'hash' => self::hash($title)];
        }
        $body = str_replace(["\r\n", "\r"], "\n", (string) $body);
        foreach (preg_split('/\n[ \t]*\n/', $body) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph !== '') {
                $out[] = ['part' => 'body', 'text' => $paragraph, 'hash' => self::hash($paragraph)];
            }
        }

        return $out;
    }

    public static function hash(string $text): string
    {
        return hash('sha256', $text);
    }

    private static function clean(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }
}
