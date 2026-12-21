<?php

namespace App\Services\Organizations;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1100: members joined, left and present, for each month and each level of an organization.
 *
 * A join and a leave are counted at the moment they happen, in one row for the organization, the
 * month and the level (org_member_months). The report reads those rows by their index
 * (organization, month, level): it never reads the memberships of the organization one by one.
 * "Present" at the end of a month is the number of active members today (one count by the index
 * of active memberships of the organization) minus what was joined and plus what was left after
 * that month. A membership that began before this table existed is in "present" and in no
 * "joined" month.
 */
class OrgMemberReport
{
    /** The most months one report shows. */
    public const MAX_MONTHS = 36;

    public const NO_LEVEL = 'none';

    private static bool $ready = false;

    /** True when the box holds the table. Only a true answer is kept. */
    public function ready(): bool
    {
        if (self::$ready && ! app()->runningUnitTests()) {
            return true;
        }

        return self::$ready = Schema::hasTable('org_member_months');
    }

    public function joined(string $orgId, ?string $levelId, ?Carbon $at = null): void
    {
        $this->count($orgId, $levelId, 'joined', $at);
    }

    public function left(string $orgId, ?string $levelId, ?Carbon $at = null): void
    {
        $this->count($orgId, $levelId, 'left', $at);
    }

    /**
     * A member moved from one level to another. The two levels count it (out of the first, into the
     * second); the line of the whole organization does not: the person did not join or leave it.
     */
    public function moved(string $orgId, ?string $from, ?string $to, ?Carbon $at = null): void
    {
        if ((string) $from === (string) $to) {
            return;
        }
        $this->count($orgId, $from, 'moved_out', $at);
        $this->count($orgId, $to, 'moved_in', $at);
    }

    /**
     * The report of the last months, newest first.
     *
     * @return array{months: list<array{month: string, joined: int, left: int, present: int, levels: list<array{level: string, joined: int, left: int, present: int}>}>, levels: array<string, string>}
     */
    public function report(string $orgId, int $months = 12, ?Carbon $now = null): array
    {
        if (! $this->ready() || ! Str::isUuid($orgId)) {
            return ['months' => [], 'levels' => []];
        }
        $months = max(1, min(self::MAX_MONTHS, $months));
        $now = ($now ?? now())->copy()->utc();
        $keys = [];
        for ($i = 0; $i < $months; $i++) {
            $keys[] = $now->copy()->startOfMonth()->subMonthsNoOverflow($i)->format('Y-m');
        }
        // One read by the index (organization, month, level), bounded by months x levels.
        $rows = DB::table('org_member_months')->where('organization_id', $orgId)->whereIn('month', $keys)
            ->limit($months * (OrgMemberLevels::MAX_LEVELS + 1))->get(['month', 'level_key', 'joined', 'ended', 'moved_in', 'moved_out']);
        $by = [];
        foreach ($rows as $r) {
            $by[(string) $r->month][(string) $r->level_key] = [(int) $r->joined, (int) $r->ended, (int) $r->moved_in, (int) $r->moved_out];
        }
        // Present today for each level: one count by the index of the active memberships of the organization.
        $present = [];
        $hasLevel = Schema::hasColumn('org_memberships', 'level_id');
        $q = DB::table('org_memberships')->where('organization_id', $orgId)->where('status', 'active')->whereNull('deleted_at');
        foreach ($hasLevel ? $q->groupBy('level_id')->get(['level_id', DB::raw('count(*) as n')]) : [(object) ['level_id' => null, 'n' => $q->count()]] as $r) {
            $present[$r->level_id === null ? self::NO_LEVEL : (string) $r->level_id] = (int) $r->n;
        }
        $names = [self::NO_LEVEL => ''];
        foreach (app(OrgMemberLevels::class)->levels($orgId) as $l) {
            $names[$l['id']] = $l['name'];
        }
        $levelKeys = array_values(array_unique(array_merge(array_keys($names), array_keys($present), ...array_map('array_keys', array_values($by)) ?: [[]])));
        $out = [];
        foreach ($keys as $month) {
            $line = ['month' => $month, 'joined' => 0, 'left' => 0, 'present' => 0, 'levels' => []];
            foreach ($levelKeys as $k) {
                [$ownJoined, $ownLeft, $in, $outOf] = $by[$month][$k] ?? [0, 0, 0, 0];
                [$j, $l] = [$ownJoined + $in, $ownLeft + $outOf];
                $p = max(0, $present[$k] ?? 0);
                if ($j !== 0 || $l !== 0 || $p !== 0 || ($k !== self::NO_LEVEL && isset($names[$k]))) {
                    $line['levels'][] = ['level' => $k, 'joined' => $j, 'left' => $l, 'present' => $p];
                }
                $line['joined'] += $ownJoined;
                $line['left'] += $ownLeft;
                $line['present'] += $p;
                // The end of the month before: take back what this month added and removed.
                $present[$k] = ($present[$k] ?? 0) - $j + $l;
            }
            $out[] = $line;
        }

        return ['months' => $out, 'levels' => $names];
    }

    private function count(string $orgId, ?string $levelId, string $column, ?Carbon $at): void
    {
        if (! $this->ready() || ! Str::isUuid($orgId)) {
            return;
        }
        $month = ($at ?? now())->copy()->utc()->format('Y-m');
        $key = $levelId !== null && Str::isUuid($levelId) ? strtolower($levelId) : self::NO_LEVEL;
        $where = ['organization_id' => $orgId, 'month' => $month, 'level_key' => $key];
        // The row is made when it is not there (two people who join in the same moment make it once), then counted up.
        DB::table('org_member_months')->insertOrIgnore($where + ['id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('org_member_months')->where($where)->increment($column === 'left' ? 'ended' : $column, 1, ['updated_at' => now()]);
    }
}
