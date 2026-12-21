<?php

namespace App\Services\Legislature;

use App\Models\Law;
use App\Models\Legislature;
use App\Models\LegislatureDistrictMap;
use App\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Work row W-0717: the next district map of a legislature is picked by a standing rule
 * and takes effect when the term ends.
 *
 * THE CENSUS RULE. A census year is loaded for a legislature that has an active map
 * (censusLoaded). The draft map derived after that load becomes the next map (the newest
 * draft of the legislature made at or after the load, or the draft the caller names).
 * Nobody changes the status of a map by hand.
 *
 * THE ACT. A recorded legislative act of the same legislature that names a map by its
 * id replaces the pick of the rule (onLawEnacted, nameByAct). The newest act wins.
 *
 * THE TERM BOUNDARY. The active map stays active for the whole term. When the general
 * election is certified and the next term starts, the next map becomes the active map
 * and the earlier map is archived (applyAtTermBoundary). The first election made in the
 * next term therefore draws its races from the new map. Races that are published keep
 * the map they were made from.
 *
 * This class draws no district and changes no seat. It reads and writes the status of
 * maps that the districting tools made.
 */
final class NextDistrictMap
{
    public const TABLE = 'legislature_next_maps';

    public const SOURCE_CENSUS = 'census_rule';
    public const SOURCE_ACT = 'legislative_act';

    public const STATUS_WAITING = 'waiting';
    public const STATUS_MARKED = 'marked';
    public const STATUS_APPLIED = 'applied';
    public const STATUS_REPLACED = 'replaced';

    public function __construct(private readonly AuditService $audit)
    {
    }

