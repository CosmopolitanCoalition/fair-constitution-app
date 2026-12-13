<?php

namespace App\Services\Demo\Stages;

use App\Domain\Engine\ConstitutionalEngine;
use App\Models\BoardSeat;
use App\Models\ChamberVote;
use App\Models\Department;
use App\Models\Executive;
use App\Models\ExecutiveMember;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\User;
use App\Services\ChamberVoteService;
use App\Services\Executive\BoardGovernorService;
use App\Services\InstitutionScaleService;
use App\Support\SimTimer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The GOVERNANCE stage — the growth dial's upper half (SERVICE_SCALE_FORMULA §5).
 *
 * The formula's stages 4 (Maturing) and 5 (Peak) are where a seated chamber
 * grows into the institutions its size warrants: committees toward `K(S)`, and
 * an executive that delegates and then charters departments toward `D(P)`.
 * Until now the sim stopped dead at stage 3 (Governing) — its five stages ran
 * cohort → identity → election → counting → seating and then simply stopped, so
 * a demo world had chambers and no committee or department structure, forever.
 *
 * ⚑ IT DRIVES THE TARGET THROUGH THE REAL FORMS; IT MATERIALISES NOTHING.
 * Committees and departments are ACTS OF SELF-GOVERNMENT (Art. II §9). Q4 of the
 * formula's rulings (operator, 2026-07-29) is explicit that a provisioning
 * engine may NEVER mint them — they arrive through F-LEG-009 / F-LEG-014 /
 * F-LEG-016 once a chamber is seated and VOTES. So this stage files the real
 * forms through the real ConstitutionalEngine, opens real chamber votes, and the
 * seated members cast real votes until they adopt. Every row is created by the
 * vote engine's adoption dispatch, exactly as for a live chamber. The pins prove
 * it: every committee carries a `created_by_vote_id` and every department a
 * `charter_law_id` — columns only the adoption path sets.
 *
 * The formula supplies only the TARGET, a pre-governance ceiling never a mandate
 * (§6): a chamber that has voted itself fewer than the target is grown toward
 * it; a chamber already at or past it is left exactly as it voted itself.
 *
 * ⚑ EVERY GATE DEFERS-WITH-REASON, IT NEVER FORCES AN ACT. The doctrine is the
 * one `docs/archive/2026-07/plans/simworld/R_A_OBSERVANCE.md` records for the election stage: the
 * sim defers to the guard, it never fights it. Concretely:
 *   - A committee act must satisfy the Art. V §3 kind split, so a bicameral
 *     chamber whose Type B half is unseated (the exact state lane 1's Type B
 *     race fix clears) cannot pass one → the committee half SKIPS with a reason,
 *     and starts working the instant the Type B half seats, no edit here.
 *   - A department needs an executive that has DELEGATED (Art. III §1), and a
 *     committee executive wants 5+ members, so a chamber too small to seat one,
 *     or whose delegation vote has not adopted, defers the department half.
 * Neither gate fakes a member, lowers a threshold, or writes a row directly.
 */
final class GovernanceStage
{
    /** A plausible standing-committee vocabulary; a real chamber names its own. */
    public const COMMITTEE_NAMES = [
        'Rules', 'Budget', 'Oversight', 'Judiciary', 'Public Works',
        'Health', 'Education', 'Environment', 'Foreign Relations', 'Ethics',
        'Science', 'Labour', 'Housing', 'Transport', 'Culture',
        'Agriculture', 'Energy', 'Trade', 'Defence', 'Technology',
        'Water', 'Heritage', 'Youth', 'Elections',
    ];

    /** A committee wants about five members (§4.4's staffing clamp). */
    public const SEATS_PER_COMMITTEE = 5;

    /** A committee executive is 5+ members (Art. III) — its principal count. */
    private const EXEC_COMMITTEE_SIZE = 5;

