<?php

namespace App\Services\Setup;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setup as one flow (W-0611). Orders the existing setup steps around one new fact, the geography
 * lock:
 *
 *   1. review    the geography, from cheap status data only
 *   2. lock      the node operator agrees the geography and locks it
 *   3. generate  district generation starts through the existing start control
 *                (POST /api/jurisdictions/accept-maps) and shows the existing progress
 *   4. maps      when generation ends, the flow links to the maps
 *
 * Every read here is bounded: one indexed EXISTS-style lookup of the root place, the newest row of
 * small run tables, the active row of jurisdiction_maps, and the per-level counts from the setup
 * rollup cache (SetupProgressRollup), which never scans in a web request. Nothing here counts the
 * jurisdictions or users tables.
 *
 * The flow decides which controls it offers. Geography controls are offered only while the lock is
 * open. The lock does not reach into the geodata or districting engines.
 */
class SetupFlow
{
    /** Control ids that change the geography. The flow offers none of these while locked. */
    public const GEOGRAPHY_CONTROLS = ['edit_map_data', 'repair_places', 'lock'];

    public function __construct(private GeographyLock $lock) {}

    /**
     * The whole flow for one viewer.
     *
     * @return array<string,mixed>
     */
    public function describe(?User $viewer): array
    {
        $geography = $this->geography();
        $lock = $this->lock->state();
        $generation = $this->generation();
        $operator = (bool) ($viewer?->is_operator ?? false);

        $hasGeography = $geography['root'] !== null;
        $locked = $lock['locked'];
        $runStatus = $generation['status'];
        $generationDone = $runStatus === 'done';
        $generationLive = in_array($runStatus, ['queued', 'sizing', 'mapping', 'halted'], true);

        $steps = [
            ['id' => 'review', 'status' => $locked ? 'done' : ($hasGeography ? 'current' : 'waiting')],
            ['id' => 'lock', 'status' => $locked ? 'done' : ($hasGeography ? 'current' : 'waiting')],
            ['id' => 'generate', 'status' => $generationDone ? 'done' : ($locked ? 'current' : 'waiting')],
            ['id' => 'maps', 'status' => $generationDone ? 'done' : 'waiting'],
        ];

        return [
            'geography' => $geography,
            'lock' => $lock,
            'generation' => $generation,
            'steps' => $steps,
            'controls' => $this->controls($operator, $hasGeography, $locked, $generationDone, $generationLive, $geography['root']),
            'maps' => $generationDone ? $this->mapLinks($geography['root']) : [],
            'can_act' => $operator,
            'signed_in' => $viewer !== null,
        ];
    }

    /**
     * The cheap summary of the geography that a lock records.
     *
     * @return array<string,mixed>
     */
    public function snapshot(): array
    {
        $g = $this->geography();

        return [
            'root' => $g['root']['name'] ?? null,
            'places' => $g['places'],
            'population' => $g['population'],
            'levels' => array_map(fn ($l) => ['level' => $l['level'], 'count' => $l['count']], $g['levels']),
            'counts_at' => $g['counts_at'],
            'jurisdiction_map' => $g['jurisdiction_map'],
            'map_data_run' => $g['map_data_run'],
            'map_accepted_at' => $g['map_accepted_at'],
        ];
    }

    public function hasGeography(): bool
    {
        return $this->root() !== null;
    }

    /**
     * The controls the flow offers right now. A non-operator gets none. While the lock is open the
     * operator may change the map data and lock it. While locked the operator may start generation
     * and may lift the lock; nothing that changes the geography is offered.
     *
     * @return list<array<string,mixed>>
     */
    private function controls(bool $operator, bool $hasGeography, bool $locked, bool $done, bool $live, ?array $root): array
    {
        if (! $operator) {
            return [];
        }

        if (! $locked) {
            $out = [['id' => 'edit_map_data', 'href' => '/setup/step/2']];
            if ($root !== null && ($root['slug'] ?? null)) {
                $out[] = ['id' => 'repair_places', 'href' => '/jurisdictions/'.$root['slug']];
            }
            if ($hasGeography) {
                $out[] = ['id' => 'lock'];
            }

            return $out;
        }

        $out = [];
        if (! $done && ! $live) {
            $out[] = ['id' => 'generate'];
        }
        // The lift is the escape hatch. It is offered in every locked state, a live run included.
        $out[] = ['id' => 'lift'];

        return $out;
    }

