<?php

namespace App\Services\Atlas;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane atlas-boot (W-0693) - the people layer of the Atlas, opt-in only.
 *
 * A person clicks once and one nameless point stands for them at a coarse grid cell near their
 * residence. The cell is computed once, at opt-in, from the centre point of their home place,
 * snapped to the grid whose size is an Atlas setting. A second click removes it at once.
 *
 * The page never reads people. The opt-in and the opt-out keep a count per cell in
 * atlas_people_cells, and the layer is built from those counts. A cell with fewer people than the
 * floor (the k-anonymity floor) merges into the next coarser cell, twice the size, before
 * anything is shown. A group that stays below the floor at the coarsest step is not shown.
 * No id, no name and no time leave this class: a shown point is a cell centre and a count.
 *
 * Methods that change something return null when they succeed, or one plain sentence.
 */
class AtlasPeople
{
    public const OPTINS = 'atlas_people_optins';

    public const CELLS = 'atlas_people_cells';

    /** How many times a small cell may double in size to reach the floor. */
    public const MERGE_STEPS = 4;

    /** The most cell rows one page read takes. The map is orientation, not a census. */
    public const MAX_CELLS = 20000;

    public function __construct(
        private readonly AtlasSettings $settings,
        private readonly ResidencePoint $residence,
    ) {}

    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::OPTINS) && Schema::hasTable(self::CELLS);
        } catch (\Throwable) {
            return false;
        }
    }

    public function isOn(string $userId): bool
    {
        return $this->ready() && DB::table(self::OPTINS)->where('user_id', $userId)->exists();
    }

    /** Put the person on the map. Doing it twice changes nothing. */
    public function optIn(string $userId): ?string
    {
        if (! $this->ready()) {
            return __('The map is not ready on this node yet.');
        }
        if ($this->isOn($userId)) {
            return null;
        }
        $point = $this->residence->forUser($userId);
        if ($point === null) {
            return __('Confirm where you live first. The map uses your home place to find your area.');
        }
        $cell = self::cell($point[0], $point[1], $this->settings->gridDegrees());

        try {
            DB::transaction(function () use ($userId, $cell) {
                $now = now();
                DB::table(self::OPTINS)->insert([
                    'id' => (string) Str::uuid(), 'user_id' => $userId,
                    'cell_key' => $cell['key'], 'cell_lat' => $cell['lat'], 'cell_lng' => $cell['lng'],
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $row = DB::table(self::CELLS)->where('cell_key', $cell['key'])->lockForUpdate()->first(['id']);
                if ($row === null) {
                    DB::table(self::CELLS)->insert([
                        'id' => (string) Str::uuid(), 'cell_key' => $cell['key'], 'grid_degrees' => $cell['grid'],
                        'lat' => $cell['lat'], 'lng' => $cell['lng'], 'people' => 1,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                } else {
                    DB::table(self::CELLS)->where('id', $row->id)->update(['people' => DB::raw('people + 1'), 'updated_at' => $now]);
                }
            });
        } catch (\Illuminate\Database\QueryException) {
            // A second click that raced the first one hits the one-row-per-person rule. The person is on the map.
            return $this->isOn($userId) ? null : __('The map could not save that. Try again.');
        }

        return null;
    }

    /** Take the person off the map at once. */
    public function optOut(string $userId): ?string
    {
        if (! $this->ready()) {
            return null;
        }
        DB::transaction(function () use ($userId) {
            $row = DB::table(self::OPTINS)->where('user_id', $userId)->lockForUpdate()->first(['id', 'cell_key']);
            if ($row === null) {
                return;
            }
            DB::table(self::OPTINS)->where('id', $row->id)->delete();
            DB::table(self::CELLS)->where('cell_key', $row->cell_key)->where('people', '>', 0)
                ->update(['people' => DB::raw('people - 1'), 'updated_at' => now()]);
            DB::table(self::CELLS)->where('cell_key', $row->cell_key)->where('people', '<=', 0)->delete();
        });

        return null;
    }

    /**
     * The people layer as the page draws it: each shown point is [lng, lat, count], and `people`
     * is the sum of the shown counts. A group below the floor is merged, and if it stays below
     * the floor at the coarsest step it is left out of both.
     *
     * @return array{points: list<array{0: float, 1: float, 2: int}>, people: int, floor: int, grid: float}
     */
    public function layer(): array
    {
        $grid = $this->settings->gridDegrees();
        $floor = $this->settings->kFloor();
        $empty = ['points' => [], 'people' => 0, 'floor' => $floor, 'grid' => $grid];
        if (! $this->ready()) {
            return $empty;
        }
        $rows = DB::table(self::CELLS)->where('people', '>', 0)->orderByDesc('people')->limit(self::MAX_CELLS)->get(['lat', 'lng', 'people']);
        $pending = [];
        foreach ($rows as $r) {
            $pending[] = ['lat' => (float) $r->lat, 'lng' => (float) $r->lng, 'n' => (int) $r->people];
        }

        $points = [];
        $total = 0;
        for ($step = 0; $step <= self::MERGE_STEPS && $pending !== []; $step++) {
            $size = $grid * (2 ** $step);
            $groups = [];
            foreach ($pending as $p) {
                $c = self::cell($p['lat'], $p['lng'], $size);
                $groups[$c['key']] ??= ['lat' => $c['lat'], 'lng' => $c['lng'], 'n' => 0];
                $groups[$c['key']]['n'] += $p['n'];
            }
            $pending = [];
            foreach ($groups as $g) {
                if ($g['n'] >= $floor) {
                    $points[] = [round($g['lng'], 4), round($g['lat'], 4), $g['n']];
                    $total += $g['n'];
                } else {
                    // The group moves on as one entry at its cell centre, so the next step merges it whole.
                    $pending[] = $g;
                }
            }
        }

        return ['points' => $points, 'people' => $total, 'floor' => $floor, 'grid' => $grid];
    }

    /**
     * The grid cell that holds a point. Cells are counted from the south-west corner of the
     * world, so a cell never straddles the date line or a pole.
     *
     * @return array{key: string, lat: float, lng: float, grid: float}
     */
    public static function cell(float $lat, float $lng, float $grid): array
    {
        $lat = max(-90.0, min(90.0, $lat));
        $lng = fmod($lng + 180.0, 360.0);
        if ($lng < 0) {
            $lng += 360.0;
        }
        $rows = (int) ceil(180.0 / $grid);
        $cols = (int) ceil(360.0 / $grid);
        $i = min($rows - 1, (int) floor(($lat + 90.0) / $grid));
        $j = min($cols - 1, (int) floor($lng / $grid));
        $cLat = min(90.0, -90.0 + ($i + 0.5) * $grid);
        $cLng = min(180.0, -180.0 + ($j + 0.5) * $grid);

        return [
            'key' => number_format($grid, 4, '.', '').':'.$i.':'.$j,
            'lat' => round($cLat, 5),
            'lng' => round($cLng, 5),
            'grid' => $grid,
        ];
    }
}
