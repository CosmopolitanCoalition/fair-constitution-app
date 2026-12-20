<?php

namespace App\Services\Devices;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-0913: the page of an item a person names in words: "the housing bill", "the Smith
 * case", "the Riverton election", "the Riverside Club organization", "the community of Riverton".
 *
 * The words must hold the kind of item (bill, case, election, organization, community). Words
 * with no kind are not an item: the caller keeps its answer for an unknown page.
 *
 * Only items of the public record are found. A bill, a case of the public docket, an election, an
 * organization and a community are public reads (the routes of their pages ask for no sign-in or
 * for no role). The page of the item makes its own checks when it opens.
 *
 * Each lookup is bounded: one kind, one table, at most LIMIT rows. A community is looked for among
 * the communities with civic institutions only (the indexed mark is_civic_active), by its full name,
 * so the table of every place is never read from end to end.
 */
class NamedItems
{
    /** The most rows one lookup reads. */
    private const LIMIT = 4;

    /** The word of each kind, as a person says it at the start or at the end of the name. */
    private const KIND_WORDS = [
        'bill' => 'bill', 'bills' => 'bill', 'act' => 'bill',
        'case' => 'case', 'lawsuit' => 'case', 'trial' => 'case',
        'election' => 'election', 'elections' => 'election',
        'organization' => 'organization', 'organisation' => 'organization', 'company' => 'organization', 'party' => 'organization', 'club' => 'organization',
        'community' => 'community', 'jurisdiction' => 'community', 'town' => 'community', 'city' => 'community', 'place' => 'community',
    ];

    /** Kind words that are often a part of the name itself ("Park Act", "Green Party"). The lookup tries the name with and without them. */
    private const PART_OF_NAME = ['act', 'party', 'club', 'company', 'town', 'city'];

    /**
     * The kind and the name in the words, or null when the words hold no kind.
     * "the housing bill" gives [bill, housing]. "community of riverton" gives [community, riverton].
     *
     * @return array{kind: string, name: string, full: string}|null
     */
    public static function parse(string $said): ?array
    {
        $words = ScreenPages::normalize($said);
        if ($words === '' || preg_match('#[/\\\\:]#', $said) === 1) {
            return null;
        }
        $parts = explode(' ', $words);
        if (count($parts) < 2) {
            return null;
        }
        $last = $parts[count($parts) - 1];
        $first = $parts[0];
        if (isset(self::KIND_WORDS[$last])) {
            $name = implode(' ', array_slice($parts, 0, -1));
            $kindWord = $last;
        } elseif (isset(self::KIND_WORDS[$first])) {
            $name = (string) preg_replace('/^(?:of|called|named) /', '', implode(' ', array_slice($parts, 1)));
            $kindWord = $first;
        } else {
            return null;
        }
        $name = trim((string) preg_replace('/^(?:the|my|our) /', '', $name));
        if (mb_strlen($name) < 2) {
            return null;
        }

        return ['kind' => self::KIND_WORDS[$kindWord], 'name' => $name, 'full' => in_array($kindWord, self::PART_OF_NAME, true) ? $words : $name];
    }

    /**
     * The item the words name.
     *
     * Null: the words hold no kind of item.
     * ['page' => ...]: one item was found. The page has the shape of ScreenPages::find.
     * ['many' => names]: more than one item fits. The names are given so the person can say one in full.
     * ['none' => kind]: the words name a kind, and no item of that kind fits.
     *
     * @return array{page?: array{id: string, href: string, name: string, private: bool, kit: string, operator: bool}, many?: list<string>, none?: string}|null
     */
    public static function find(string $said): ?array
    {
        $asked = self::parse($said);
        if ($asked === null) {
            return null;
        }
        try {
            $rows = self::rows($asked['kind'], array_values(array_unique([$asked['full'], $asked['name']])));
        } catch (\Throwable) {
            // A box whose tables for this kind are absent knows no item of the kind.
            $rows = [];
        }
        if ($rows === []) {
            return ['none' => $asked['kind']];
        }
        if (count($rows) > 1) {
            return ['many' => array_values(array_unique(array_column($rows, 'name')))];
        }
        $href = $rows[0]['href'];
        if (! ScreenPages::allowsAddress($href)) {
            return ['none' => $asked['kind']];
        }

        return ['page' => ['id' => 'item-'.$asked['kind'], 'href' => $href, 'name' => $rows[0]['name'], 'private' => false, 'kit' => 'community', 'operator' => false]];
    }

    /**
     * The rows that fit one of the names. A row whose name is equal to the words wins over rows that hold them.
     *
     * @param  list<string>  $names  in lower case
     * @return list<array{name: string, href: string}>
     */
    private static function rows(string $kind, array $names): array
    {
        foreach ($names as $name) {
            foreach ([true, false] as $exact) {
                $rows = match ($kind) {
                    'bill' => self::byName('bills', 'title', '/bills/', $name, $exact, 'introduced_at'),
                    'case' => self::byName('cases', 'title', '/cases/', $name, $exact, 'created_at'),
                    'organization' => self::byName('organizations', 'name', '/organizations/', $name, $exact, 'created_at'),
                    'election' => self::elections($name, $exact),
                    default => self::communities($name, $exact),
                };
                if ($rows !== []) {
                    return $rows;
                }
            }
        }

        return [];
    }

    /** @return list<array{name: string, href: string}> */
    private static function byName(string $table, string $column, string $prefix, string $name, bool $exact, string $newest): array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }
        $q = DB::table($table)->whereNull('deleted_at');
        self::whereName($q, $column, $name, $exact);

        return $q->orderByDesc($newest)->limit(self::LIMIT)->get(['id', $column])
            ->map(fn ($r) => ['name' => (string) $r->{$column}, 'href' => $prefix.$r->id])->all();
    }

    /** The communities with civic institutions that carry the name. A community is found by its full name only. */
    private static function communityRows(string $name): \Illuminate\Support\Collection
    {
        if (! Schema::hasTable('jurisdictions')) {
            return collect();
        }
        $q = DB::table('jurisdictions')->whereNull('deleted_at')->where('is_civic_active', true);
        self::whereName($q, 'name', $name, true);

        return $q->limit(self::LIMIT)->get(['id', 'name', 'slug']);
    }

    /** @return list<array{name: string, href: string}> */
    private static function communities(string $name, bool $exact): array
    {
        return $exact ? self::communityRows($name)->map(fn ($r) => ['name' => (string) $r->name, 'href' => '/jurisdictions/'.$r->slug])->all() : [];
    }

    /** The newest election of the community with that name. @return list<array{name: string, href: string}> */
    private static function elections(string $name, bool $exact): array
    {
        if (! $exact || ! Schema::hasTable('elections')) {
            return [];
        }
        $out = [];
        foreach (self::communityRows($name) as $place) {
            $id = DB::table('elections')->where('jurisdiction_id', $place->id)->whereNull('deleted_at')->orderByDesc('created_at')->value('id');
            if ($id !== null) {
                $out[] = ['name' => $place->name.' election', 'href' => '/elections/'.$id];
            }
        }

        return $out;
    }

    private static function whereName(\Illuminate\Database\Query\Builder $q, string $column, string $name, bool $exact): void
    {
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($name));
        $exact
            ? $q->whereRaw('lower('.$column.') = ?', [mb_strtolower($name)])
            : $q->whereRaw('lower('.$column.") like ? escape '\\'", ['%'.$escaped.'%']);
    }
}
