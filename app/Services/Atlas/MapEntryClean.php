<?php

namespace App\Services\Atlas;

use App\Services\Node\ReachDocument;
use Illuminate\Support\Str;

/**
 * W-1116: a map entry that another box sent, read as data. Only the fields this box knows stay, each
 * in its own form. An entry holds an area by name or a square of the grid, so a position that is
 * finer than the smallest square has no way in, whatever the other box says. A link stays only when
 * it goes to the box that sent it.
 */
final class MapEntryClean
{
    private const KINDS = '/^[a-z_]{1,40}$/';

    /**
     * @param  list<string>  $hosts  the hosts of the box that sent it
     * @return array<string, mixed>|null null when it is no entry
     */
    public static function entry(mixed $in, array $hosts): ?array
    {
        if (! is_array($in) || ! is_string($in['id'] ?? null) || ! Str::isUuid($in['id'])
            || ! in_array($in['type'] ?? null, MapChoices::TYPES, true) || ! in_array($in['level'] ?? null, ['area', 'square'], true)) {
            return null;
        }
        $type = (string) $in['type'];
        $out = ['id' => strtolower($in['id']), 'type' => $type, 'level' => (string) $in['level']];
        if ($out['level'] === 'area') {
            $id = $in['place']['id'] ?? null;
            $name = self::text($in['place']['name'] ?? null, 160);
            if (! is_string($id) || ! Str::isUuid($id) || $name === null) {
                return null;
            }
            $out['place'] = ['id' => strtolower($id), 'name' => $name];
        } else {
            $s = is_array($in['square'] ?? null) ? $in['square'] : [];
            // The edges are worked out here again. The ones that came with it are not read.
            $square = MapSquare::of($s['km'] ?? null, $s['row'] ?? null, $s['col'] ?? null);
            if ($square === null) {
                return null;
            }
            $out['square'] = $square->shape();
        }
        foreach (MapChoices::FIELDS[$type] as $field) {
            $v = $in[$field] ?? null;
            $clean = match ($field) {
                'name' => self::text($v, 160),
                'note' => self::text($v, MapChoices::NOTE_LENGTH),
                'community' => ReachDocument::normalizeName(is_string($v) ? $v : null),
                'card', 'address' => self::link($v, $hosts),
                'languages' => self::words($v, '/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', 20),
                'services' => self::names($v),
                'kind' => is_string($v) ? (preg_match(self::KINDS, $v) === 1 ? $v : null) : self::words($v, self::KINDS, 5),
                default => null, // a picture stays on its own box
            };
            if ($clean !== null && $clean !== []) {
                $out[$field] = $clean;
            }
        }

        return $out;
    }

    /**
     * The hosts of a list of addresses.
     *
     * @param  list<array{url: string}|string>  $addresses
     * @return list<string>
     */
    public static function hosts(array $addresses): array
    {
        $out = [];
        foreach ($addresses as $a) {
            $host = parse_url((string) (is_array($a) ? ($a['url'] ?? '') : $a), PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $out[] = strtolower($host);
            }
        }

        return array_values(array_unique($out));
    }

    private static function text(mixed $v, int $max): ?string
    {
        if (! is_string($v) || ! mb_check_encoding($v, 'UTF-8')) {
            return null;
        }
        // Control and direction marks go: they can make a name read as something else.
        $v = trim((string) preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', $v));

        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    /** @param list<string> $hosts */
    private static function link(mixed $v, array $hosts): ?string
    {
        if (! is_string($v) || strlen($v) > 500 || preg_match('#^https?://[^\s"\'<>\\\\@]+$#i', $v) !== 1) {
            return null;
        }

        return in_array(strtolower((string) parse_url($v, PHP_URL_HOST)), $hosts, true) ? $v : null;
    }

    /** @return list<string> */
    private static function words(mixed $v, string $form, int $most): array
    {
        return array_slice(array_values(array_unique(array_filter(is_array($v) ? $v : [], fn ($w) => is_string($w) && preg_match($form, $w) === 1))), 0, $most);
    }

    /** @return list<string> */
    private static function names(mixed $v): array
    {
        return array_slice(array_values(array_filter(array_map(fn ($w) => self::text($w, 80), is_array($v) ? array_values($v) : []))), 0, 30);
    }
}