    /** The mandatory five (Art. II §9) get human names; the rest are `other`. */
    public const DEPT_NAMES = [
        Department::KIND_CHIEF_EXECUTIVE => 'Office of the Chief Executive',
        Department::KIND_TREASURY        => 'Treasury',
        Department::KIND_DEFENSE         => 'Defence',
        Department::KIND_STATE           => 'State',
        Department::KIND_JUSTICE         => 'Justice',
    ];

    private function __construct() {}

    /**
     * Advance one jurisdiction's chamber through the growth dial. Both halves
     * run independently and each defers on its own terms, so a chamber that can
     * grow committees but not yet departments does the former and reports why it
     * held the latter.
     *
     * @return array{
     *     committees: array{created:int, target:?int, existing:?int, skipped:?string},
     *     departments: array{created:int, target:?int, existing:?int, delegated:bool, skipped:?string},
     *     governors: array{departments:int, nominated:int, seated:int, skipped:?string},
     *     skipped: ?string
     * }
     */
    public static function run(string $jurisdictionId, ?string $runId, int $version, ?\Closure $beat = null): array
    {
        $legislature = Legislature::query()
            ->where('jurisdiction_id', $jurisdictionId)
            ->whereNull('deleted_at')
            ->first();

        if ($legislature === null) {
            return self::bothSkip('no legislature');
        }

        $mSeated = hrtime(true);
        $serving = self::seatedMembers($legislature);
        SimTimer::record('gov.seated', (int) ((hrtime(true) - $mSeated) / 1000));

        if ($serving->isEmpty()) {
            // Stage 3 has not happened yet. Nothing to grow into.
            return self::bothSkip('chamber not seated');
        }

        $proposerUser = User::query()->find($serving->first()->user_id);

        if ($proposerUser === null) {
            return self::bothSkip('no seated member with a user to hold the pen');
        }

        // Same order as before: committees, then departments. The governor
        // half runs LAST, after the departments are chartered — every chartered
        // department carries a vacant governor seat, and a delegated executive
        // supplies the principal who nominates.
        $committees = self::growCommittees($legislature, $serving, $proposerUser, $beat);
        $departments = self::growDepartments($legislature, $serving, $proposerUser);

        return [
            'committees' => $committees,
            'departments' => $departments,
            // The department board of governors: F-EXE-001 → F-LEG-020 consent
            // → seat, CLK-09 armed per seat.
            'governors' => self::seatDepartmentGovernors($legislature, $serving, $beat),
            'skipped' => null,
        ];
    }

