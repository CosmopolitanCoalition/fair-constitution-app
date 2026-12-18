<?php

namespace App\Services\Demo\Display;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The place a display-only demo shows (W-0828).
 *
 * The order is: the node owner's own place, else the only top-level place, else the top-level
 * place with the lowest level. The read makes at most 3 small indexed queries. It never reads a
 * geometry column and never scans the whole place table.
 *
 * Return shape: ['id' => string, 'name' => string, 'population' => ?int,
 * 'official_languages' => list<string>], or null when no place exists.
 */
final class DemoPlace
{
    /** The columns read from a place row. No geometry. */
    private const COLUMNS = ['id', 'name', 'population', 'official_languages'];

    private function __construct() {}

    /** @return array{id: string, name: string, population: ?int, official_languages: list<string>}|null */
    public static function resolve(): ?array
    {
        $own = self::ownersPlace();
        if ($own !== null) {
            return $own;
        }

        try {
            // One read gives both fallbacks. With one top-level place it is that place.
            // With more, the lowest level comes first, then the name.
            $row = DB::table('jurisdictions')->whereNull('parent_id')->whereNull('deleted_at')
                ->orderBy('adm_level')->orderBy('name')->orderBy('id')
                ->first(self::COLUMNS);
        } catch (Throwable) {
            return null;
        }

        return $row === null ? null : self::shape($row);
    }

    /** @return array{id: string, name: string, population: ?int, official_languages: list<string>}|null */
    public static function of(string $jurisdictionId): ?array
    {
        if ($jurisdictionId === '') {
            return null;
        }
        try {
            $row = DB::table('jurisdictions')->where('id', $jurisdictionId)->whereNull('deleted_at')
                ->first(self::COLUMNS);
        } catch (Throwable) {
            return null;
        }

        return $row === null ? null : self::shape($row);
    }

    /** The owner's own place: the active residency row at depth 0. Two queries at most. */
    private static function ownersPlace(): ?array
    {
        try {
            $owner = DB::table('instance_settings')->value('first_run_owner_id');
            if ($owner === null || $owner === '') {
                return null;
            }
            // Depth 0 is the declared home place. A row with no depth comes last.
            $row = DB::table('residency_confirmations as rc')
                ->join('jurisdictions as j', 'j.id', '=', 'rc.jurisdiction_id')
                ->where('rc.user_id', (string) $owner)
                ->where('rc.is_active', true)
                ->whereNull('j.deleted_at')
                ->orderByRaw('CASE WHEN rc.depth IS NULL THEN 1 ELSE 0 END')
                ->orderBy('rc.depth')
                ->orderByDesc('rc.confirmed_at')
                ->first(['j.id', 'j.name', 'j.population', 'j.official_languages']);
        } catch (Throwable) {
            return null;
        }

        return $row === null ? null : self::shape($row);
    }

    /** @return array{id: string, name: string, population: ?int, official_languages: list<string>} */
    private static function shape(object $row): array
    {
        $population = $row->population ?? null;

        return [
            'id' => (string) $row->id,
            'name' => (string) $row->name,
            'population' => $population === null ? null : (int) $population,
            'official_languages' => self::languages($row->official_languages ?? null),
        ];
    }

    /** @return list<string> */
    private static function languages(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        if (! is_array($value)) {
            return ['en'];
        }
        $out = array_values(array_filter($value, static fn ($l) => is_string($l) && $l !== ''));

        return $out === [] ? ['en'] : $out;
    }
}
