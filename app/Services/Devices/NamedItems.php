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
 * Only items of the public record are found: a bill, a case of the public docket, an election, an
 * organization and a community. The page of the item makes its own checks when it opens.
 *
 * EVERY LOOKUP IS BOUNDED BY THE PLACES OF THE PERSON (places()): the places the person is an
 * active resident of, and their ancestors. These are read by indexed keys (residency_confirmations
 * by user_id, jurisdictions by id), a fixed number of rows. Then:
 *   - a community is one of those places or a direct child of one (jurisdictions by id or by the
 *     indexed parent_id), by its full name;
 *   - a bill is of a legislature of those places (legislatures by jurisdiction_id, bills by
 *     legislature_id); a case, an election and an organization are of those places (each by its
 *     indexed jurisdiction_id).
 * The name test runs only on the rows those keys give. No table is read from end to end. A person
 * with no place finds no item. One kind, one table, at most LIMIT rows a lookup.
 */
class NamedItems
{
    /** The most rows one lookup reads. */
    private const LIMIT = 4;

    /** The most places of residence read, and the most steps up the tree from each. */
    private const PLACE_CAP = 50;

    private const DEPTH = 16;

    /** The table of the words of each kind, as a person says them at the start or at the end of the name. */
    private const KIND_WORDS = 'item_kinds';

    /** Kind words that are often a part of the name itself ("Park Act", "Green Party"). The lookup tries the name with and without them. */
    private const PART_OF_NAME = 'item_kinds_in_name';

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
        $cuts = array_slice(\App\Services\Flows\Spoken\SpokenScript::cuts($words), 1);
        if ($cuts === []) {
            return null;
        }
        $lex = \App\Services\Assistant\Voice\CommandWords::current();
        // The word of a kind is one word in English. Another language can use up to four ("proyecto de ley").
        $name = $kindWord = $kind = null;
        foreach ([true, false] as $atEnd) {
            for ($n = min(4, count($parts) - 1); $n > 0 && $kind === null; $n--) {
                $kindWord = implode(' ', $atEnd ? array_slice($parts, -$n) : array_slice($parts, 0, $n));
                $kind = $lex->value(self::KIND_WORDS, $kindWord);
                $name = implode(' ', $atEnd ? array_slice($parts, 0, -$n) : array_slice($parts, $n));
                $name = $atEnd ? $name : $lex->withoutLead('item_of', $name);
            }
        }
        // With no spaces the kind touches the name: "住房法案" is the bill 住房. The longest word of a kind is taken.
        if ($kind === null && \App\Services\Flows\Spoken\SpokenScript::unspaced($words)) {
            $size = 0;
            foreach ($cuts as [$first, $last]) {
                foreach ([[$last, $first], [$first, $lex->withoutLead('item_of', $last)]] as [$word, $of]) {
                    if (mb_strlen($word) > $size && ($k = $lex->value(self::KIND_WORDS, $word)) !== null) {
                        [$kind, $kindWord, $name, $size] = [$k, $word, $of, mb_strlen($word)];
                    }
                }
            }
        }
        if ($kind === null) {
            return null;
        }
        $name = $lex->withoutLead('the_my_our', $name);
        if (mb_strlen($name) < 2) {
            return null;
        }