    /**
     * Seat each chartered department's board of governors through the REAL
     * consent pipeline: a seated principal of the overseeing executive files
     * F-EXE-001 (via BoardGovernorService::nominate — the same service the
     * handler calls), the F-LEG-020 consent vote opens, and the seated chamber
     * carries it to adoption; the adoption dispatch seats the governor with a
     * 10-year civil term and arms CLK-09 per seat.
     *
     * It MATERIALISES NOTHING. Every seat is written by the consent adoption
     * path, exactly as a live nomination would seat it, so a walker sees a
     * governed department board rather than an empty forming shell.
     *
     * EVERY GATE DEFERS-WITH-REASON. A department with no vacant governor seat
     * (already seated — idempotent), no seated executive principal to nominate,
     * or no active resident to name, is skipped; nothing is forced.
     *
     * @return array{departments:int, nominated:int, seated:int, skipped:?string}
     */
    public static function seatDepartmentGovernors(Legislature $legislature, Collection $serving, ?\Closure $beat = null): array
    {
        $out = ['departments' => 0, 'nominated' => 0, 'seated' => 0, 'skipped' => null];

        $mGovern = hrtime(true);

        $departments = Department::query()
            ->where('jurisdiction_id', $legislature->jurisdiction_id)
            ->where('status', '!=', Department::STATUS_DISSOLVED)
            ->whereNull('deleted_at')
            ->whereNotNull('board_id')
            ->whereNotNull('executive_id')
            ->orderBy('id')
            ->get();

        if ($departments->isEmpty()) {
            SimTimer::record('gov.governors', (int) ((hrtime(true) - $mGovern) / 1000));

            return ['departments' => 0, 'nominated' => 0, 'seated' => 0, 'skipped' => 'no department to govern'];
        }

        $governors = app(BoardGovernorService::class);
        $votes = app(ChamberVoteService::class);

        // One active resident of the jurisdiction as the nominee — association
        // is the ONLY eligibility test (Art. I; neutrality is a duty of office).
        $nomineeUserId = DB::table('residency_confirmations')
            ->where('jurisdiction_id', $legislature->jurisdiction_id)
            ->where('is_active', true)
            ->orderBy('user_id')
            ->value('user_id');

        if ($nomineeUserId === null) {
            SimTimer::record('gov.governors', (int) ((hrtime(true) - $mGovern) / 1000));

            return ['departments' => 0, 'nominated' => 0, 'seated' => 0, 'skipped' => 'no active resident to nominate'];
        }

        foreach ($departments as $department) {
            $beat && $beat();

            // A seated principal of THIS department's overseeing executive holds
            // the pen (R-14/15/16). No principal yet means the executive is not
            // delegated — defer, do not force. Check the board vacancy in this
            // same read instead of issuing a separate EXISTS before it. Select
            // the principal afresh for EACH department: a previous consent or a
            // concurrent departure must not leave us using a cached officeholder.
            $principal = ExecutiveMember::query()
                ->where('executive_id', $department->executive_id)
                ->where('role', ExecutiveMember::ROLE_PRINCIPAL)
                ->where('status', ExecutiveMember::STATUS_SEATED)
                ->whereNotNull('user_id')
                ->whereNull('deleted_at')
                ->whereExists(BoardSeat::query()
                    ->selectRaw('1')
                    ->where('board_id', $department->board_id)
                    ->where('seat_class', BoardSeat::CLASS_GOVERNOR)
                    ->where('status', BoardSeat::STATUS_VACANT)
                    ->toBase())
                ->orderBy('id')
                ->first();

            if ($principal === null) {
                continue;
            }

            $out['departments']++;

            // Seat every vacant governor seat of this board, one consent at a
            // time. nominate() picks the next vacant seat, so the loop ends
            // when none remain; a vote that does not adopt leaves a NOMINATED
            // seat and stops this board (no spin). Every step defers to the
            // guard on any refusal — the stage never throws (the sim's
            // defer-to-the-guard doctrine keeps the item completing).
            // The first vacancy was established above; subsequent iterations
            // recheck it after adoption. nominate() still reloads and validates
            // the principal and selects the next vacant seat itself.
            do {
                try {
                    $mNominate = hrtime(true);
                    try {
                        $result = $governors->nominate($department, $principal, (string) $nomineeUserId);
                    } finally {
                        SimTimer::record('gov.governor_nominate', (int) ((hrtime(true) - $mNominate) / 1000));
                    }
                    $out['nominated']++;

                    $vote = ChamberVote::query()->find($result['consent_vote_id'] ?? null);

                    if ($vote === null) {
                        break;
                    }

                    // Every serving member casts yes in one locked pass; the
                    // vote auto-closes at full participation and the adoption
                    // dispatch seats the governor (CLK-09 armed via
                    // CivilAppointmentService).
                    $mConsent = hrtime(true);
                    try {
                        $votes->castManyYes($vote, $serving);
                    } finally {
                        SimTimer::record('gov.governor_consent', (int) ((hrtime(true) - $mConsent) / 1000));
                    }
                } catch (\Throwable $e) {
                    break; // defers to the guard, never fights it
                }

                $seat = BoardSeat::query()->whereKey($result['seat_id'] ?? null)->first();

                if ($seat !== null && $seat->status === BoardSeat::STATUS_SEATED) {
                    $out['seated']++;

                    continue;
                }

                break; // consent did not adopt — stop this board
            } while (self::hasVacantGovernorSeat((string) $department->board_id));
        }

        SimTimer::record('gov.governors', (int) ((hrtime(true) - $mGovern) / 1000));

        return $out;
    }

