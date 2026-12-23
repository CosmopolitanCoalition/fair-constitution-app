<?php

namespace App\Domain\Forms\Support;

use App\Models\ElectionRace;
use Illuminate\Support\Facades\DB;

/**
 * Race-footprint resolution shared by F-ELB-002 (candidate validation
 * binds race_id), F-IND-007 (ballot electorate check) and F-IND-011
 * (office-in-association-chain check).
 *
 * A race's footprint (design §A B-4):
 *  - district race  → the district's member jurisdictions
 *                     (legislature_district_jurisdictions rows)
 *  - Type B clump   → the panel's member jurisdictions
 *                     (legislature_type_b_panel_jurisdictions rows) — the union
 *                     of the clumped constituents (operator ruling 2026-07-29,
 *                     one at-large race per clump)
 *  - at-large race  → the race's own jurisdiction_id (a per-child Type B race's
 *                     child, or the legislature's jurisdiction for a plain
 *                     at-large race)
 *
 * A user is "inside the footprint" when they hold an ACTIVE
 * residency_confirmations row on any footprint jurisdiction. Because the
 * F-IND-006 verification sweep writes one confirmation per enclosing
 * jurisdiction (declared boundary at depth 0 → every ancestor), a resident
 * of any jurisdiction nested inside a footprint member necessarily holds a
 * confirmation row on the member itself — no recursive descent needed.
 */
class RaceFootprint
{
    /**
     * The best race binding for a user across an election's races:
     * matched by the user's DEEPEST active confirmation (lowest depth =
     * most specific), district races preferred over at-large on ties
     * (design §A B-5). Returns null when no race footprint contains an
     * active association of the user.
     *
     * @return object{race_id: string, district_id: string|null, jurisdiction_id: string, depth: int|null}|null
     */
    public static function bestRaceForUser(string $userId, string $electionId, ?string $onlyRaceId = null): ?object
    {
        $bindings = [$userId, $electionId];
        $raceFilter = '';

        if ($onlyRaceId !== null) {
            $raceFilter = __('AND er.id = ?');
            $bindings[] = $onlyRaceId;
        }

        return DB::selectOne(
            "SELECT er.id AS race_id,
                    er.district_id,
                    rc.jurisdiction_id,
                    rc.depth
             FROM election_races er
             LEFT JOIN legislature_district_jurisdictions ldj
                    ON ldj.district_id = er.district_id
             LEFT JOIN legislature_type_b_panel_jurisdictions ltbpj
                    ON ltbpj.panel_id = er.type_b_panel_id
             JOIN residency_confirmations rc
                    ON rc.user_id = ?
                   AND rc.is_active = true
                   AND rc.jurisdiction_id = COALESCE(ldj.jurisdiction_id, ltbpj.jurisdiction_id, er.jurisdiction_id)
             WHERE er.election_id = ?
               AND er.deleted_at IS NULL
               {$raceFilter}
             ORDER BY rc.depth ASC NULLS LAST, (er.district_id IS NULL) ASC
             LIMIT 1",
            $bindings
        );
    }

    /**
     * Whether the user holds an ACTIVE association with one jurisdiction.
     * The verification sweep writes one row per enclosing jurisdiction, so
     * a resident of any place inside the jurisdiction holds a row on the
     * jurisdiction itself. A question-scoped ballot (F-IND-008, the
     * referendum vote) reads its electorate here: the same rows an at-large
     * race reads (operator ruling 2026-12-19, `referendum-residency-level`:
     * "you can vote in any referendum to which you are part of that chain").
     */
    public static function userAssociatedWith(string $userId, string $jurisdictionId): bool
    {
        return self::associationsOf($userId)
            ->where('jurisdiction_id', $jurisdictionId)
            ->exists();
    }

    /**
     * The jurisdiction ids of the user's active associations, as a
     * sub-select: the user's home and every place that encloses it.
     */
    public static function associationsOf(string $userId): \Illuminate\Database\Query\Builder
    {
        return DB::table('residency_confirmations')
            ->select('jurisdiction_id')
            ->where('user_id', $userId)
            ->where('is_active', true);
    }

    /** A race of residents (a public office). A board race of an organization is a race of owners or of workers. */
    public static function isResidentsRace(ElectionRace $race): bool
    {
        return ($race->electorate_type ?? ElectionRace::ELECTORATE_RESIDENTS) === ElectionRace::ELECTORATE_RESIDENTS;
    }

    /**
     * Whether the user takes part in ONE race: nominate, approve, vote. A race of residents reads
     * the Art. I footprint. A board race of an organization reads the class of the race (owners or
     * workers) and no residency of any kind (operator ruling 2026-12-19, rubric
     * org-race-needs-residency). One owner for the approval and the ballot gates.
     */
    public static function userTakesPart(string $userId, ElectionRace $race): bool
    {
        return self::isResidentsRace($race)
            ? self::userInFootprint($userId, $race)
            : app(\App\Services\Organizations\OrgElectorateService::class)->isEligible($userId, $race);
    }

    /** Whether the user holds an active association inside ONE race's footprint. */
    public static function userInFootprint(string $userId, ElectionRace $race): bool
    {
        return self::bestRaceForUser($userId, (string) $race->election_id, (string) $race->id) !== null;
    }
}
