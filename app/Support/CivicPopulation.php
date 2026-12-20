<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * THE population denominator for every population-pegged threshold
 * (petition CLK-17, referendum majority/supermajority, Phase F union /
 * border votes) — flagged decision, PHASE_C_DESIGN_votes_laws §A C-8:
 *
 *   civic population = count of ACTIVE residency_confirmations rows for
 *   the jurisdiction — never WorldPop `jurisdictions.population`.
 *
 * Precedents: owner ruling #15 (activation pegs PLAYER population);
 * the union-formation contract ("denominator = whole population, never
 * just voters" — the whole CIVIC population is the largest knowable
 * electorate); peg-quorum parallelism (denominator = all who COULD vote;
 * absent = no). Real population stays provenance data. Pinned by
 * ReferendumShieldTest / the petition threshold math.
 *
 * W-0494: every count here passes through CommunityMode::people(). A node that runs a
 * real community counts real people only. A node that runs the simulation counts everyone.
 */
final class CivicPopulation
{
    private function __construct() {}

    /**
     * The same count for a PAGE that only shows it (a threshold preview, a progress bar).
     * An exact count over a large place reads millions of rows (108 million residency
     * rows on the demo, minutes on a spinning disk), so a page reads a cached figure:
     * fresh for 10 minutes, then served stale for a day while one refresh runs after the
     * response. A decision (a vote threshold, a petition snapshot, an activation) calls
     * of() and always counts exactly.
     */
    public static function forDisplay(string $jurisdictionId): int
    {
        // A real community counts real people only (W-0494). The maintained counter holds
        // everyone. The two numbers differ only on a box that holds simulated people, so only
        // such a box reads its own cached count. A real community with no simulated person
        // (every live box since W-1023) reads the maintained counter, as a page must.
        if (CommunityMode::realOnly() && self::holdsSimulatedPeople()) {
            return (int) \Illuminate\Support\Facades\Cache::flexible(
                'civic_population.real.'.$jurisdictionId,
                [600, 86400],
                fn () => self::of($jurisdictionId),
            );
        }

        // The maintained counter (residents:recount) answers with one primary-key read.
        // Before its first run, or for a place it has not seen, the cached exact count answers.
        try {
            $counted = DB::table('jurisdiction_resident_counts')
                ->where('jurisdiction_id', $jurisdictionId)
                ->value('active_residents');
            if ($counted !== null) {
                return (int) $counted;
            }
        } catch (\Throwable) {
            // The table is not there yet (migration pending): fall through to the count.
        }

        return (int) \Illuminate\Support\Facades\Cache::flexible(
            'civic_population.'.$jurisdictionId,
            [600, 86400],
            fn () => self::of($jurisdictionId),
        );
    }

    /**
     * This box holds one simulated person or more (an account whose address ends in .invalid,
     * not removed). One bounded read that stops at the first such account; the answer is kept
     * for 10 minutes. A read that fails answers no: a box whose people table cannot be read
     * shows the maintained counter, never a count over every row.
     */
    private static function holdsSimulatedPeople(): bool
    {
        try {
            return (bool) \Illuminate\Support\Facades\Cache::remember('civic_population.holds_simulated', 600,
                fn () => DB::table('users')->whereRaw("email LIKE '%.invalid'")->whereNull('deleted_at')->exists());
        } catch (\Throwable) {
            return false;
        }
    }

    public static function of(string $jurisdictionId): int
    {
        return (int) CommunityMode::people(DB::table('residency_confirmations'))
            ->where('jurisdiction_id', $jurisdictionId)
            ->where('is_active', true)
            ->count();
    }

    /**
     * Population of an AFFECTED AREA (Phase F border settlement, Art. V §2): the
     * count of DISTINCT active residents associated with the affected
     * sub-jurisdictions ONLY — never the whole of either bordering jurisdiction.
     * Each resident is counted once even when associated with several of them.
     *
     * @param  list<string>  $affectedJurisdictionIds
     */
    public static function forArea(array $affectedJurisdictionIds): int
    {
        if ($affectedJurisdictionIds === []) {
            return 0;
        }

        return (int) CommunityMode::people(DB::table('residency_confirmations'))
            ->whereIn('jurisdiction_id', $affectedJurisdictionIds)
            ->where('is_active', true)
            ->distinct()
            ->count('user_id');
    }
}