    /** A board still carrying at least one vacant governor seat. */
    private static function hasVacantGovernorSeat(string $boardId): bool
    {
        return BoardSeat::query()
            ->where('board_id', $boardId)
            ->where('seat_class', BoardSeat::CLASS_GOVERNOR)
            ->where('status', BoardSeat::STATUS_VACANT)
            ->exists();
    }

    /**
     * The committee half — F-LEG-009, a SUPERMAJORITY vote per committee.
     *
     * @return array{created:int, target:?int, existing:?int, skipped:?string}
     */
    private static function growCommittees(Legislature $legislature, Collection $serving, User $proposerUser, ?\Closure $beat = null): array
    {
        // THE BICAMERAL DEFERRAL. A committee act must satisfy the Art. V §3 kind
        // split, so an unseated Type B half makes it unpassable.
        if ((int) $legislature->type_b_seats > 0) {
            $servingB = $serving->filter(fn ($m) => $m->seatKind() === 'type_b')->count();

            if ($servingB === 0) {
                return self::half(0, null, null, 'bicameral chamber with an unseated Type B half — a committee act cannot pass');
            }
        }

        $target = InstitutionScaleService::committeeTarget((int) $legislature->total_seats);
        // Both the count and name exclusions use the same non-deleted scope.
        // Read it once; every creation below still goes through the real act.
        $taken = DB::table('committees')->where('legislature_id', $legislature->id)
            ->whereNull('deleted_at')->pluck('name')->all();
        $existing = count($taken);

        if ($existing >= $target) {
            // At or past the ceiling — never override a governed choice (§6).
            return self::half(0, $target, $existing, 'at target');
        }

        $engine = app(ConstitutionalEngine::class);
        $votes = app(ChamberVoteService::class);
        $seats = max(1, min(self::SEATS_PER_COMMITTEE, $serving->count()));
        $created = 0;

        $mVote = hrtime(true);
        foreach (self::availableCommitteeNames($taken, $target - $existing) as $name) {
            $beat && $beat();

            try {
                $result = $engine->file('F-LEG-009', $proposerUser, [
                    'legislature_id' => (string) $legislature->id,
                    'name' => $name,
                    'purpose' => "Standing committee on {$name}.",
                    'seats' => $seats,
                ]);

                if (! self::carryVote($votes, $serving, $result->recorded['vote_id'] ?? null)) {
                    SimTimer::record('gov.committee', (int) ((hrtime(true) - $mVote) / 1000));

                    return self::half($created, $target, $existing, 'a committee vote did not open');
                }

                $created++;
            } catch (\Throwable $e) {
                SimTimer::record('gov.committee', (int) ((hrtime(true) - $mVote) / 1000));

                return self::half($created, $target, $existing, 'refused: '.$e->getMessage());
            }
        }

        SimTimer::record('gov.committee', (int) ((hrtime(true) - $mVote) / 1000));

        return self::half($created, $target, $existing, null);
    }

    /** The preferred vocabulary is not a ceiling on the size formula. */
    private static function availableCommitteeNames(array $taken, int $needed): \Generator
    {
        $used = array_fill_keys($taken, true);
        foreach (self::COMMITTEE_NAMES as $name) {
            if ($needed <= 0) { return; }
            if (isset($used[$name])) { continue; }
            $used[$name] = true;
            $needed--;
            yield $name;
        }
        // At most count($taken) collisions plus $needed new names; no query
        // per candidate, unbounded database scan, or silently truncated roster.
        for ($number = 1; $needed > 0; $number++) {
            $name = 'General Affairs '.$number;
            if (isset($used[$name])) { continue; }
            $used[$name] = true;
            $needed--;
            yield $name;
        }
    }

