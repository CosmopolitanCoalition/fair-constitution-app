<?php

namespace App\Services\FirstStart;

use App\Services\Integrations\AddressLookup;
use App\Services\ResidencyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * First start, "Where is this box" and "Your places": a point or a typed place becomes the chain of
 * places from the neighbourhood to the planet.
 *
 * A point resolves the way the residency page resolves it (ResidencyService::locateJurisdiction):
 * one ST_Contains over the GIST index jurisdictions_geom_idx, so only the boundaries whose box
 * holds the point are tested, then ResidencyService::ancestorChain walks parent_id by primary key,
 * at most MAX_CHAIN_DEPTH rows. No statement here reads the planet.
 *
 * A typed place uses the box's address service when the owner connected one (AddressLookup).
 * Without it, the typed text is matched against place names through the lower(name)
 * text_pattern_ops index (migration 2026_09_14_213000): an exact match, then a prefix, each an
 * index range scan with a LIMIT and no ORDER BY, so the scan stops at the limit. The few rows that
 * come back are sorted here. An address keeps its street first, so each part between commas is tried
 * in turn: "123 Main St, Marrowford, LA 70601" finds Marrowford. The parts are bounded (MAX_PARTS).
 *
 * clean() is the breadcrumb rule: one entry per level, no two names in a row the same, levels the
 * data lacks are skipped, smallest place first. Place names are shown as the map data holds them:
 * the jurisdictions table keeps one name per place and no translations, so only the level words
 * are translated (c_firststart.level_*).
 */
class PlaceChain
{
    /** Matches returned for a typed place. */
    public const MATCHES = 8;

    /** The fewest characters of a typed place name before the name table is read. */
    public const MIN_TYPED = 2;

    private const COLS = ['id', 'name', 'adm_level', 'parent_id'];

    /** The parts of a typed address, split at its commas, that are read. */
    public const MAX_PARTS = 4;

    /** The fewest letters of a later part before names that only start with it count ("CA" is not a prefix). */
    public const MIN_PREFIX_LETTERS = 4;

    public function __construct(private readonly ResidencyService $residency) {}

    /**
     * The chain for a point, smallest place first, or null when no loaded boundary holds it.
     *
     * @return array{place: array<string, mixed>, chain: list<array<string, mixed>>}|null
     */
    public function locate(float $lat, float $lng): ?array
    {
        // A box with no map data asks a linked box (BorrowedPlaces). On a box with the map that gives null at once.
        $id = $this->residency->locateJurisdiction($lat, $lng)?->id ?? app(BorrowedPlaces::class)->point($lat, $lng);

        return $id === null ? null : $this->forJurisdiction((string) $id);
    }

    /**
     * The chain of one place, smallest place first.
     *
     * @return array{place: array<string, mixed>, chain: list<array<string, mixed>>}|null
     */
    public function forJurisdiction(string $jurisdictionId): ?array
    {
        $chain = self::clean($this->residency->ancestorChain($jurisdictionId));
        if ($chain === [] && app(BorrowedPlaces::class)->place($jurisdictionId) !== null) {
            $chain = self::clean($this->residency->ancestorChain($jurisdictionId));
        }
        if ($chain === []) {
            return null;
        }

        return ['place' => $chain[0], 'chain' => $chain];
    }

    /**
     * Matches for typed text. 'points' come from the address service and still need locate();
     * 'places' are jurisdictions and resolve with forJurisdiction().
     *
     * @return array{source: string, points: list<array<string, mixed>>, places: list<array<string, mixed>>}
     */
    public function search(string $typed): array
    {
        $typed = trim(preg_replace('/\s+/u', ' ', $typed) ?? '');
        $lookup = app(AddressLookup::class);
        if (mb_strlen($typed) >= 4 && rescue(fn () => $lookup->available(), false, false)) {
            $points = $lookup->search($typed);
            if ($points !== null) {
                return ['source' => 'address', 'points' => $points, 'places' => []];
            }
        }

        return ['source' => 'names', 'points' => [], 'places' => app(BorrowedPlaces::class)->search($typed) ?: $this->byName($typed)];
    }

    /**
     * Places whose name equals or starts with a part of the typed text: the first part that gives a match,
     * from left to right ("Marrowford, Lareth" -> "marrowford"). Bounded by the name index and LIMIT.
     *
     * @return list<array{id: string, name: string, adm_level: int, level: string, within: ?string}>
     */
    public function byName(string $typed): array
    {
        $parts = self::nameParts($typed);
        if ($parts === [] || ! Schema::hasTable('jurisdictions')) {
            return [];
        }

        $q = '';
        $rows = [];
        foreach ($parts as $names) {
            // An exact name wins over a longer name, so "boston ma" is Boston before it is "Boston Ma...".
            foreach ($names as $name => $mayPrefix) {
                $q = (string) $name;
                $rows = $this->exactName($q);
                if ($rows !== []) {
                    $rows = $mayPrefix ? $this->withPrefix($q, $rows) : $rows;
                    break 2;
                }
            }
            foreach ($names as $name => $mayPrefix) {
                $q = (string) $name;
                $rows = $mayPrefix ? $this->withPrefix($q, []) : [];
                if ($rows !== []) {
                    break 2;
                }
            }
        }
        if ($rows === []) {
            return [];
        }

        // The place each match sits in, so two places of one name can be told apart. One key read.
        $parentIds = array_values(array_unique(array_filter(array_map(fn ($r) => $r->parent_id ? (string) $r->parent_id : null, $rows))));
        $parents = $parentIds === [] ? [] : DB::table('jurisdictions')->whereIn('id', $parentIds)->pluck('name', 'id')->all();

        $out = array_map(fn ($r) => [
            'id' => (string) $r->id,
            'name' => (string) $r->name,
            'adm_level' => (int) $r->adm_level,
            'level' => self::level((int) $r->adm_level),
            'within' => $r->parent_id && isset($parents[(string) $r->parent_id]) ? (string) $parents[(string) $r->parent_id] : null,
        ], $rows);

        // Exact names first, then the smaller place first, then by name.
        usort($out, fn ($a, $b) => [mb_strtolower($a['name']) !== $q, -$a['adm_level'], $a['name']]
            <=> [mb_strtolower($b['name']) !== $q, -$b['adm_level'], $b['name']]);

        return $out;
    }

