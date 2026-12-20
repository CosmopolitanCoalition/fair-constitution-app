<?php

namespace App\Support;

use Closure;

/**
 * The one server sort of a table that the server pages (work row W-1018, ruling
 * petition-signer-order: "tables sort by any column, here and everywhere").
 *
 * A table that holds all its rows on the page sorts in the browser (resources/js/lib/tableSort.js).
 * A table that the server pages cannot: the browser holds one page. Its sort is done here.
 *
 * The request gives the sort in the text form of lib/tableSort.js: "name,-signed_on". A minus sign
 * is descending. THE REQUEST NEVER NAMES A DATABASE COLUMN. Each table gives its allow-list:
 *
 *     ['signed_on' => 'petition_signatures.signed_at', 'name' => fn ($query, string $dir) => ...]
 *
 * A key of the request that is not in the list is left out. The value of a key is a column name
 * written in the code, or a function that adds the order to the query. At most MAX_COLUMNS keys sort.
 *
 * Every sorted query ends with the tie column of the table (a unique column), so two pages never
 * show the same row and never skip one.
 */
final class TableSort
{
    /** The same limit as MAX_COLUMNS of lib/tableSort.js. */
    public const MAX_COLUMNS = 3;

    /**
     * The sort of a request, held to the allow-list.
     *
     * @param  array<string, string|Closure>  $allowed  key of the table => column or function
     * @return list<array{key: string, dir: 'asc'|'desc'}>
     */
    public static function read(mixed $text, array $allowed): array
    {
        if (! is_string($text) || $text === '' || strlen($text) > 256) {
            return [];
        }
        $out = [];
        foreach (explode(',', $text) as $part) {
            $desc = str_starts_with($part, '-');
            $key = $desc ? substr($part, 1) : $part;
            if (! array_key_exists($key, $allowed) || isset($out[$key])) {
                continue;
            }
            $out[$key] = ['key' => (string) $key, 'dir' => $desc ? 'desc' : 'asc'];
            if (count($out) >= self::MAX_COLUMNS) {
                break;
            }
        }

        return array_values($out);
    }

    /** The text form of a sort, for the answer to the page. */
    public static function text(array $sort): string
    {
        return implode(',', array_map(fn (array $s) => ($s['dir'] === 'desc' ? '-' : '').$s['key'], $sort));
    }

    /**
     * Adds the order of the request to the query and returns the sort that was applied.
     *
     * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder  $query
     * @param  array<string, string|Closure>  $allowed
     * @param  string  $tie  a unique column of the table, written in the code
     * @return list<array{key: string, dir: 'asc'|'desc'}>
     */
    public static function apply($query, mixed $text, array $allowed, string $tie): array
    {
        $sort = self::read($text, $allowed);
        foreach ($sort as $s) {
            $how = $allowed[$s['key']];
            if ($how instanceof Closure) {
                $how($query, $s['dir']);
            } else {
                $query->orderBy($how, $s['dir']);
            }
        }
        $query->orderBy($tie);

        return $sort;
    }
}
