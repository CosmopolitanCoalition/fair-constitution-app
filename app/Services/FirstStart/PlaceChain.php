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
 * come back are sorted here.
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

    public function __construct(private readonly ResidencyService $residency) {}

    /**
     * The chain for a point, smallest place first, or null when no loaded boundary holds it.
     *
     * @return array{place: array<string, mixed>, chain: list<array<string, mixed>>}|null
     */
    public function locate(float $lat, float $lng): ?array
    {
        $found = $this->residency->locateJurisdiction($lat, $lng);
        if ($found === null) {
            return null;
        }

        return $this->forJurisdiction((string) $found->id);
    }

    /**
     * The chain of one place, smallest place first.
     *
     * @return array{place: array<string, mixed>, chain: list<array<string, mixed>>}|null
     */
    public function forJurisdiction(string $jurisdictionId): ?array
    {
        $chain = self::clean($this->residency->ancestorChain($jurisdictionId));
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

        return ['source' => 'names', 'points' => [], 'places' => $this->byName($typed)];
    }

    /**
     * Places whose name equals or starts with the typed text. Bounded by the name index and LIMIT.
     *
     * @return list<array{id: string, name: string, adm_level: int, level: string, within: ?string}>
     */
    public function byName(string $typed): array
    {
        // The address part before the first comma names the place ("Marrowford, Lareth" -> "marrowford").
        $q = mb_strtolower(trim(explode(',', $typed)[0]));
        if (mb_strlen($q) < self::MIN_TYPED || ! Schema::hasTable('jurisdictions')) {
            return [];
        }
        $q = mb_substr($q, 0, 80);
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
        $cols = ['id', 'name', 'adm_level', 'parent_id'];

        $rows = DB::table('jurisdictions')->whereNull('deleted_at')
            ->whereRaw('lower(name) = ?', [$q])->limit(self::MATCHES)->get($cols)->all();
        if (count($rows) < self::MATCHES) {
            $seen = array_map(fn ($r) => (string) $r->id, $rows);
            $more = DB::table('jurisdictions')->whereNull('deleted_at')
                ->whereRaw("lower(name) LIKE ? ESCAPE '\\'", [$escaped.'%'])
                ->limit(self::MATCHES * 2)->get($cols)->all();
            foreach ($more as $r) {
                if (count($rows) >= self::MATCHES) {
                    break;
                }
                if (! in_array((string) $r->id, $seen, true)) {
                    $rows[] = $r;
                    $seen[] = (string) $r->id;
                }
            }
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