    /**
     * The department half — delegate the executive (F-LEG-014, SUPERMAJORITY) if
     * it is still forming, then charter departments toward `D(P)` (F-LEG-016,
     * ordinary majority). Mandatory kinds (Art. II §9) are filled first; the
     * remainder are `other`.
     *
     * @return array{created:int, target:?int, existing:?int, delegated:bool, skipped:?string}
     */
    private static function growDepartments(Legislature $legislature, Collection $serving, User $proposerUser): array
    {
        $executive = Executive::query()
            ->where('jurisdiction_id', $legislature->jurisdiction_id)
            ->whereNull('deleted_at')
            ->first();

        if ($executive === null) {
            return self::deptHalf(0, null, null, false, 'no executive to oversee a department');
        }

        $engine = app(ConstitutionalEngine::class);
        $votes = app(ChamberVoteService::class);

        // An executive that is still `forming` must DELEGATE before it can hold a
        // department (Art. III §1). A committee executive wants 5+ members, so a
        // chamber too small cannot seat one — defer, do not force it.
        if ($executive->status === Executive::STATUS_FORMING) {
            if ($serving->count() < self::EXEC_COMMITTEE_SIZE) {
                return self::deptHalf(0, null, null, false,
                    'too few seated members to delegate an executive committee (wants 5+)');
            }

            $mDelegate = hrtime(true);
            try {
                $result = $engine->file('F-LEG-014', $proposerUser, [
                    'legislature_id' => (string) $legislature->id,
                    'jurisdiction_id' => (string) $legislature->jurisdiction_id,
                    'delegated_scope' => 'Demo growth dial: a delegated executive committee (§5 stage 4).',
                    'member_count' => self::EXEC_COMMITTEE_SIZE,
                    'interest' => [],
                ]);

                self::carryVote($votes, $serving, $result->recorded['vote_id'] ?? null);
            } catch (\Throwable $e) {
                SimTimer::record('gov.delegate', (int) ((hrtime(true) - $mDelegate) / 1000));

                return self::deptHalf(0, null, null, false, 'delegation refused: '.$e->getMessage());
            }
            SimTimer::record('gov.delegate', (int) ((hrtime(true) - $mDelegate) / 1000));

            $executive->refresh();

            if ($executive->status === Executive::STATUS_FORMING) {
                return self::deptHalf(0, null, null, false, 'delegation vote did not adopt');
            }
        }

        if (! in_array($executive->status, [Executive::STATUS_DELEGATED, Executive::STATUS_ELECTED], true)) {
            return self::deptHalf(0, null, null, false, "executive is {$executive->status}, not delegatable");
        }

        $target = InstitutionScaleService::departmentTarget((int) $legislature->jurisdiction?->population);
        $existing = self::liveCount('departments', null, ['jurisdiction_id' => $legislature->jurisdiction_id]);

        if ($existing >= $target) {
            return self::deptHalf(0, $target, $existing, true, 'at target');
        }

        $created = 0;

        $mCharter = hrtime(true);
        foreach (self::departmentPlan($legislature->jurisdiction_id, $target - $existing) as $dept) {
            if ($existing + $created >= $target) {
                break;
            }

            try {
                $result = $engine->file('F-LEG-016', $proposerUser, [
                    'legislature_id' => (string) $legislature->id,
                    'executive_id' => (string) $executive->id,
                    'name' => $dept['name'],
                    'kind' => $dept['kind'],
                    'charter' => [
                        'function_text' => "Carries the {$dept['name']} function of the executive.",
                        'powers_text' => 'As chartered by the seated chamber.',
                        'reporting_interval_months' => 6,
                    ],
                    'owner_seats' => 1,
                    'nominees' => [],
                ]);

                if (! self::carryVote($votes, $serving, $result->recorded['vote_id'] ?? null)) {
                    SimTimer::record('gov.charter', (int) ((hrtime(true) - $mCharter) / 1000));

                    return self::deptHalf($created, $target, $existing, true, 'a department vote did not open');
                }

                $created++;
            } catch (\Throwable $e) {
                SimTimer::record('gov.charter', (int) ((hrtime(true) - $mCharter) / 1000));

                return self::deptHalf($created, $target, $existing, true, 'refused: '.$e->getMessage());
            }
        }

        SimTimer::record('gov.charter', (int) ((hrtime(true) - $mCharter) / 1000));

        return self::deptHalf($created, $target, $existing, true, null);
    }