    /** @return list<array{id:string,href:string}> */
    private function mapLinks(?array $root): array
    {
        $links = [['id' => 'map_dashboard', 'href' => '/setup/step/3']];
        if ($root !== null && ($root['slug'] ?? null)) {
            array_unshift($links, ['id' => 'root_map', 'href' => '/legislatures/'.$root['slug']]);
        }
        $links[] = ['id' => 'all_places', 'href' => '/jurisdictions'];

        return $links;
    }

    /** @return array{id:string,name:string,slug:?string}|null */
    private function root(): ?array
    {
        if (! Schema::hasTable('jurisdictions')) {
            return null;
        }
        // One row on the indexed adm_level column; the same read as SetupController's root.
        $row = DB::table('jurisdictions')
            ->where('adm_level', 0)
            ->whereNull('deleted_at')
            ->orderBy('created_at')
            ->first(['id', 'name', 'slug']);

        return $row === null ? null : ['id' => (string) $row->id, 'name' => (string) $row->name, 'slug' => $row->slug];
    }

    /**
     * The geography review: the root place, the per-level counts from the rollup cache, the active
     * version of the place map, the newest map data run, and the acceptance stamp.
     *
     * @return array<string,mixed>
     */
    private function geography(): array
    {
        $counts = $this->levelCounts();

        return [
            'root' => $this->root(),
            'places' => (int) ($counts['values']['total'] ?? 0),
            'population' => (int) ($counts['values']['total_sum_pop'] ?? 0),
            'levels' => array_values(array_map(fn ($l) => [
                'level' => (int) ($l['level'] ?? 0),
                'label' => (string) ($l['label'] ?? ''),
                'count' => (int) ($l['count'] ?? 0),
                'with_pop' => (int) ($l['with_pop'] ?? 0),
            ], (array) ($counts['values']['by_level'] ?? []))),
            'counts_at' => $counts['computed_at'],
            'counts_state' => $counts['state'],
            'jurisdiction_map' => $this->activeJurisdictionMap(),
            'map_data_run' => $this->newestRun('geodata_runs', ['id', 'status', 'phase']),
            'map_accepted_at' => $this->settingsValue('map_accepted_at'),
        ];
    }

    /**
     * The per-level counts. A cache read that warms a cold copy off the request thread; a missing
     * copy reads as 'computing' with zero counts.
     *
     * @return array{values:?array,computed_at:?string,state:string}
     */
    private function levelCounts(): array
    {
        $rollup = app(SetupProgressRollup::class);
        try {
            $out = $rollup->readOrWarm('jurisdictions');
        } catch (\Throwable) {
            $out = $rollup->read('jurisdictions');
        }

        return ['values' => $out['values'], 'computed_at' => $out['computed_at'], 'state' => $out['state']];
    }

    /** @return array<string,mixed>|null */
    private function activeJurisdictionMap(): ?array
    {
        if (! Schema::hasTable('jurisdiction_maps')) {
            return null;
        }
        $row = DB::table('jurisdiction_maps')
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->orderByDesc('version_no')
            ->first(['id', 'name', 'version_no']);

        return $row === null ? null : ['id' => (string) $row->id, 'name' => (string) $row->name, 'version' => (int) $row->version_no];
    }

    /**
     * The district generation state, read from the newest autoscale run row.
     *
     * @return array{status:?string,run_id:?string,finished_at:?string}
     */
    private function generation(): array
    {
        $run = $this->newestRun('autoscale_runs', ['id', 'status', 'finished_at']);

        return [
            'status' => $run['status'] ?? null,
            'run_id' => $run['id'] ?? null,
            'finished_at' => $run['finished_at'] ?? null,
        ];
    }

    /**
     * The newest row of a small run table, or null.
     *
     * @param  list<string>  $columns
     * @return array<string,mixed>|null
     */
    private function newestRun(string $table, array $columns): ?array
    {
        if (! Schema::hasTable($table)) {
            return null;
        }
        $row = DB::table($table)->orderByDesc('created_at')->first($columns);

        return $row === null ? null : array_map(fn ($v) => $v === null ? null : (string) $v, (array) $row);
    }

    private function settingsValue(string $column): ?string
    {
        if (! Schema::hasTable('instance_settings')) {
            return null;
        }
        $row = DB::table('instance_settings')->whereNull('deleted_at')->first();
        $value = $row !== null ? ($row->{$column} ?? null) : null;

        return $value === null ? null : (string) $value;
    }
}