    /** The table exists. The answer is read on every call and never kept. */
    public static function ready(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * A census year was loaded for this legislature. Returns the pick as it stands, or
     * null when the legislature has no active map (the first map is not a next map).
     */
    public function censusLoaded(string $legislatureId, int $year, ?string $derivedMapId = null): ?object
    {
        if (! self::ready() || $this->activeMapId($legislatureId) === null) {
            return null;
        }

        return DB::transaction(function () use ($legislatureId, $year, $derivedMapId) {
            $row = DB::table(self::TABLE)
                ->where('legislature_id', $legislatureId)
                ->where('source', self::SOURCE_CENSUS)
                ->whereIn('status', [self::STATUS_WAITING, self::STATUS_MARKED])
                ->orderByDesc('census_year')
                ->lockForUpdate()
                ->first();

            // An earlier census year never replaces a later one.
            if ($row !== null && (int) $row->census_year > $year) {
                return $this->pick($legislatureId);
            }

            if ($row === null || (int) $row->census_year !== $year) {
                if ($row !== null) {
                    DB::table(self::TABLE)->where('id', $row->id)->update(['status' => self::STATUS_REPLACED, 'updated_at' => now()]);
                }
                DB::table(self::TABLE)->insert([
                    'id' => (string) Str::uuid(),
                    'legislature_id' => $legislatureId,
                    'census_year' => $year,
                    'source' => self::SOURCE_CENSUS,
                    'status' => self::STATUS_WAITING,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if ($derivedMapId !== null) {
                $this->draftDerived($legislatureId, $derivedMapId);
            }

            return $this->pick($legislatureId);
        });
    }

    /** The districting tools finished a draft derived from the loaded census year. */
    public function draftDerived(string $legislatureId, string $mapId): ?object
    {
        if (! self::ready() || ! $this->isDraftOf($legislatureId, $mapId)) {
            return null;
        }

        $row = $this->censusRow($legislatureId);

        if ($row === null) {
            return null;
        }

        DB::table(self::TABLE)->where('id', $row->id)->update([
            'map_id' => $mapId, 'status' => self::STATUS_MARKED, 'marked_at' => now(), 'updated_at' => now(),
        ]);

        return $this->pick($legislatureId);
    }

    /**
     * A law of this legislature was enacted. When its text names a draft map of the
     * legislature by id, that map is the next map.
     */
    public function onLawEnacted(Law $law, string $text): ?object
    {
        if (! self::ready() || $law->legislature_id === null || ! Str::contains($text, '-')) {
            return null;
        }

        $drafts = DB::table('legislature_district_maps')
            ->where('legislature_id', (string) $law->legislature_id)
            ->where('status', LegislatureDistrictMap::STATUS_DRAFT)
            ->whereNull('deleted_at')
            ->orderByDesc('created_at')
            ->limit(200)
            ->pluck('id');

        foreach ($drafts as $mapId) {
            if (Str::contains($text, (string) $mapId)) {
                return $this->nameByAct((string) $law->legislature_id, (string) $mapId, (string) $law->id);
            }
        }

        return null;
    }

    /** A recorded act names a map. It replaces the pick of the census rule. */
    public function nameByAct(string $legislatureId, string $mapId, string $lawId): ?object
    {
        if (! self::ready() || ! $this->isDraftOf($legislatureId, $mapId)) {
            return null;
        }

        $law = DB::table('laws')->where('id', $lawId)->whereNull('deleted_at')->first();

        if ($law === null || (string) ($law->legislature_id ?? '') !== $legislatureId) {
            return null;
        }

        return DB::transaction(function () use ($legislatureId, $mapId, $lawId) {
            DB::table(self::TABLE)
                ->where('legislature_id', $legislatureId)
                ->where('source', self::SOURCE_ACT)
                ->where('status', self::STATUS_MARKED)
                ->update(['status' => self::STATUS_REPLACED, 'updated_at' => now()]);

            DB::table(self::TABLE)->insert([
                'id' => (string) Str::uuid(),
                'legislature_id' => $legislatureId,
                'map_id' => $mapId,
                'source' => self::SOURCE_ACT,
                'law_id' => $lawId,
                'status' => self::STATUS_MARKED,
                'marked_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $this->pick($legislatureId);
        });
    }

    /**
     * The next map as it stands: the map an act names, else the map of the census rule.
     * A waiting census row takes the newest draft made at or after the load.
     */
    public function pick(string $legislatureId): ?object
    {
        if (! self::ready()) {
            return null;
        }

        $act = DB::table(self::TABLE)
            ->where('legislature_id', $legislatureId)
            ->where('source', self::SOURCE_ACT)
            ->where('status', self::STATUS_MARKED)
            ->orderByDesc('marked_at')
            ->orderByDesc('created_at')
            ->first();

        if ($act !== null && $this->isDraftOf($legislatureId, (string) $act->map_id)) {
            return $act;
        }

        $row = $this->censusRow($legislatureId);

        if ($row === null) {
            return null;
        }

        if ($row->status === self::STATUS_WAITING || ! $this->isDraftOf($legislatureId, (string) $row->map_id)) {
            $derived = DB::table('legislature_district_maps')
                ->where('legislature_id', $legislatureId)
                ->where('status', LegislatureDistrictMap::STATUS_DRAFT)
                ->whereNull('deleted_at')
                ->where('created_at', '>=', $row->created_at)
                ->orderByDesc('created_at')
                ->value('id');

            if ($derived === null) {
                return null;
            }

            DB::table(self::TABLE)->where('id', $row->id)->update([
                'map_id' => $derived, 'status' => self::STATUS_MARKED, 'marked_at' => now(), 'updated_at' => now(),
            ]);
            $row = DB::table(self::TABLE)->where('id', $row->id)->first();
        }

        return $row;
    }

    /**
     * The term of the legislature ended and the next one starts. The next map becomes the
     * active map. Returns the id of the map that became active, or null when none is picked.
     */
    public function applyAtTermBoundary(Legislature $legislature): ?string
    {
        if (! self::ready()) {
            return null;
        }

        $legislatureId = (string) $legislature->id;

        return DB::transaction(function () use ($legislature, $legislatureId) {
            $row = $this->pick($legislatureId);

            if ($row === null || $row->map_id === null) {
                return null;
            }

            $mapId = (string) $row->map_id;

            // A map with no district cannot hold a race. It stays the pick and is not applied.
            if (! DB::table('legislature_districts')->where('map_id', $mapId)->whereNull('deleted_at')->exists()) {
                return null;
            }

            // A map the race plan refuses (a district with no seat, or with more seats than one
            // district may hold) would stop the first election of the new term. It stays the
            // pick and the current map stays active (the same bound as
            // ElectionLifecycleService::racePlan).
            $ceiling = \App\Services\ConstitutionalDefaults::ceiling((string) $legislature->jurisdiction_id);
            $refused = DB::table('legislature_districts')->where('map_id', $mapId)->whereNull('deleted_at')
                ->where(fn ($q) => $q->where('seats', '<', 1)->orWhere('seats', '>', $ceiling))
                ->exists();

            if ($refused) {
                return null;
            }

            $earlier = $this->activeMapId($legislatureId);
            $today = now()->toDateString();

            DB::table('legislature_district_maps')
                ->where('legislature_id', $legislatureId)
                ->where('status', LegislatureDistrictMap::STATUS_ACTIVE)
                ->where('id', '!=', $mapId)
                ->whereNull('deleted_at')
                ->update(['status' => LegislatureDistrictMap::STATUS_ARCHIVED, 'effective_end' => now()->subDay()->toDateString(), 'updated_at' => now()]);

            DB::table('legislature_district_maps')->where('id', $mapId)->update([
                'status' => LegislatureDistrictMap::STATUS_ACTIVE, 'effective_start' => $today, 'updated_at' => now(),
            ]);

            DB::table(self::TABLE)
                ->where('legislature_id', $legislatureId)
                ->whereIn('status', [self::STATUS_WAITING, self::STATUS_MARKED])
                ->where('id', '!=', $row->id)
                ->update(['status' => self::STATUS_REPLACED, 'updated_at' => now()]);

            DB::table(self::TABLE)->where('id', $row->id)->update([
                'status' => self::STATUS_APPLIED, 'applied_at' => now(),
                'applied_term_number' => $legislature->term_number !== null ? (int) $legislature->term_number : null,
                'updated_at' => now(),
            ]);

            $this->audit->append(
                module: 'legislature',
                event: 'district_map.next_applied',
                payload: [
                    'legislature_id' => $legislatureId,
                    'map_id' => $mapId,
                    'earlier_map_id' => $earlier,
                    'source' => (string) $row->source,
                    'census_year' => $row->census_year !== null ? (int) $row->census_year : null,
                    'law_id' => $row->law_id !== null ? (string) $row->law_id : null,
                ],
                ref: 'F-ELB-001',
                jurisdictionId: (string) $legislature->jurisdiction_id,
            );

            return $mapId;
        });
    }

    private function censusRow(string $legislatureId): ?object
    {
        return DB::table(self::TABLE)
            ->where('legislature_id', $legislatureId)
            ->where('source', self::SOURCE_CENSUS)
            ->whereIn('status', [self::STATUS_WAITING, self::STATUS_MARKED])
            ->orderByDesc('census_year')
            ->first();
    }

    private function activeMapId(string $legislatureId): ?string
    {
        $id = DB::table('legislature_district_maps')
            ->where('legislature_id', $legislatureId)
            ->where('status', LegislatureDistrictMap::STATUS_ACTIVE)
            ->whereNull('deleted_at')
            ->value('id');

        return $id !== null ? (string) $id : null;
    }

    private function isDraftOf(string $legislatureId, string $mapId): bool
    {
        return $mapId !== '' && DB::table('legislature_district_maps')
            ->where('id', $mapId)
            ->where('legislature_id', $legislatureId)
            ->where('status', LegislatureDistrictMap::STATUS_DRAFT)
            ->whereNull('deleted_at')
            ->exists();
    }
}