    /**
     * The names to look for in each part of the typed text, in order: name => a longer name may match too.
     * The first part is taken as typed. A later part loses its words with a digit (a postcode), and its
     * last word may go too ("marrowford la" -> "marrowford").
     *
     * @return list<array<string, bool>>
     */
    public static function nameParts(string $typed): array
    {
        $out = [];
        foreach (array_slice(explode(',', $typed), 0, self::MAX_PARTS) as $i => $part) {
            $part = mb_strtolower(trim($part));
            $names = [$part];
            if ($i > 0) {
                $words = array_values(array_filter(
                    preg_split('/\s+/u', $part) ?: [],
                    fn ($w) => $w !== '' && ! preg_match('/\p{N}/u', $w),
                ));
                $names = [implode(' ', $words)];
                if (count($words) > 1) {
                    $names[] = implode(' ', array_slice($words, 0, -1));
                }
            }
            $part = [];
            foreach ($names as $name) {
                $name = mb_substr($name, 0, 80);
                if (mb_strlen($name) >= self::MIN_TYPED) {
                    $part[$name] = $i === 0 || preg_match_all('/\p{L}/u', $name) >= self::MIN_PREFIX_LETTERS;
                }
            }
            if ($part !== []) {
                $out[] = $part;
            }
        }

        return $out;
    }

    /** @return list<object> */
    private function exactName(string $q): array
    {
        return DB::table('jurisdictions')->whereNull('deleted_at')
            ->whereRaw('lower(name) = ?', [$q])->limit(self::MATCHES)->get(self::COLS)->all();
    }

    /**
     * The rows, filled up to MATCHES with places whose name starts with the text.
     *
     * @param  list<object>  $rows
     * @return list<object>
     */
    private function withPrefix(string $q, array $rows): array
    {
        if (count($rows) >= self::MATCHES) {
            return $rows;
        }
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
        $seen = array_map(fn ($r) => (string) $r->id, $rows);
        $more = DB::table('jurisdictions')->whereNull('deleted_at')
            ->whereRaw("lower(name) LIKE ? ESCAPE '\\'", [$escaped.'%'])
            ->limit(self::MATCHES * 2)->get(self::COLS)->all();
        foreach ($more as $r) {
            if (count($rows) >= self::MATCHES) {
                break;
            }
            if (! in_array((string) $r->id, $seen, true)) {
                $rows[] = $r;
                $seen[] = (string) $r->id;
            }
        }

        return $rows;
    }

    /**
     * The breadcrumb rule. Takes rows in any order (ancestorChain gives the planet first) and gives
     * the smallest place first:
     *   - a row with no id or no name is skipped;
     *   - one entry per level: when two rows share a level, the one nearer the point is kept;
     *   - no two names in a row the same (letter case and spaces ignored): the smaller place is kept;
     *   - a level the data lacks is skipped, never filled.
     *
     * @param  iterable<array<string, mixed>|object>  $rows  each with id, name, adm_level
     * @return list<array{id: string, name: string, adm_level: int, level: string}>
     */
    public static function clean(iterable $rows): array
    {
        // Rows in input order, root first as ancestorChain gives them. The deeper of two rows on
        // one level is the later one, so the later row wins the level.
        $byLevel = [];
        foreach ($rows as $row) {
            $get = static fn (string $k) => is_array($row) ? ($row[$k] ?? null) : ($row->{$k} ?? null);
            $id = trim((string) $get('id'));
            $name = trim(preg_replace('/\s+/u', ' ', (string) $get('name')) ?? '');
            if ($id === '' || $name === '' || ! is_numeric($get('adm_level'))) {
                continue;
            }
            $adm = (int) $get('adm_level');
            $byLevel[$adm] = ['id' => $id, 'name' => $name, 'adm_level' => $adm, 'level' => self::level($adm)];
        }
        krsort($byLevel); // smallest place (highest level number) first

        $out = [];
        foreach ($byLevel as $entry) {
            $last = $out === [] ? null : $out[count($out) - 1];
            if ($last !== null && mb_strtolower($last['name']) === mb_strtolower($entry['name'])) {
                continue; // the same name one level up: the smaller place already stands for it
            }
            $out[] = $entry;
        }

        return $out;
    }

    /** The level word key of an administrative level. */
    public static function level(int $adm): string
    {
        return match (true) {
            $adm <= 0 => 'planet',
            $adm === 1 => 'country',
            $adm === 2 => 'region',
            $adm === 3 => 'county',
            $adm === 4 => 'city',
            $adm === 5 => 'borough',
            default => 'neighbourhood',
        };
    }
}
