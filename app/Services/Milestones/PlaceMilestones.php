<?php

namespace App\Services\Milestones;

use App\Domain\Milestones\PlaceMilestoneCatalog as Catalog;
use App\Services\AuditService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane milestones (W-0706): the one writer and reader of place_milestones.
 *
 * A milestone is awarded once per place. The row carries the place, the milestone id, the
 * date and the institutional record that proved it. It never carries a user id. Each award
 * is sealed in the audit chain with no actor.
 *
 * Two doors award:
 *  - afterCertification(), afterStipendRun() and afterRevenueStream(): called at the end of the
 *    existing flows (the F-ELB-004 handler, the civic stipend clock job, the enactment of a
 *    revenue act), so the milestone appears at once.
 *  - PlaceMilestoneSweep: reads the small institutional tables in bounded batches. It is the
 *    backfill for past records and the repair for records written by other paths.
 *
 * The walls read this table only. A wall request never walks the places table or any table of
 * people: the child-place wall uses parent_jurisdiction_id, copied when the milestone is earned.
 */
class PlaceMilestones
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    /** True when the milestone table exists on this node. */
    public static function ready(): bool
    {
        return Schema::hasTable('place_milestones');
    }

    /**
     * Award one milestone to one place. Returns true when a row was written, false when the
     * place already holds it. An earlier date than the stored one moves the date back.
     */
    public function award(string $jurisdictionId, string $key, CarbonInterface|string|null $at = null, ?string $sourceTable = null, ?string $sourceId = null): bool
    {
        Catalog::get($key); // an unknown id is refused before any write
        if (! self::ready() || $jurisdictionId === '') {
            return false;
        }
        $earned = $at === null ? Carbon::now() : Carbon::parse($at);

        $existing = DB::table('place_milestones')
            ->where('jurisdiction_id', $jurisdictionId)
            ->where('milestone_key', $key)
            ->first(['id', 'earned_at']);
        if ($existing !== null) {
            if ($earned->lt(Carbon::parse($existing->earned_at))) {
                $this->redate((string) $existing->id, $jurisdictionId, $key, $earned);
            }

            return false;
        }

        $parent = DB::table('jurisdictions')->where('id', $jurisdictionId)->value('parent_id');

        return DB::transaction(function () use ($jurisdictionId, $key, $earned, $sourceTable, $sourceId, $parent): bool {
            // The row first: when two paths award the same milestone at once (the hook and the
            // sweep), only the one whose row lands seals an audit entry.
            $rowId = (string) Str::uuid();
            $written = DB::table('place_milestones')->insertOrIgnore([
                'id' => $rowId,
                'jurisdiction_id' => $jurisdictionId,
                'parent_jurisdiction_id' => $parent === null ? null : (string) $parent,
                'milestone_key' => $key,
                'earned_at' => $earned,
                'source_table' => $sourceTable,
                'source_id' => $sourceId,
                'audit_seq' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($written === 0) {
                return false;
            }

            $entry = $this->audit->append(
                module: 'milestones',
                event: 'milestone/earned',
                payload: [
                    'milestone' => $key,
                    'jurisdiction_id' => $jurisdictionId,
                    'earned_at' => $earned->toIso8601String(),
                    'source' => $sourceTable,
                ],
                ref: null,
                actorId: null,
                jurisdictionId: $jurisdictionId,
            );
            if ($entry->seq !== null) {
                DB::table('place_milestones')->where('id', $rowId)->update(['audit_seq' => $entry->seq]);
            }

            return true;
        });
    }

    /**
     * The milestones already held by these places, for these ids: "place|key" => earned_at.
     * Used by the sweep, one query per batch.
     *
     * @param  list<string>  $jurisdictionIds
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    public function held(array $jurisdictionIds, array $keys): array
    {
        if (! self::ready() || $jurisdictionIds === [] || $keys === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk(array_values(array_unique($jurisdictionIds)), 500) as $ids) {
            $rows = DB::table('place_milestones')->whereIn('jurisdiction_id', $ids)->whereIn('milestone_key', $keys)
                ->get(['jurisdiction_id', 'milestone_key', 'earned_at']);
            foreach ($rows as $r) {
                $out[$r->jurisdiction_id.'|'.$r->milestone_key] = (string) $r->earned_at;
            }
        }

        return $out;
    }

    /**
     * The end of F-ELB-004: the place's first certified public election, and its first
     * legislature when this certification made the legislature active.
     *
     * @return list<string> the milestone ids written
     */
    public function afterCertification(string $electionId): array
    {
        if (! self::ready() || $electionId === '') {
            return [];
        }
        $election = DB::table('elections')->where('id', $electionId)
            ->first(['id', 'jurisdiction_id', 'kind', 'status', 'certified_at', 'legislature_id']);
        if ($election === null || $election->certified_at === null) {
            return [];
        }
        $written = [];
        // A place that already holds both firsts costs one indexed read here.
        $held = $this->held([(string) $election->jurisdiction_id], ['ACH-JUR-005', 'ACH-JUR-006']);
        if (count($held) === 2) {
            return [];
        }
        if (in_array($election->kind, Catalog::PUBLIC_ELECTION_KINDS, true)
            && $this->award((string) $election->jurisdiction_id, 'ACH-JUR-005', $election->certified_at, 'elections', (string) $election->id)) {
            $written[] = 'ACH-JUR-005';
        }
        if ($election->legislature_id !== null) {
            $legislature = DB::table('legislatures')->where('id', $election->legislature_id)
                ->first(['id', 'jurisdiction_id', 'status', 'term_starts_on']);
            if ($legislature !== null && $legislature->status === 'active'
                && $this->award((string) $legislature->jurisdiction_id, 'ACH-JUR-006', $legislature->term_starts_on ?? $election->certified_at, 'legislatures', (string) $legislature->id)) {
                $written[] = 'ACH-JUR-006';
            }
        }

        return $written;
    }

    /**
     * The end of a civic stipend run for one place: its first stipend run. Reads only the
     * place's run records. Returns true when the milestone was written now.
     */
    public function afterStipendRun(string $jurisdictionId): bool
    {
        if (! self::ready() || $jurisdictionId === '' || ! Schema::hasTable('ubi_disbursements')) {
            return false;
        }
        // Held already: one indexed read, and the run records are not read at all.
        if ($this->held([$jurisdictionId], ['ACH-JUR-024']) !== []) {
            return false;
        }
        $first = DB::table('ubi_disbursements')->where('jurisdiction_id', $jurisdictionId)
            ->orderBy('ran_at')->first(['id', 'ran_at']);
        if ($first === null) {
            return false;
        }

        return $this->award($jurisdictionId, 'ACH-JUR-024', $first->ran_at, 'ubi_disbursements', (string) $first->id);
    }

    /**
     * The end of an enacted revenue act: the place's first revenue stream. Returns true when the
     * milestone was written now.
     */
    public function afterRevenueStream(string $jurisdictionId, string $streamId): bool
    {
        if (! self::ready() || $jurisdictionId === '' || $this->held([$jurisdictionId], ['ACH-JUR-025']) !== []) {
            return false;
        }

        return $this->award($jurisdictionId, 'ACH-JUR-025', null, 'revenue_streams', $streamId);
    }

    /**
     * One page of a place's own milestones, newest first.
     *
     * @return array{items: list<array<string, mixed>>, next: ?string}
     */
    public function wall(string $jurisdictionId, int $perPage = 25, ?string $cursor = null): array
    {
        return $this->page('jurisdiction_id', $jurisdictionId, $perPage, $cursor, false);
    }

    /**
     * One page of the milestones of a place's child places, newest first. Reads this table by
     * parent_jurisdiction_id, then the names of the places on this page only.
     *
     * @return array{items: list<array<string, mixed>>, next: ?string}
     */
    public function childWall(string $jurisdictionId, int $perPage = 25, ?string $cursor = null): array
    {
        return $this->page('parent_jurisdiction_id', $jurisdictionId, $perPage, $cursor, true);
    }

    /** @return array{items: list<array<string, mixed>>, next: ?string} */
    private function page(string $column, string $jurisdictionId, int $perPage, ?string $cursor, bool $withPlace): array
    {
        if (! self::ready()) {
            return ['items' => [], 'next' => null];
        }
        $perPage = max(1, min(100, $perPage));
        $q = DB::table('place_milestones')->where($column, $jurisdictionId)
            ->orderByDesc('earned_at')->orderByDesc('id');
        $after = self::decodeCursor($cursor);
        if ($after !== null) {
            [$ts, $id] = $after;
            $q->where(function ($w) use ($ts, $id) {
                $w->where('earned_at', '<', $ts)->orWhere(function ($w2) use ($ts, $id) {
                    $w2->where('earned_at', '=', $ts)->where('id', '<', $id);
                });
            });
        }
        $rows = $q->limit($perPage + 1)->get(['id', 'jurisdiction_id', 'milestone_key', 'earned_at']);
        $more = $rows->count() > $perPage;
        $rows = $rows->take($perPage)->values();

        $places = [];
        if ($withPlace && $rows->isNotEmpty()) {
            $places = DB::table('jurisdictions')->whereIn('id', $rows->pluck('jurisdiction_id')->unique()->values()->all())
                ->get(['id', 'name', 'slug'])->keyBy('id');
        }

        $items = [];
        foreach ($rows as $r) {
            $m = Catalog::MILESTONES[$r->milestone_key] ?? null;
            $item = [
                'id' => $r->milestone_key,
                'name_key' => $m['name'] ?? null,
                'description_key' => $m['description'] ?? null,
                'earned_at' => Carbon::parse($r->earned_at)->toIso8601String(),
            ];
            if ($withPlace) {
                $p = $places[$r->jurisdiction_id] ?? null;
                $item['place'] = ['id' => (string) $r->jurisdiction_id, 'name' => $p->name ?? null, 'slug' => $p->slug ?? null];
            }
            $items[] = $item;
        }

        $next = null;
        if ($more && $rows->isNotEmpty()) {
            $last = $rows->last();
            $next = self::encodeCursor((string) $last->earned_at, (string) $last->id);
        }

        return ['items' => $items, 'next' => $next];
    }

    private function redate(string $rowId, string $jurisdictionId, string $key, CarbonInterface $earned): void
    {
        DB::transaction(function () use ($rowId, $jurisdictionId, $key, $earned) {
            $this->audit->append(
                module: 'milestones',
                event: 'milestone/dated',
                payload: ['milestone' => $key, 'jurisdiction_id' => $jurisdictionId, 'earned_at' => $earned->toIso8601String()],
                ref: null,
                actorId: null,
                jurisdictionId: $jurisdictionId,
            );
            DB::table('place_milestones')->where('id', $rowId)->update(['earned_at' => $earned, 'updated_at' => now()]);
        });
    }

    public static function encodeCursor(string $earnedAt, string $id): string
    {
        return rtrim(strtr(base64_encode(json_encode([$earnedAt, $id])), '+/', '-_'), '=');
    }

    /** @return array{0: string, 1: string}|null */
    public static function decodeCursor(?string $cursor): ?array
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }
        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
        $pair = $raw === false ? null : json_decode($raw, true);
        if (! is_array($pair) || count($pair) !== 2 || ! is_string($pair[0]) || ! is_string($pair[1])) {
            return null;
        }
        if (! Str::isUuid($pair[1])) {
            return null;
        }
        // The cursor comes from the browser. Only a real date is passed to the database, in the
        // same form the writes use, so a strange date string cannot make the query fail.
        try {
            $at = Carbon::parse($pair[0])->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }

        return [$at, $pair[1]];
    }
}