    /**
     * The next departments to charter: mandatory kinds this jurisdiction does not
     * yet hold (a real government needs all five), then `other` for the balance.
     *
     * @return list<array{kind:string, name:string}>
     */
    private static function departmentPlan(string $jurisdictionId, int $need): array
    {
        $held = DB::table('departments')
            ->where('jurisdiction_id', $jurisdictionId)
            ->where('status', '!=', Department::STATUS_DISSOLVED)
            ->whereNull('deleted_at')
            ->pluck('kind')
            ->all();

        $plan = [];

        foreach (self::DEPT_NAMES as $kind => $name) {
            if (! in_array($kind, $held, true)) {
                $plan[] = ['kind' => $kind, 'name' => $name];
            }
        }

        // `other` departments carry the remainder toward D(P). They are the one
        // kind that may repeat (mandatory kinds are unique per jurisdiction).
        $i = 1;
        while (count($plan) < $need) {
            $plan[] = ['kind' => Department::KIND_OTHER, 'name' => "Agency {$i}"];
            $i++;
        }

        return $plan;
    }

    /**
     * Cast every seated member's `yes` until the vote closes. Returns false only
     * if no vote was opened; a vote that opens and closes ADOPTED or not is the
     * chamber's business, not this stage's to force.
     */
    private static function carryVote(ChamberVoteService $votes, Collection $serving, ?string $voteId): bool
    {
        if ($voteId === null) {
            return false;
        }

        $vote = ChamberVote::query()->find($voteId);

        if ($vote === null) {
            return false;
        }

        // Bulk cast — every serving member votes 'yes' in ONE locked pass
        // (castManyYes is provably tally-identical to the per-member loop, but
        // locks the vote once and bulk-inserts the casts instead of taking the
        // vote row lock a member). Speaker neutrality and the auto-close at full
        // participation are handled inside; the old per-member close-check is
        // therefore unnecessary.
        $votes->castManyYes($vote, $serving);

        return true;
    }

    private static function seatedMembers(Legislature $legislature): Collection
    {
        return LegislatureMember::query()
            ->where('legislature_id', $legislature->id)
            ->whereNull('deleted_at')
            ->where('status', 'elected')
            ->whereNull('vacated_at')
            ->whereNotNull('user_id')
            ->get();
    }

    /** @param array<string,mixed> $where */
    private static function liveCount(string $table, ?string $legislatureId, array $where = []): int
    {
        $q = DB::table($table)->whereNull('deleted_at');

        if ($legislatureId !== null) {
            $q->where('legislature_id', $legislatureId);
        }

        foreach ($where as $col => $val) {
            $q->where($col, $val);
        }

        return $q->count();
    }

    /** @return array{created:int, target:?int, existing:?int, skipped:?string} */
    private static function half(int $created, ?int $target, ?int $existing, ?string $skipped): array
    {
        return ['created' => $created, 'target' => $target, 'existing' => $existing, 'skipped' => $skipped];
    }

    /** @return array{created:int, target:?int, existing:?int, delegated:bool, skipped:?string} */
    private static function deptHalf(int $created, ?int $target, ?int $existing, bool $delegated, ?string $skipped): array
    {
        return ['created' => $created, 'target' => $target, 'existing' => $existing,
            'delegated' => $delegated, 'skipped' => $skipped];
    }

    /**
     * @return array{
     *     committees: array{created:int, target:?int, existing:?int, skipped:string},
     *     departments: array{created:int, target:?int, existing:?int, delegated:bool, skipped:string},
     *     skipped: string
     * }
     */
    private static function bothSkip(string $why): array
    {
        return [
            'committees' => self::half(0, null, null, $why),
            'departments' => self::deptHalf(0, null, null, false, $why),
            'governors' => ['departments' => 0, 'nominated' => 0, 'seated' => 0, 'skipped' => $why],
            'skipped' => $why,
        ];
    }
}
