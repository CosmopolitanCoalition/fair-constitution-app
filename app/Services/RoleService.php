<?php

namespace App\Services;

use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * WI-5 — real role derivation (replaces WI-2's StubRoleResolver via the
 * ConstitutionProvider binding). WI-B4 adds the Phase B election roles.
 *
 * Roles are DERIVED, never stored (Art. I): each code is a pure function
 * of authoritative facts, recomputed on demand. No grants table exists to
 * drift out of sync with the facts.
 *
 *   R-01 Individual    — authenticated account exists
 *   R-02 Verified      — any residency claim in status 'active'
 *   R-03 Associated    — any active residency confirmation (association row)
 *   R-04 Voter         — IDENTICAL to R-03 (Art. I — see derive())
 *   R-06 Candidate     — a STANDING candidacy (registered..finalist) in an
 *                        election that is still open (not final/cancelled)
 *   R-07 Endorsed      — R-06 + at least one active ORGANIZATION
 *                        endorsement on a standing candidacy
 *   R-08 Board member  — a SEATED election_board_members row on an ACTIVE
 *                        board; or the operator while an active BOOTSTRAP
 *                        board exists (the system-as-board posture — the
 *                        operator drives the synthetic board in dev)
 *   R-09 Legislator    — a current legislature_members row
 *                        (status elected|seated)
 *   R-10 Speaker       — legislatures.speaker_id points at the user's
 *                        CURRENT member row (Phase C; authoritative fact =
 *                        the legislature pointer, never is_speaker)
 *   R-11 Committee mbr — a live committee_seats row (status seated,
 *                        vacated_at NULL) on a non-dissolved committee,
 *                        member current (Phase C)
 *   R-12 Cmte chair    — committees.chair_member_id → current member row
 *                        (Phase C; R-12 ⇒ R-11 by construction — chair
 *                        candidates are committee members)
 *   R-13 Alt chair     — committees.alternate_member_id → same (acts when
 *                        the chair is absent — handler-checked)
 *   R-14 Delegated exec — seated executive_members principal, selection
 *                        'delegated_proportional', executive 'delegated'
 *                        (Phase D, Art. III §1–2)
 *   R-15 Exec cmte mbr — seated principal, executive type 'committee',
 *                        status 'elected' (Phase D, Art. III §2)
 *   R-16 Individual exec — seated principal, type 'individual', status
 *                        'elected' (Phase D, Art. III §3)
 *   R-17 Exec advisor  — seated executive_members row role 'advisor'
 *                        (ranks 1–4, Phase D, Art. III §3)
 *   R-21 Advocate      — a `registered` advocates row (Art. IV §4 · F-IND-015;
 *                        the bar — the cases agent's F-ADV-* gate)
 *   R-22 Juror         — an active jury summons (a jury_members row in an
 *                        active screening status on a non-discharged jury;
 *                        the juror-view surface, read-only)
 *   R-18 Dept governor — a SEATED board_seats row on a DEPARTMENT board —
 *                        governor AND worker_elected classes both
 *                        (worker-elected department members ARE governors
 *                        per Art. III §6 and need F-BOG capability;
 *                        flagged registry tension with R-27's org framing)
 *   R-23 Org agent     — organizations.agent_user_id points at the user on
 *                        an active org (the minimal Phase B substrate
 *                        gating F-ORG-002; full org module is Phase D)
 *   R-24 Org member    — any org_memberships row status 'active' (Phase D),
 *                        or an open stake the person holds in an organization:
 *                        holding shares is membership (operator ruling
 *                        2026-12-19, rubric shareholder-board-race)
 *   R-25 Worker        — any org_workers row status 'active' (Phase D)
 *   R-26 Owner board   — a SEATED board_seats row seat_class
 *                        'owner_elected' (Phase D)
 *   R-27 Worker board  — a SEATED board_seats row seat_class
 *                        'worker_elected' (Phase D)
 *   R-28 Board chair   — a SEATED seat with is_chair=true — any class:
 *                        the joint chair can be governor/owner/worker
 *                        (Phase D, Art. III §6)
 *   R-29 Admin staff   — a SEATED appointment (appointable_type
 *                        'admin_offices') on a non-dissolved office with
 *                        an active civil-appointment term (Phase C)
 *   R-30 Civil officer — a SEATED appointment (appointable_type
 *                        'departments') with an active 'civil_officer'
 *                        civil-appointment term (Phase D thin slice —
 *                        department staff via the C.2 consent pipeline)
 *   R-31 Org delegate  — an active org_staff_grants row on a non-dissolved
 *                        organization (IO-5, F-ORG-011). Scoped staff
 *                        delegation: the person may act on the granted task
 *                        bucket for that one organization. It confers NO
 *                        constitutional office — R-31 never appears in an
 *                        office form's roles or an office surface — and never
 *                        the agency, grant/revoke, ownership, board,
 *                        conversion, dissolution or IP-dedication acts.
 *
 * Guests carry no roles here; the Inertia layer maps "no user" to the
 * mockups' R-00 visitor code for display. The shared-prop exposure
 * (HandleInertiaRequests → auth.roles) flows through rolesFor(), so the
 * sidebar gates pick the new codes up automatically.
 *
 * Request-cached: bound as a container singleton, so within one request
 * (or one queued job) the fact queries run at most once per user. Writers
 * that change the facts (ResidencyService; the Phase B candidacy/
 * endorsement handlers) call flushUser() so a long-running worker never
 * serves a stale derivation.
 */
class RoleService implements ResolvesRoles
{
    /** ESM-06 statuses that count as a standing candidacy (R-06 source). */
    public const STANDING_CANDIDACY_STATUSES = ['registered', 'validated', 'in_pool', 'finalist'];

    /** ESM-03 statuses in which a candidacy's election is no longer open. */
    public const CLOSED_ELECTION_STATUSES = ['final', 'cancelled'];

    /** @var array<string, list<string>> per-user derivation cache */
    private array $cache = [];

    public function rolesFor(?User $user): array
    {
        if ($user === null) {
            return []; // system actor — bypasses role gates at the engine
        }

        $id = (string) $user->getKey();

        return $this->cache[$id] ??= self::derive(
            true,
            $this->hasActiveClaim($id),
            $this->hasActiveAssociation($id),
            $this->hasStandingCandidacy($id),
            $this->hasOrgEndorsedCandidacy($id),
            $this->hasActiveBoardSeat($user),
            $this->hasCurrentLegislatureSeat($id),
            $this->hasOrgAgency($id),
            $this->isSpeaker($id),
            $this->hasCommitteeSeat($id),
            $this->isCommitteeChair($id),
            $this->isAlternateChair($id),
            $this->hasAdminAppointment($id),
            $this->hasOrgMembership($id),
            $this->hasWorkerRegistration($id),
            $this->hasGovernanceBoardSeat($id, 'owner_elected'),
            $this->hasGovernanceBoardSeat($id, 'worker_elected'),
            $this->isGovernanceBoardChair($id),
            $this->hasExecutiveSeat($id, 'delegated_proportional', null, 'delegated'),
            $this->hasExecutiveSeat($id, null, 'committee', 'elected'),
            $this->hasExecutiveSeat($id, null, 'individual', 'elected'),
            $this->hasExecutiveAdvisorSeat($id),
            $this->hasDepartmentBoardSeat($id),
            $this->hasCivilOfficerTerm($id),
            $this->hasJudicialSeat($id, 'appointed'),
            $this->hasJudicialSeat($id, 'elected'),
            $this->hasRegisteredAdvocacy($id),
            $this->hasActiveJurySummons($id),
            $this->hasOrgDelegation($id),
        );
    }

    /**
     * Work row W-0856: every role id the derivation can give, in order (R-01 to R-31). Read from
     * derive() itself with every fact true, so it never drifts from it. The flow linter checks a
     * flow's audience and offer roles against this list (Flows\FlowValidator).
     *
     * @return list<string>
     */
    public static function derivableRoles(): array
    {
        static $roles = null;
        if ($roles === null) {
            $n = (new \ReflectionMethod(self::class, 'derive'))->getNumberOfParameters();
            $roles = array_values(array_unique(self::derive(...array_fill(0, $n, true))));
        }

        return $roles;
    }

    /**
     * The pure derivation function — kept static and DB-free so the
     * constitutional test suite can pin it exhaustively
     * (tests/Constitutional/RightsAutomaticTest.php).
     *
     * CONSTITUTIONAL PIN — Art. I: R-04 (Voter: voting AND candidacy) is
     * derived as R-04 ⇔ R-03 (Associated). Jurisdictional association is
     * the ONLY gate on voting and candidacy; no additional condition may
     * ever appear between the two. Any edit that lets R-03 and R-04
     * diverge is a constitutional violation and will fail the pinned test.
     *
     * Phase B facts (WI-B4): R-06 derives from the candidacy row alone —
     * the right to STAND was exercised at registration; a later
     * association change is the board's matter (F-ELB-002), never a silent
     * role revocation. R-07 requires R-06 (an endorsement of a dead
     * candidacy derives nothing). R-08/R-09 derive independently from the
     * seat rows.
     *
     * @return list<string>
     */
    public static function derive(
        bool $authenticated,
        bool $hasActiveClaim,
        bool $hasActiveAssociation,
        bool $hasStandingCandidacy = false,
        bool $hasOrgEndorsedCandidacy = false,
        bool $hasBoardSeat = false,
        bool $hasLegislatureSeat = false,
        bool $hasOrgAgency = false,
        bool $isSpeaker = false,
        bool $hasCommitteeSeat = false,
        bool $isCommitteeChair = false,
        bool $isAlternateChair = false,
        bool $hasAdminAppointment = false,
        bool $hasOrgMembership = false,
        bool $hasWorkerRegistration = false,
        bool $hasOwnerBoardSeat = false,
        bool $hasWorkerBoardSeat = false,
        bool $isGovernanceBoardChair = false,
        bool $hasDelegatedExecSeat = false,
        bool $hasElectedCommitteeExecSeat = false,
        bool $hasElectedIndividualExecSeat = false,
        bool $hasExecAdvisorSeat = false,
        bool $hasDepartmentBoardSeat = false,
        bool $hasCivilOfficerTerm = false,
        bool $hasAppointedJudicialSeat = false,
        bool $hasElectedJudicialSeat = false,
        bool $hasRegisteredAdvocacy = false,
        bool $hasActiveJurySummons = false,
        bool $hasOrgDelegation = false,
    ): array {
        if (! $authenticated) {
            return [];
        }

        $roles = ['R-01'];

        if ($hasActiveClaim) {
            $roles[] = 'R-02';
        }

        if ($hasActiveAssociation) {
            $roles[] = 'R-03';
            $roles[] = 'R-04'; // R-04 ⇔ R-03, Art. I — never add a condition here
            // R-05 Petitioner (Phase C, votes_laws §E): derives from R-03 +
            // the act of creating — petitioning is part of the same
            // association-only rights surface (Art. I · Art. II §6). Never
            // add a condition here either.
            $roles[] = 'R-05';
        }

        if ($hasStandingCandidacy) {
            $roles[] = 'R-06';

            if ($hasOrgEndorsedCandidacy) {
                $roles[] = 'R-07'; // R-07 ⇒ R-06 by construction
            }
        }

        if ($hasBoardSeat) {
            $roles[] = 'R-08';
        }

        if ($hasLegislatureSeat) {
            $roles[] = 'R-09';

            // Chamber offices presuppose a current seat (Phase C): the
            // facts below all derive THROUGH a current member row, so a
            // vacated/removed member loses R-10..R-13 atomically with R-09.
            if ($isSpeaker) {
                $roles[] = 'R-10';
            }

            if ($hasCommitteeSeat || $isCommitteeChair) {
                $roles[] = 'R-11'; // R-12 ⇒ R-11 by construction
            }

            if ($isCommitteeChair) {
                $roles[] = 'R-12';
            }

            if ($isAlternateChair) {
                $roles[] = 'R-13';
            }
        }

        // Phase D executive facts (Art. III — derived from the seat rows).
        if ($hasDelegatedExecSeat) {
            $roles[] = 'R-14';
        }

        if ($hasElectedCommitteeExecSeat) {
            $roles[] = 'R-15';
        }

        if ($hasElectedIndividualExecSeat) {
            $roles[] = 'R-16';
        }

        if ($hasExecAdvisorSeat) {
            $roles[] = 'R-17';
        }

        // R-18 covers BOTH classes on a department board — worker-elected
        // department members ARE governors per Art. III §6 and need the
        // F-BOG filing capability (flagged registry tension with R-27).
        if ($hasDepartmentBoardSeat) {
            $roles[] = 'R-18';
        }

        // Phase E judiciary facts (Art. IV — derived from the seat rows;
        // both grant the F-JDG-* filing capability the cases agent consumes).
        if ($hasAppointedJudicialSeat) {
            $roles[] = 'R-19'; // appointed judge (judiciary type 'appointed')
        }

        if ($hasElectedJudicialSeat) {
            $roles[] = 'R-20'; // elected judge (judiciary type 'elected')
        }

        // R-21 Advocate — a registered advocates row (Art. IV §4; the cases
        // agent's F-ADV-* / F-IND-017-advocate gate). R-22 Juror — an active
        // jury summons (the juror-view surface; read-only, jurors file nothing).
        if ($hasRegisteredAdvocacy) {
            $roles[] = 'R-21';
        }

        if ($hasActiveJurySummons) {
            $roles[] = 'R-22';
        }

        if ($hasOrgAgency) {
            $roles[] = 'R-23';
        }

        // Phase D org facts (derived, never stored — same discipline).
        if ($hasOrgMembership) {
            $roles[] = 'R-24';
        }

        if ($hasWorkerRegistration) {
            $roles[] = 'R-25';
        }

        if ($hasOwnerBoardSeat) {
            $roles[] = 'R-26';
        }

        if ($hasWorkerBoardSeat) {
            $roles[] = 'R-27';
        }

        // R-28 derives from ANY seated chair seat (governor/owner/worker —
        // the joint chair is classless, Art. III §6).
        if ($isGovernanceBoardChair) {
            $roles[] = 'R-28';
        }

        if ($hasAdminAppointment) {
            $roles[] = 'R-29';
        }

        if ($hasCivilOfficerTerm) {
            $roles[] = 'R-30';
        }

        // R-31 (org delegate, IO-5) — scoped staff delegation from an active
        // org_staff_grants row. Appended at the TAIL, like the E-CASES facts,
        // so the association→rights chain (R-03 ⇔ R-04) is untouched and it
        // confers no office.
        if ($hasOrgDelegation) {
            $roles[] = 'R-31';
        }

        return $roles;
    }

    /**
     * Association chips for shared props / the Civic pages: one entry per
     * active confirmation, root-first (Earth → … → declared boundary).
     *
     * @return list<array{id: string, name: string, slug: string|null, adm_level: int, depth: int|null, confirmed_at: string|null}>
     */
    public function associationsFor(User $user): array
    {
        return DB::table('residency_confirmations as rc')
            ->join('jurisdictions as j', 'j.id', '=', 'rc.jurisdiction_id')
            ->where('rc.user_id', (string) $user->getKey())
            ->where('rc.is_active', true)
            ->whereNull('j.deleted_at')
            ->orderBy('j.adm_level')
            ->orderBy('j.name')
            ->get(['j.id', 'j.name', 'j.slug', 'j.adm_level', 'rc.depth', 'rc.confirmed_at'])
            ->map(fn ($row) => [
                'id' => (string) $row->id,
                'name' => $row->name,
                'slug' => $row->slug,
                'adm_level' => (int) $row->adm_level,
                'depth' => $row->depth !== null ? (int) $row->depth : null,
                'confirmed_at' => $row->confirmed_at,
            ])
            ->all();
    }

    /** Drop the cached derivation for one user (called by fact writers). */
    public function flushUser(string $userId): void
    {
        unset($this->cache[$userId]);
    }

    /** Drop the whole cache (tests, long-lived workers between jobs). */
    public function flush(): void
    {
        $this->cache = [];
    }

    // -------------------------------------------------------------------------
    // Fact queries
    // -------------------------------------------------------------------------

    private function hasActiveClaim(string $userId): bool
    {
        return DB::table('residency_claims')
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->exists();
    }

    private function hasActiveAssociation(string $userId): bool
    {
        return DB::table('residency_confirmations')
            ->where('user_id', $userId)
            ->where('is_active', true)
            ->exists();
    }

    /** R-06: a standing candidacy in an election that is still open. */
    private function hasStandingCandidacy(string $userId): bool
    {
        return DB::table('candidacies as c')
            ->join('elections as e', 'e.id', '=', 'c.election_id')
            ->where('c.user_id', $userId)
            ->whereIn('c.status', self::STANDING_CANDIDACY_STATUSES)
            ->whereNull('c.deleted_at')
            ->whereNotIn('e.status', self::CLOSED_ELECTION_STATUSES)
            ->whereNull('e.deleted_at')
            ->exists();
    }

    /** R-07: a standing candidacy holding an active org endorsement. */
    private function hasOrgEndorsedCandidacy(string $userId): bool
    {
        return DB::table('candidacies as c')
            ->join('endorsements as en', 'en.candidate_id', '=', 'c.id')
            ->where('c.user_id', $userId)
            ->whereIn('c.status', self::STANDING_CANDIDACY_STATUSES)
            ->whereNull('c.deleted_at')
            ->where('en.endorser_type', 'organization')
            ->where('en.is_active', true)
            ->whereNull('en.withdrawn_at')
            ->exists();
    }

    /**
     * R-08: a seated row on an active board — or the operator while an
     * active BOOTSTRAP board exists (its synthetic member row has user_id
     * NULL, so the operator is the human hand that drives it; design §C).
     */
    private function hasActiveBoardSeat(User $user): bool
    {
        $seated = DB::table('election_board_members as m')
            ->join('election_boards as b', 'b.id', '=', 'm.election_board_id')
            ->where('m.user_id', (string) $user->getKey())
            ->where('m.status', 'seated')
            ->whereNull('m.deleted_at')
            ->where('b.status', 'active')
            ->whereNull('b.deleted_at')
            ->exists();

        if ($seated) {
            return true;
        }

        return (bool) $user->is_operator && DB::table('election_boards')
            ->where('is_bootstrap', true)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->exists();
    }

    /** R-09: a current legislature seat (status elected|seated). */
    private function hasCurrentLegislatureSeat(string $userId): bool
    {
        return DB::table('legislature_members')
            ->where('user_id', $userId)
            ->whereIn('status', ['elected', 'seated'])
            ->whereNull('deleted_at')
            ->exists();
    }

    /**
     * R-23: agent of an active organization (minimal Phase B substrate).
     * Public so a gate that needs this one fact (the video manager) asks for
     * it with one query, without deriving every role.
     */
    public function hasOrgAgency(string $userId): bool
    {
        return DB::table('organizations')
            ->where('agent_user_id', $userId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();
    }

    /** R-31: an active staff-delegation grant on a non-dissolved org (IO-5). */
    private function hasOrgDelegation(string $userId): bool
    {
        return DB::table('org_staff_grants as g')
            ->join('organizations as o', 'o.id', '=', 'g.organization_id')
            ->where('g.grantee_user_id', $userId)
            ->where('g.status', 'active')
            ->whereNull('g.deleted_at')
            ->where('o.status', '!=', 'dissolved')
            ->whereNull('o.deleted_at')
            ->exists();
    }

    // -------------------------------------------------------------------------
    // Phase C fact queries (chamber ops §G.2 — derived, never stored)
    // -------------------------------------------------------------------------

    /** R-10: legislatures.speaker_id → the user's CURRENT member row. */
    private function isSpeaker(string $userId): bool
    {
        return DB::table('legislatures as l')
            ->join('legislature_members as m', 'm.id', '=', 'l.speaker_id')
            ->where('m.user_id', $userId)
            ->whereIn('m.status', ['elected', 'seated'])
            ->whereNull('m.deleted_at')
            ->whereNull('l.deleted_at')
            ->exists();
    }

    /** R-11: a live seat on a non-dissolved committee, member current. */
    private function hasCommitteeSeat(string $userId): bool
    {
        return DB::table('committee_seats as cs')
            ->join('committees as c', 'c.id', '=', 'cs.committee_id')
            ->join('legislature_members as m', 'm.id', '=', 'cs.member_id')
            ->where('m.user_id', $userId)
            ->whereIn('m.status', ['elected', 'seated'])
            ->whereNull('m.deleted_at')
            ->where('cs.status', 'seated')
            ->whereNull('cs.vacated_at')
            ->where('c.status', '!=', 'dissolved')
            ->whereNull('c.deleted_at')
            ->exists();
    }

    /** R-12: committees.chair_member_id → the user's current member row. */
    private function isCommitteeChair(string $userId): bool
    {
        return $this->holdsCommitteePointer($userId, 'chair_member_id');
    }

    /** R-13: committees.alternate_member_id → same. */
    private function isAlternateChair(string $userId): bool
    {
        return $this->holdsCommitteePointer($userId, 'alternate_member_id');
    }

    private function holdsCommitteePointer(string $userId, string $column): bool
    {
        return DB::table('committees as c')
            ->join('legislature_members as m', 'm.id', '=', "c.{$column}")
            ->where('m.user_id', $userId)
            ->whereIn('m.status', ['elected', 'seated'])
            ->whereNull('m.deleted_at')
            ->where('c.status', '!=', 'dissolved')
            ->whereNull('c.deleted_at')
            ->exists();
    }

    // -------------------------------------------------------------------------
    // Phase D fact queries (organizations §D.3 — derived, never stored)
    // -------------------------------------------------------------------------

    /**
     * R-24: any active org membership on a non-dissolved org, or an open stake the
     * person holds in one. Holding shares is membership in a share organization; no
     * work role and no residency are needed (operator ruling 2026-12-19, rubric
     * shareholder-board-race).
     */
    private function hasOrgMembership(string $userId): bool
    {
        return DB::table('org_memberships as m')
            ->join('organizations as o', 'o.id', '=', 'm.organization_id')
            ->where('m.user_id', $userId)
            ->where('m.status', 'active')
            ->whereNull('m.deleted_at')
            ->where('o.status', '!=', 'dissolved')
            ->whereNull('o.deleted_at')
            ->exists()
            || DB::table('org_ownership_stakes as s')
                ->join('organizations as o', 'o.id', '=', 's.organization_id')
                ->where('s.holder_type', 'users')
                ->where('s.holder_id', $userId)
                ->whereNull('s.ended_at')
                ->where('o.status', '!=', 'dissolved')
                ->whereNull('o.deleted_at')
                ->exists();
    }

    /** R-25: any active worker registration (F-IND-014, countersigned). */
    private function hasWorkerRegistration(string $userId): bool
    {
        return DB::table('org_workers')
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->exists();
    }

    /** R-26/R-27: a SEATED governance-board seat of the given class. */
    private function hasGovernanceBoardSeat(string $userId, string $seatClass): bool
    {
        return DB::table('board_seats as s')
            ->join('boards as b', 'b.id', '=', 's.board_id')
            ->where('s.holder_user_id', $userId)
            ->where('s.seat_class', $seatClass)
            ->where('s.status', 'seated')
            ->whereNull('s.deleted_at')
            ->where('b.status', '!=', 'dissolved')
            ->whereNull('b.deleted_at')
            ->exists();
    }

    /** R-28: a SEATED chair seat — any class (Art. III §6 joint chair). */
    private function isGovernanceBoardChair(string $userId): bool
    {
        return DB::table('board_seats as s')
            ->join('boards as b', 'b.id', '=', 's.board_id')
            ->where('s.holder_user_id', $userId)
            ->where('s.is_chair', true)
            ->where('s.status', 'seated')
            ->whereNull('s.deleted_at')
            ->where('b.status', '!=', 'dissolved')
            ->whereNull('b.deleted_at')
            ->exists();
    }

    // -------------------------------------------------------------------------
    // Phase D fact queries (executive §E.2 — derived, never stored)
    // -------------------------------------------------------------------------

    /**
     * R-14/R-15/R-16: a seated PRINCIPAL on a non-dissolved executive,
     * filtered by selection provenance / type / executive status.
     */
    private function hasExecutiveSeat(string $userId, ?string $selection, ?string $type, string $execStatus): bool
    {
        return DB::table('executive_members as em')
            ->join('executives as e', 'e.id', '=', 'em.executive_id')
            ->where('em.user_id', $userId)
            ->where('em.role', 'principal')
            ->where('em.status', 'seated')
            ->whereNull('em.deleted_at')
            ->when($selection !== null, fn ($q) => $q->where('em.selection', $selection))
            ->when($type !== null, fn ($q) => $q->where('e.type', $type))
            ->where('e.status', $execStatus)
            ->whereNull('e.deleted_at')
            ->exists();
    }

    /** R-17: a seated advisor (ranks 1–4) on a non-dissolved executive. */
    private function hasExecutiveAdvisorSeat(string $userId): bool
    {
        return DB::table('executive_members as em')
            ->join('executives as e', 'e.id', '=', 'em.executive_id')
            ->where('em.user_id', $userId)
            ->where('em.role', 'advisor')
            ->where('em.status', 'seated')
            ->whereNull('em.deleted_at')
            ->where('e.status', '!=', 'dissolved')
            ->whereNull('e.deleted_at')
            ->exists();
    }

    /**
     * R-18: a SEATED seat on a DEPARTMENT board — governor AND
     * worker_elected classes both (Art. III §6; design §E.2).
     */
    private function hasDepartmentBoardSeat(string $userId): bool
    {
        return DB::table('board_seats as s')
            ->join('boards as b', 'b.id', '=', 's.board_id')
            ->where('s.holder_user_id', $userId)
            ->where('s.status', 'seated')
            ->whereNull('s.deleted_at')
            ->where('b.boardable_type', 'departments')
            ->where('b.status', '!=', 'dissolved')
            ->whereNull('b.deleted_at')
            ->exists();
    }

    /**
     * R-30: a SEATED department appointment with an active civil_officer
     * term (Phase D thin slice).
     */
    private function hasCivilOfficerTerm(string $userId): bool
    {
        return DB::table('appointments as a')
            ->join('terms as t', 't.id', '=', 'a.term_id')
            ->where('a.appointable_type', 'departments')
            ->where('a.nominee_user_id', $userId)
            ->where('a.status', 'seated')
            ->whereNull('a.deleted_at')
            ->where('t.office_kind', 'civil_officer')
            ->where('t.status', 'active')
            ->whereNull('t.deleted_at')
            ->exists();
    }

    /**
     * R-19/R-20: a SEATED judicial_seats row on a judiciary of the given
     * type (appointed ⇒ R-19; elected ⇒ R-20). Art. IV — the judge role is
     * a pure function of the seat row + the court's type.
     */
    private function hasJudicialSeat(string $userId, string $judiciaryType): bool
    {
        return DB::table('judicial_seats as s')
            ->join('judiciaries as j', 'j.id', '=', 's.judiciary_id')
            ->where('s.user_id', $userId)
            ->where('s.status', 'seated')
            ->whereNull('s.deleted_at')
            ->where('j.type', $judiciaryType)
            ->where('j.status', '!=', 'dissolved')
            ->whereNull('j.deleted_at')
            ->exists();
    }

    /**
     * R-21: a `registered` advocates row (Art. IV §4 — the bar). Suspended /
     * withdrawn advocates do not derive R-21.
     */
    private function hasRegisteredAdvocacy(string $userId): bool
    {
        return DB::table('advocates as a')
            ->join('judiciaries as j', 'j.id', '=', 'a.judiciary_id')
            ->where('a.user_id', $userId)
            ->where('a.status', 'registered')
            ->whereNull('a.deleted_at')
            ->where('j.status', '!=', 'dissolved')
            ->whereNull('j.deleted_at')
            ->exists();
    }

    /**
     * R-22: an active jury summons — a jury_members row in an active screening
     * status on a non-discharged jury (the juror-view surface; read-only).
     */
    private function hasActiveJurySummons(string $userId): bool
    {
        return DB::table('jury_members as m')
            ->join('juries as ju', 'ju.id', '=', 'm.jury_id')
            ->where('m.user_id', $userId)
            ->whereIn('m.screening_status', ['summoned', 'screening', 'cleared', 'empaneled'])
            ->whereNull('m.deleted_at')
            ->where('ju.status', '!=', 'discharged')
            ->whereNull('ju.deleted_at')
            ->exists();
    }

    /**
     * R-29: a SEATED appointment on a non-dissolved admin office with an
     * active civil-appointment term.
     */
    private function hasAdminAppointment(string $userId): bool
    {
        return DB::table('appointments as a')
            ->join('admin_offices as o', 'o.id', '=', 'a.appointable_id')
            ->join('terms as t', 't.id', '=', 'a.term_id')
            ->where('a.appointable_type', 'admin_offices')
            ->where('a.nominee_user_id', $userId)
            ->where('a.status', 'seated')
            ->whereNull('a.deleted_at')
            ->where('o.status', '!=', 'dissolved')
            ->whereNull('o.deleted_at')
            ->where('t.status', 'active')
            ->whereNull('t.deleted_at')
            ->exists();
    }
}
