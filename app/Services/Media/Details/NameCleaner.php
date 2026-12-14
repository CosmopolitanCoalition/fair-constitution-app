<?php

namespace App\Services\Media\Details;

/**
 * Lane media-details (W-0727): reads a name and a year from a file or folder name, so a lookup
 * searches for "The Long Road" 1999 and not for "The.Long.Road.1999.1080p.BluRay.x264".
 */
final class NameCleaner
{
    /** Words that start the technical part of a file name. Everything from such a word on is dropped. */
    private const JUNK = ['2160p', '1080p', '1080i', '720p', '576p', '480p', '4k', 'uhd', 'hdr', 'hdr10', 'bluray', 'blu', 'bdrip', 'brrip',
        'webrip', 'web', 'webdl', 'hdtv', 'dvdrip', 'dvd', 'dvdscr', 'remux', 'x264', 'x265', 'h264', 'h265', 'hevc', 'xvid', 'divx', 'aac',
        'ac3', 'dts', 'proper', 'repack', 'extended', 'unrated', 'remastered', 'directors', 'limited', 'internal', 'multi', 'subbed', 'dubbed'];

    /** File names that say nothing about the film. The folder name is used for them. */
    private const GENERIC = ['movie', 'film', 'video', 'main', 'feature', 'title', 'sample', 'trailer'];

    /**
     * The title and the year of one name. The year is the last year-like number that is not the
     * first word, so "1917 (2019)" gives "1917" and 2019.
     *
     * @return array{title: string, year: ?int}
     */
    public static function parse(string $name): array
    {
        $s = (string) preg_replace('/\.(mkv|mp4|m4v|avi|mov|webm|wmv|ts|mpg|mpeg)$/i', '', trim($name));
        // A year in brackets is taken before the brackets are dropped.
        $year = null;
        if (preg_match_all('/[\(\[]((?:19|20)\d{2})[\)\]]/', $s, $m) && $m[1] !== []) {
            $year = (int) end($m[1]);
            $s = (string) preg_replace('/[\(\[](?:19|20)\d{2}[\)\]].*$/', '', $s);
        }
        $s = (string) preg_replace('/[\[\{][^\]\}]*[\]\}]/', ' ', $s);
        $s = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[._]+/', ' ', $s)));
        $words = $s === '' ? [] : explode(' ', $s);
        $kept = [];
        foreach ($words as $i => $word) {
            $plain = strtolower(trim($word, '-()'));
            if ($year === null && $i > 0 && preg_match('/^(19|20)\d{2}$/', $plain)) {
                $year = (int) $plain;
                break;
            }
            if (in_array(str_replace('-', '', $plain), self::JUNK, true)) {
                break;
            }
            $kept[] = $word;
        }
        $title = trim(implode(' ', $kept), " -\t");

        return ['title' => mb_substr($title !== '' ? $title : $s, 0, 200), 'year' => $year !== null && $year >= 1870 && $year <= 2100 ? $year : null];
    }

    /** Does the name of this file mark an episode of a show, for example "S01E02" or "1x02"? */
    public static function isEpisode(string $name): bool
    {
        return (bool) preg_match('/(^|[^a-z0-9])(s\d{1,2}\s?e\d{1,3}|\d{1,2}x\d{2,3})([^a-z0-9]|$)/i', $name);
    }

    /** The show name in front of the episode mark of a file name, for a show whose files sit in the top folder. */
    public static function showName(string $name): string
    {
        $parts = preg_split('/(^|[^a-z0-9])(s\d{1,2}\s?e\d{1,3}|\d{1,2}x\d{2,3})([^a-z0-9]|$)/i', $name, 2);

        return is_array($parts) ? (string) $parts[0] : $name;
    }

    /** Is this a folder of one season, for example "Season 2" or "S02"? */
    public static function isSeasonFolder(string $name): bool
    {
        return (bool) preg_match('/^((season|series|staffel|saison|temporada)\s*\d{1,3}|s\d{1,2}|specials)$/i', trim($name));
    }

    /** Does this file name say nothing about the film, so the folder name is better? */
    public static function isGeneric(string $title): bool
    {
        return mb_strlen($title) < 2 || in_array(mb_strtolower($title), self::GENERIC, true);
    }
}
