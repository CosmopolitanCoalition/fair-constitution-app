<?php

namespace App\Services\Legislature;

use App\Models\Vacancy;
use App\Support\QuorumLaw;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-0712 (operator ruling C5): the sizing pass of the Type B seats of ONE
 * legislature. It reads the setting type_b_seats_per_child of the place itself (its own
 * row, never the row of a parent), the direct member places, and the one Type B ladder
 * (TypeBSeatLadder). It writes the Type B seats, the seats per member place, the grouping
 * flag, the total and the quorum of that one legislature. No other legislature is read
 * or written.
 *
 * The pass never removes a serving member. When the new number is below the number of
 * serving Type B members, or an open election carries a Type B race, the pass writes
 * nothing and answers 'waiting' with the reason. At zero the seats end at the next general
 * election of the chamber (PanelSeatsEnd, operator ruling 2026-12-20).
 */
final class TypeBResize
{
    public const SETTING = 'type_b_seats_per_child';

    /** Whether a setting change needs the consent of the constituent places (the second door). */
    public static function needsConstituentDoor(string $key, mixed $value): bool
    {
        if (in_array($key, \App\Services\ConstitutionalValidator::DUAL_DOOR_KEYS, true)) {
            return true;
        }

        return $key === self::SETTING && is_numeric($value) && (float) $value === 0.0;
    }

    /** True when the place's own setting is zero. A zero of a parent does not bind the place. */
    public static function choseZero(string $jurisdictionId): bool
    {
        $own = DB::table('constitutional_settings')->where('jurisdiction_id', $jurisdictionId)->value(self::SETTING);

        return $own !== null && (int) $own === 0;
    }

    /**
     * @return array{status: string, reason?: string, legislature_id?: string, type_b_before?: int, type_b_after?: int, rep_floor?: int, needs_districting?: bool, total_seats?: int}
     */
    public function resizeForJurisdiction(string $jurisdictionId): array
    {
        $legislatureId = DB::table('legislatures')
            ->where('jurisdiction_id', $jurisdictionId)
            ->whereNull('deleted_at')
            ->where('status', '!=', 'dissolved')
            ->orderByDesc('created_at')
            ->value('id');

        if ($legislatureId === null) {
            return ['status' => 'none', 'reason' => 'no_legislature'];
        }

        return $this->resize((string) $legislatureId);
    }

    /**
     * @return array{status: string, reason?: string, legislature_id?: string, type_b_before?: int, type_b_after?: int, rep_floor?: int, needs_districting?: bool, total_seats?: int}
     */
    public function resize(string $legislatureId): array
    {
        return DB::transaction(function () use ($legislatureId) {
            $leg = DB::table('legislatures')->where('id', $legislatureId)->whereNull('deleted_at')->lockForUpdate()->first();

            if ($leg === null) {
                return ['status' => 'none', 'reason' => 'no_legislature'];
            }

            $own = DB::table('constitutional_settings')
                ->where('jurisdiction_id', $leg->jurisdiction_id)
                ->value(self::SETTING);
            $startingRep = $own === null ? 5 : (int) $own;

            $populations = DB::table('jurisdictions')
                ->where('parent_id', $leg->jurisdiction_id)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->pluck('population')
                ->map(fn ($p) => max(0, (int) $p))
                ->all();

            $typeA = (int) ($leg->type_a_seats ?? 0);
            $ladder = TypeBSeatLadder::apportion($typeA, $populations, $startingRep, (int) array_sum($populations));

            $old = (int) ($leg->type_b_seats ?? 0);
            $new = (int) $ladder['seats'];
            $base = ['legislature_id' => (string) $leg->id, 'type_b_before' => $old, 'type_b_after' => $new,
                'rep_floor' => (int) $ladder['rep_floor'], 'needs_districting' => (bool) $ladder['needs_districting']];

            $serving = Schema::hasTable('legislature_members')
                ? DB::table('legislature_members')
                    ->where('legislature_id', $leg->id)
                    ->where('seat_type', 'b')
                    ->whereIn('status', ['elected', 'seated'])
                    ->whereNull('deleted_at')
                    ->count()
                : 0;

            if ($serving > $new) {
                return $base + ['status' => 'waiting', 'reason' => 'serving_members', 'type_b_after' => $old];
            }

            if ($new < $old && $this->openTypeBRace((string) $leg->id)) {
                return $base + ['status' => 'waiting', 'reason' => 'open_race', 'type_b_after' => $old];
            }

            $total = $typeA + $new;
            $update = ['type_b_seats' => $new, 'updated_at' => now()];
            foreach (['total_seats' => $total, 'quorum_required' => QuorumLaw::required($total),
                'type_b_rep_floor' => (int) $ladder['rep_floor'], 'type_b_needs_districting' => (bool) $ladder['needs_districting']] as $column => $value) {
                if (Schema::hasColumn('legislatures', $column)) {
                    $update[$column] = $value;
                }
            }
            DB::table('legislatures')->where('id', $leg->id)->update($update);

            return $base + ['status' => 'sized', 'total_seats' => $total];
        });
    }

    /**
     * An election of this legislature that is not closed and holds a Type B race. A special
     * election for a seat that ended fills no seat, so it does not count.
     */
    private function openTypeBRace(string $legislatureId): bool
    {
        if (! Schema::hasTable('elections') || ! Schema::hasTable('election_races')) {
            return false;
        }

        return DB::table('election_races as r')
            ->join('elections as e', 'e.id', '=', 'r.election_id')
            ->where('e.legislature_id', $legislatureId)
            ->whereNotIn('e.status', ['certified', 'audit_rerun', 'final', 'cancelled'])
            ->where('r.seat_kind', 'type_b')
            ->whereNull('r.deleted_at')
            ->whereNull('e.deleted_at')
            ->when(Schema::hasTable('vacancies') && Schema::hasColumn('elections', 'vacancy_id'), fn ($q) => $q->whereNotExists(fn ($w) => $w
                ->from('vacancies as v')->whereColumn('v.id', 'e.vacancy_id')->where('v.status', Vacancy::STATUS_SEAT_ENDED)))
            ->exists();
    }
}