        return ['kind' => $kind, 'name' => $name, 'full' => $lex->is(self::PART_OF_NAME, $kindWord) ? $words : $name];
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
    public static function find(string $said, ?string $userId): ?array
    {
        $asked = self::parse($said);
        if ($asked === null) {
            return null;
        }
        try {
            $places = $userId === null ? [] : self::places($userId);
            $rows = $places === [] ? [] : self::rows($asked['kind'], array_values(array_unique([$asked['full'], $asked['name']])), $places);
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
    private static function rows(string $kind, array $names, array $places): array
    {
        foreach ($names as $name) {
            foreach ([true, false] as $exact) {
                $rows = match ($kind) {
                    'bill' => self::bills($name, $exact, $places),
                    'case' => self::byName('cases', 'title', '/cases/', $name, $exact, 'created_at', 'jurisdiction_id', $places),
                    'organization' => self::byName('organizations', 'name', '/organizations/', $name, $exact, 'created_at', 'jurisdiction_id', $places),
                    'election' => self::elections($name, $exact, $places),
                    default => self::communities($name, $exact, $places),
                };
                if ($rows !== []) {
                    return $rows;
                }
            }
        }

        return [];
    }

    /**
     * Work row W-0930: the items of the public record whose name holds the words, for the search
     * of the frame: bills, cases, organizations and places. The words need no kind word.
     * The same bounds hold as for find(): only the places of the person are read, by indexed keys,
     * and each kind gives at most $each rows. A person with no place finds no item.
     *
     * @return list<array{kind: string, name: string, href: string}>
     */
    public static function search(string $said, ?string $userId, int $each = 4): array
    {
        $name = ScreenPages::normalize($said);
        if ($userId === null || mb_strlen($name) < 2 || preg_match('#[/\\\\:]#', $said) === 1) {
            return [];
        }
        $each = max(1, min(self::LIMIT, $each));
        $out = [];
        try {
            $places = self::places($userId);
        } catch (\Throwable) {
            $places = [];
        }
        if ($places === []) {
            return [];
        }
        $kinds = [
            'bill' => fn () => self::bills($name, false, $places),
            'case' => fn () => self::byName('cases', 'title', '/cases/', $name, false, 'created_at', 'jurisdiction_id', $places),
            'organization' => fn () => self::byName('organizations', 'name', '/organizations/', $name, false, 'created_at', 'jurisdiction_id', $places),
            'place' => fn () => self::communityRows($name, $places, false)->map(fn ($r) => ['name' => (string) $r->name, 'href' => '/jurisdictions/'.$r->slug])->all(),
        ];
        foreach ($kinds as $kind => $read) {
            try {
                $rows = $read();
            } catch (\Throwable) {
                // A box whose tables for this kind are absent knows no item of the kind.
                $rows = [];
            }
            foreach (array_slice($rows, 0, $each) as $row) {
                if (ScreenPages::allowsAddress($row['href'])) {
                    $out[] = ['kind' => $kind, 'name' => $row['name'], 'href' => $row['href']];
                }
            }
        }

        return $out;
    }

    /** @return list<array{name: string, href: string}> */
    private static function byName(string $table, string $column, string $prefix, string $name, bool $exact, string $newest, string $key, array $ids): array
    {
        if (! Schema::hasTable($table) || $ids === []) {
            return [];
        }
        $q = DB::table($table)->whereIn($key, $ids)->whereNull('deleted_at');
        self::whereName($q, $column, $name, $exact);

        return $q->orderByDesc($newest)->limit(self::LIMIT)->get(['id', $column])
            ->map(fn ($r) => ['name' => (string) $r->{$column}, 'href' => $prefix.$r->id])->all();
    }

    /** The bills of the legislatures of the places. @return list<array{name: string, href: string}> */
    private static function bills(string $name, bool $exact, array $places): array
    {
        if (! Schema::hasTable('legislatures')) {
            return [];
        }
        $legislatures = DB::table('legislatures')->whereIn('jurisdiction_id', $places)->whereNull('deleted_at')->limit(self::PLACE_CAP * 4)
            ->pluck('id')->map(fn ($id) => (string) $id)->all();

        return self::byName('bills', 'title', '/bills/', $name, $exact, 'introduced_at', 'legislature_id', $legislatures);
    }

    /**
     * The places of the person: the places of active residence and their ancestors, by indexed keys.
     *
     * @return list<string>
     */
    public static function places(string $userId): array
    {
        if (! Schema::hasTable('residency_confirmations') || ! Schema::hasTable('jurisdictions')) {
            return [];
        }
        $seen = [];
        $step = DB::table('residency_confirmations')->where('user_id', $userId)->where('is_active', true)->limit(self::PLACE_CAP)
            ->pluck('jurisdiction_id')->map(fn ($id) => (string) $id)->all();
        for ($depth = 0; $step !== [] && $depth < self::DEPTH; $depth++) {
            foreach ($step as $id) {
                $seen[$id] = true;
            }
            $step = DB::table('jurisdictions')->whereIn('id', $step)->whereNotNull('parent_id')->pluck('parent_id')
                ->map(fn ($id) => (string) $id)->reject(fn ($id) => isset($seen[$id]))->unique()->values()->all();
        }

        return array_keys($seen);
    }

    /**
     * The communities with civic institutions that carry the full name: one of the places, or a direct
     * child of one. The query is bounded by id and by the indexed parent_id.
     */
    private static function communityRows(string $name, array $places, bool $exact = true): \Illuminate\Support\Collection
    {
        if (! Schema::hasTable('jurisdictions') || $places === []) {
            return collect();
        }
        $q = DB::table('jurisdictions')->where(fn ($w) => $w->whereIn('id', $places)->orWhereIn('parent_id', $places))
            ->whereNull('deleted_at')->where('is_civic_active', true);
        self::whereName($q, 'name', $name, $exact);

        return $q->limit(self::LIMIT)->get(['id', 'name', 'slug']);
    }

    /** @return list<array{name: string, href: string}> */
    private static function communities(string $name, bool $exact, array $places): array
    {
        return $exact ? self::communityRows($name, $places)->map(fn ($r) => ['name' => (string) $r->name, 'href' => '/jurisdictions/'.$r->slug])->all() : [];
    }

    /** The newest election of the community with that name. @return list<array{name: string, href: string}> */
    private static function elections(string $name, bool $exact, array $places): array
    {
        if (! $exact || ! Schema::hasTable('elections')) {
            return [];
        }
        $out = [];
        foreach (self::communityRows($name, $places) as $place) {
            $id = DB::table('elections')->where('jurisdiction_id', $place->id)->whereNull('deleted_at')->orderByDesc('created_at')->value('id');
            if ($id !== null) {
                $out[] = ['name' => __(':name election', ['name' => $place->name]), 'href' => '/elections/'.$id];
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
