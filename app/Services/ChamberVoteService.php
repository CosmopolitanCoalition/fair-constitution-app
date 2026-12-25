<?php

namespace App\Services;

use App\Domain\Counting\BallotSet;
use App\Domain\Counting\CountInput;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\CommitteeRoster;
use App\Models\ChamberVote;
use App\Models\ChamberVoteTally;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\LegislatureSession;
use App\Models\SessionAttendance;
use App\Models\User;
use App\Models\VoteCast;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * C-V2 (PHASE_C_DESIGN_votes_laws §B) — THE chamber vote engine.
 *
 * ONE code path for unicameral floor, committee, and each bicameral kind:
 * per-kind tallies are LANE rows (chamber_vote_tallies), every lane runs
 * identical quorum + threshold math, and a vote adopts only when EVERY
 * lane independently passes (q-ledger #q7 — bicameral dual agreement, at
 * committee AND floor).
 *
 * Thresholds resolve ONLY through the two PROTECTED functions —
 * ConstitutionalValidator::quorum() / ::supermajority() — SNAPSHOTTED
 * onto the lane rows at open. The denominator is ALL serving members of
 * the lane: a vacant seat is not serving; an absent or abstaining member
 * stays in the denominator and is arithmetically identical to a no
 * (hardened; abstain is recorded distinctly for the public record only).
 * The Speaker IS a serving member and stays in every denominator; they
 * may not cast except via F-SPK-004 (tiebreak() — the seam the
 * chamber-ops F-SPK-004 handler calls).
 *
 * Every method is called from INSIDE engine handlers (never controllers):
 * mutations ride the engine transaction; this service appends its own
 * vote.opened / vote.closed / vote.tiebreak chain entries and publishes
 * each cast to public_records (member votes are PUBLIC, Art. II §2 —
 * the exact opposite of ballots).
 *
 * The pure threshold/outcome math lives in the static helpers at the
 * bottom (laneThresholds / laneResult / voteOutcome / lanePlan /
 * assertMemberMayCast) so tests/Constitutional/{PegQuorumTest,
 * BicameralDualAgreementTest} can pin it DB-free, asserting through the
 * service while it delegates to the PROTECTED functions.
 */
class ChamberVoteService
{
    /**
     * §B.4 — Art. II §2 order of business: while a session has pending
     * locked slot-1 (emergency) agenda items, only these vote types may
     * open. Constitutional-matter types join in Phase E.
     */
    public const FIRST_BUSINESS_VOTE_TYPES = [
        'emergency_invoke', 'emergency_renew', 'procedural_motion',
    ];

    /**
     * Ruling floor-vote-closing (operator, 2026-12-19): a floor vote closes at a set time.
     * The amendable setting that holds the hours from opening to closing, and its default.
     * The range is ConstitutionalValidator::SETTING_BOUNDS (PROTECTED).
     */
    public const CLOSING_SETTING = 'floor_vote_hours';

    public const CLOSING_DEFAULT_HOURS = 24;

    /**
     * Ruling vote-closing-committee-board (operator, 2026-12-19, night): "you have to eventually
     * end the vote at some point." Every vote of every body has a closing time. The amendable
     * setting that holds the hours a vote of a committee or a board stays open, and its default.
     */
    public const BODY_CLOSING_SETTING = 'body_vote_hours';

    public const BODY_CLOSING_DEFAULT_HOURS = 72;

    /**
     * Ruling speaker-early-close (operator, 2026-12-19, night): the Speaker or a vote of the
     * legislature ends or moves an open floor vote, and the legislature may change that power.
     * The amendable setting: 2 the Speaker ends or moves (the default), 1 moves only, 0 no power.
     */
    public const SPEAKER_POWER_SETTING = 'speaker_open_vote_power';

    public const SPEAKER_POWER_END_AND_MOVE = 2;

    public const SPEAKER_POWER_MOVE = 1;

    public const SPEAKER_POWER_NONE = 0;

    /** The constitutional clock that closes a vote at its closing time (CloseDueChamberVotesJob). */
    public const CLOSING_CLOCK = 'CLK-23';

    public function __construct(
        private readonly AuditService $audit,
        private readonly SettingsResolver $settings,
        private readonly PublicRecordService $records,
        private readonly CommitteeRoster $roster,
        private readonly VoteCountingService $counter,
    ) {
    }

    // =========================================================================
    // open
    // =========================================================================

    /**
     * Open a chamber vote: resolve the vote type, build the lanes, and
     * snapshot every threshold through the PROTECTED functions.
     *
     * @param  string|null  $basisOverride  bills with act_type
     *         'supermajority'/'dual_supermajority' fix a supermajority
     *         basis onto an otherwise-majority vote_type at introduction
     *         (ESM-07 — the registry keys are fixed; the act_type is the
     *         constitutional input).
     */
    public function open(
        string $bodyType,
        string $bodyId,
        string $voteType,
        ?Model $votable = null,
        ?string $stage = null,
        ?LegislatureSession $session = null,
        ?LegislatureMember $opener = null,
        ?string $basisOverride = null,
        ?DateTimeInterface $closesAt = null,
    ): ChamberVote {
        $config = self::voteTypeConfig($voteType);

        if ($config['engine'] !== 'chamber') {
            throw new InvalidArgumentException(
                __('Vote type [:vote_type] runs on the [:engine] engine. Not a chamber vote.', ['vote_type' => $voteType, 'engine' => $config['engine']])
            );
        }

        $basis = $basisOverride ?? $config['basis'];

        if ($basisOverride !== null && ! in_array($basisOverride, ['majority', 'supermajority'], true)) {
            throw new InvalidArgumentException(__('Illegal basis override [:basis_override].', ['basis_override' => $basisOverride]));
        }

        $method         = str_starts_with($basis, 'rcv') ? ChamberVote::METHOD_RCV : ChamberVote::METHOD_YES_NO;
        $thresholdBasis = in_array($basis, ['supermajority', 'rcv_supermajority'], true)
            ? ChamberVote::BASIS_SUPERMAJORITY
            : ChamberVote::BASIS_MAJORITY;

        // ── Resolve the body → legislature/jurisdiction + lane counts ───────
        // Per-kind lanes apply only where the registry says so (q7 keys);
        // constitutive whole-body RCV elections (speaker, chair —
        // bicameral 'n/a') always run one 'all' lane over ALL serving.
        $perKind = ($config['bicameral'] ?? 'n/a') === 'per_kind';

        // Phase D (Art. III §6 enforcement posture): an INVALID board
        // cannot open a board vote except the cure path (chair election /
        // seating side-effects). Already-open votes close normally —
        // snapshot-at-open discipline.
        if ($bodyType === ChamberVote::BODY_BOARD) {
            \App\Services\Organizations\OrgBoardService::assertBoardMayOpenVote(
                \App\Models\Board::query()->findOrFail($bodyId),
                $voteType,
            );
        }

        [$legislature, $jurisdictionId, $laneCounts] = $this->resolveBody($bodyType, $bodyId, $perKind);

        // ── Art. II §2 session order: emergency business first ──────────────
        if ($session !== null
            && $session->pendingFirstBusiness() !== []
            && ! in_array($voteType, self::FIRST_BUSINESS_VOTE_TYPES, true)) {
            throw new ConstitutionalViolation(__('Active emergency powers are the first order of business. General business (:votetype) cannot open while slot-1 agenda items are pending.', ['votetype' => $voteType]),
                'Art. II §2'
            );
        }

        // ── Per-lane threshold snapshots (PROTECTED functions only) ─────────
        $lanes = $this->thresholdsFor($jurisdictionId, $laneCounts, $thresholdBasis);

        // ── The closing time (ruling floor-vote-closing) ─────────────────────
        $openedAt = now();
        $closesAt = $this->closingTime($bodyType, $jurisdictionId, $openedAt, $closesAt);

        $vote = ChamberVote::create([
            'body_type'           => $bodyType,
            'body_id'             => $bodyId,
            'legislature_id'      => $legislature?->id,
            'jurisdiction_id'     => $jurisdictionId,
            'votable_type'        => $votable !== null ? self::votableType($votable) : null,
            'votable_id'          => $votable?->getKey(),
            'vote_type'           => $voteType,
            'vote_method'         => $method,
            'threshold_basis'     => $thresholdBasis,
            'stage'               => $stage,
            'bicameral'           => count($lanes) > 1,
            'serving_snapshot'    => array_sum(array_column($lanes, 'serving')),
            'held_in_session_id'  => $session?->id,
            'opened_by_member_id' => $opener?->id,
            'opened_at'           => $openedAt,
            'closes_at'           => $closesAt,
            'status'              => ChamberVote::STATUS_OPEN,
        ]);

        // Work row W-0918: a called vote reaches the serving members of the body, after the commit.
        \App\Services\Notifier\CivicSignals::after('voteCalled', (string) $vote->id);

        foreach ($lanes as $lane => $thresholds) {
            ChamberVoteTally::create([
                'vote_id'         => $vote->id,
                'lane'            => $lane,
                'serving'         => $thresholds['serving'],
                'quorum_required' => $thresholds['quorum_required'],
                'required_yes'    => $thresholds['required_yes'],
            ]);
        }

        $this->audit->append(
            module: 'legislature',
            event: 'vote.opened',
            payload: [
                'vote_id'         => $vote->id,
                'vote_type'       => $voteType,
                'body_type'       => $bodyType,
                'body_id'         => $bodyId,
                'stage'           => $stage,
                'threshold_basis' => $thresholdBasis,
                'votable_type'    => $vote->votable_type,
                'votable_id'      => $vote->votable_id,
                'lanes'           => array_map(
                    fn (string $lane) => ['lane' => $lane] + $lanes[$lane],
                    array_keys($lanes)
                ),
            ] + ['closes_at' => $closesAt->format(DateTimeInterface::ATOM)],
            ref: 'WF-LEG-06',
            jurisdictionId: $jurisdictionId,
        );

        return $vote->load('tallies');
    }

    // =========================================================================
    // cast
    // =========================================================================

    /**
     * Record one member's PUBLIC vote. One transaction: cast row + lane
     * counter + public_records 'vote' row. Auto-closes when every member
     * able to cast has cast ("all serving cast" — the deadline close is
     * the explicit close() path).
     */
    public function cast(
        ChamberVote $vote,
        LegislatureMember $member,
        ?string $value,
        ?array $rankings = null,
        ?string $explanation = null,
        string $viaForm = 'F-LEG-004',
    ): VoteCast {
        $run = function () use ($vote, $member, $value, $rankings, $explanation, $viaForm): VoteCast {
            $fresh = ChamberVote::query()->whereKey($vote->id)->lockForUpdate()->firstOrFail();

            if ($fresh->status !== ChamberVote::STATUS_OPEN) {
                throw new ConstitutionalViolation(__('Vote :id is not open (status: :status).', ['id' => $fresh->id, 'status' => $fresh->status]),
                    'Art. II §2'
                );
            }

            if (! in_array($member->status, LegislatureMember::CURRENT_STATUSES, true)) {
                throw new ConstitutionalViolation(__('Only currently serving members may cast.'),
                    'Art. II §2'
                );
            }

            $this->assertBeforeClosingTime($fresh);
            $this->assertCommitteeMeetingOpen($fresh);

            $lane = $this->laneForMember($fresh, $member);

            // Speaker neutrality (Art. II §3): the Speaker stays in every
            // denominator but may not cast on yes/no business except via
            // F-SPK-004. Constitutive RCV elections (speaker/chair) are
            // cast by ALL serving members, Speaker included.
            $speakerId = $fresh->legislature_id !== null
                ? Legislature::query()->whereKey($fresh->legislature_id)->value('speaker_id')
                : null;

            self::assertMemberMayCast(
                isSpeaker: $speakerId !== null && (string) $speakerId === (string) $member->id,
                voteMethod: $fresh->vote_method,
                viaForm: $viaForm,
            );

            // Method/value pairing (the DB CHECK is the backstop).
            if ($fresh->vote_method === ChamberVote::METHOD_YES_NO) {
                if (! in_array($value, [VoteCast::VALUE_YES, VoteCast::VALUE_NO, VoteCast::VALUE_ABSTAIN], true) || $rankings !== null) {
                    throw new ConstitutionalViolation(__('A yes/no vote takes exactly one of yes|no|abstain (no rankings).'),
                        'Art. II §2'
                    );
                }
            } else {
                if ($value !== null || ! is_array($rankings) || $rankings === []) {
                    throw new ConstitutionalViolation(__('A ranked vote takes a non-empty ranking list (no yes/no value).'),
                        'Art. II §2'
                    );
                }
                $rankings = array_values(array_map('strval', $rankings));
            }

            if (VoteCast::query()->where('vote_id', $fresh->id)->where('member_id', $member->id)->exists()) {
                throw new ConstitutionalViolation(__('Member has already cast on this vote. Casts are immutable (the record is the record).'),
                    'Art. II §2'
                );
            }

            // PUBLIC by constitutional mandate (Art. II §2): every cast is
            // a public record — value/rankings + explanation, named member.
            // Published FIRST (2026-09-07 perf) so its id rides the vote_cast
            // INSERT below instead of a second UPDATE per cast — the flagged
            // N+1 on the member-by-member sim vote path. Same rows, same
            // transaction, same audit entry (buffered by the item's batch).
            $record = $this->records->publish(
                kind: 'vote',
                title: sprintf(
                    'Vote cast on %s: %s',
                    $fresh->vote_type,
                    $fresh->vote_method === ChamberVote::METHOD_YES_NO ? $value : 'ranked ballot'
                ),
                body: $explanation,
                attrs: [
                    'actor_user_id'  => (string) $member->user_id,
                    'jurisdiction_id'=> (string) $fresh->jurisdiction_id,
                    'legislature_id' => $fresh->legislature_id !== null ? (string) $fresh->legislature_id : null,
                    'via_form'       => $viaForm,
                    'subject_type'   => 'chamber_vote',
                    'subject_id'     => (string) $fresh->id,
                ],
            );

            $cast = VoteCast::create([
                'vote_id'          => $fresh->id,
                'member_id'        => $member->id,
                'lane'             => $lane,
                'value'            => $value,
                'rankings'         => $rankings,
                'explanation'      => $explanation,
                'cast_via_form'    => $viaForm,
                'public_record_id' => $record->id,
                'cast_at'          => now(),
            ]);

            if ($fresh->vote_method === ChamberVote::METHOD_YES_NO) {
                ChamberVoteTally::query()
                    ->where('vote_id', $fresh->id)
                    ->where('lane', $lane)
                    ->increment($value); // column name = value (yes|no|abstain)
            }

            // A member who votes is present by definition (ruling vote-counts-as-present).
            $this->markPresent($fresh, [(string) $member->id], $viaForm);

            // Auto-close at full participation ("all serving cast"): on
            // yes/no votes the Speaker structurally cannot cast, so the
            // expected count excludes them; RCV elections include everyone.
            $expected = $fresh->serving_snapshot;
            if ($fresh->vote_method === ChamberVote::METHOD_YES_NO
                && $speakerId !== null
                && $this->memberBelongsToBody($fresh, (string) $speakerId)) {
                $expected -= 1;
            }

            if (VoteCast::query()->where('vote_id', $fresh->id)->where('is_tiebreak', false)->count() >= $expected) {
                $this->close($fresh);
            }

            return $cast;
        };

        return DB::transactionLevel() > 0 ? $run() : DB::transaction($run);
    }

    /**
     * BULK yes/no cast (2026-09-07) for the synthetic sim vote path: every
     * serving member casts 'yes' at once. Provably tally-identical to N cast()
     * calls — the same per-member vote_cast row, the same per-member public
     * record, the same lane, and the yes tally rises by the same count — but the
     * vote row is locked ONCE (not per cast), the vote_casts are one bulk insert,
     * the tally is one increment a lane, and the close-check runs once. Speaker
     * neutrality (never casts yes/no), the already-cast immutability guard, and
     * the auto-close at full participation are all preserved exactly as cast()
     * does them. Ranked/RCV votes are NOT this path (it throws) — cast() stays
     * the single-vote door with the full method/value validation.
     *
     * @param  iterable<LegislatureMember>  $members
     * @return int  the number of casts written
     */
    public function castManyYes(ChamberVote $vote, iterable $members, string $viaForm = 'F-LEG-004'): int
    {
        $run = function () use ($vote, $members, $viaForm): int {
            $fresh = ChamberVote::query()->whereKey($vote->id)->lockForUpdate()->firstOrFail();

            if ($fresh->status !== ChamberVote::STATUS_OPEN) {
                return 0; // already closed — nothing to cast (carryVote's break)
            }

            if ($fresh->vote_method !== ChamberVote::METHOD_YES_NO) {
                throw new ConstitutionalViolation(__('castManyYes is the yes/no bulk path. A ranked vote is cast through cast().'),
                    'Art. II §2'
                );
            }

            $this->assertBeforeClosingTime($fresh);
            $this->assertCommitteeMeetingOpen($fresh);

            $speakerId = $fresh->legislature_id !== null
                ? Legislature::query()->whereKey($fresh->legislature_id)->value('speaker_id')
                : null;

            // The immutability guard, in one query rather than one a member.
            $already = VoteCast::query()->where('vote_id', $fresh->id)
                ->pluck('member_id')->map(fn ($id) => (string) $id)->flip();

            $laneCounts = [];

            // First pass: the cast set (serving, non-Speaker, not already cast)
            // and one public-record spec a cast.
            $toCast = [];
            $recordSpecs = [];
            foreach ($members as $member) {
                if (! in_array($member->status, LegislatureMember::CURRENT_STATUSES, true)) {
                    continue; // only serving members cast
                }
                if ($speakerId !== null && (string) $speakerId === (string) $member->id) {
                    continue; // Speaker neutrality — never casts yes/no (Art. II §3)
                }
                if ($already->has((string) $member->id)) {
                    continue; // immutable — this member already cast
                }

                $lane = $this->laneForMember($fresh, $member);
                $toCast[] = ['member' => $member, 'lane' => $lane];
                $laneCounts[$lane] = ($laneCounts[$lane] ?? 0) + 1;

                // PUBLIC by mandate (Art. II §2): one record a cast — now BULK
                // published (publishMany, ids in order) instead of a publish()
                // round-trip a member, the residual per-cast write.
                $recordSpecs[] = [
                    'kind'  => 'vote',
                    'title' => sprintf('Vote cast on %s — yes', $fresh->vote_type),
                    'body'  => null,
                    'attrs' => [
                        'actor_user_id'   => (string) $member->user_id,
                        'jurisdiction_id' => (string) $fresh->jurisdiction_id,
                        'legislature_id'  => $fresh->legislature_id !== null ? (string) $fresh->legislature_id : null,
                        'via_form'        => $viaForm,
                        'subject_type'    => 'chamber_vote',
                        'subject_id'      => (string) $fresh->id,
                    ],
                ];
            }

            $recordIds = $this->records->publishMany($recordSpecs);

            $now = now();
            $rows = [];
            foreach ($toCast as $i => $tc) {
                $rows[] = [
                    'id'               => (string) Str::uuid7(),
                    'vote_id'          => $fresh->id,
                    'member_id'        => $tc['member']->id,
                    'lane'             => $tc['lane'],
                    'value'            => VoteCast::VALUE_YES,
                    'rankings'         => null,
                    'explanation'      => null,
                    'cast_via_form'    => $viaForm,
                    'public_record_id' => $recordIds[$i],
                    'is_tiebreak'      => false,
                    'cast_at'          => $now,
                ];
            }

            if ($rows !== []) {
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('vote_casts')->insert($chunk);
                }
                foreach ($laneCounts as $lane => $count) {
                    ChamberVoteTally::query()->where('vote_id', $fresh->id)->where('lane', $lane)
                        ->increment('yes', $count);
                }
                $this->markPresent($fresh, array_map(fn (array $tc) => (string) $tc['member']->id, $toCast), $viaForm);
            }

            // Auto-close at full participation — the SAME expected as cast():
            // yes/no excludes the Speaker from the denominator.
            $expected = $fresh->serving_snapshot;
            if ($speakerId !== null && $this->memberBelongsToBody($fresh, (string) $speakerId)) {
                $expected -= 1;
            }
            if (VoteCast::query()->where('vote_id', $fresh->id)->where('is_tiebreak', false)->count() >= $expected) {
                $this->close($fresh);
            }

            return count($rows);
        };

        return DB::transactionLevel() > 0 ? $run() : DB::transaction($run);
    }

    // =========================================================================
    // castBoardSeat — Phase D (D-O8: body_type='board' votes)
    // =========================================================================

    /**
     * Record one BOARD SEAT's public vote on a body_type='board' chamber
     * vote (the joint-chair RCV and board yes/no business — Art. III §6).
     * Identical discipline to cast(): one transaction, immutable cast row
     * (vote_casts.board_seat_id — the D-O8 XOR), lane counter, public
     * record, auto-close at full participation. No Speaker logic — boards
     * have no presiding neutrality rule; every seated seat casts.
     *
     * Organization chair participation files F-ORG-010. Existing system
     * callers may retain WF-ORG-05; public records distinguish the canonical
     * form from the workflow that the vote belongs to.
     */
    public function castBoardSeat(
        ChamberVote $vote,
        \App\Models\BoardSeat $seat,
        ?string $value,
        ?array $rankings = null,
        ?string $explanation = null,
        string $viaForm = 'WF-ORG-05',
    ): VoteCast {
        $run = function () use ($vote, $seat, $value, $rankings, $explanation, $viaForm): VoteCast {
            $fresh = ChamberVote::query()->whereKey($vote->id)->lockForUpdate()->firstOrFail();

            if ($fresh->status !== ChamberVote::STATUS_OPEN) {
                throw new ConstitutionalViolation(__('Vote :id is not open (status: :status).', ['id' => $fresh->id, 'status' => $fresh->status]),
                    'Art. III §6'
                );
            }

            if ($fresh->body_type !== ChamberVote::BODY_BOARD) {
                throw new ConstitutionalViolation(__('Board-seat casts belong to board votes. Chamber members cast through their member row.'),
                    'Art. III §6 · as implemented'
                );
            }

            if ((string) $seat->board_id !== (string) $fresh->body_id
                || $seat->status !== \App\Models\BoardSeat::STATUS_SEATED) {
                throw new ConstitutionalViolation(__('Only currently SEATED members of this board may cast on its votes.'),
                    'Art. III §6'
                );
            }

            // Method/value pairing — identical to cast().
            if ($fresh->vote_method === ChamberVote::METHOD_YES_NO) {
                if (! in_array($value, [VoteCast::VALUE_YES, VoteCast::VALUE_NO, VoteCast::VALUE_ABSTAIN], true) || $rankings !== null) {
                    throw new ConstitutionalViolation(__('A yes/no vote takes exactly one of yes|no|abstain (no rankings).'),
                        'Art. III §6 · as implemented'
                    );
                }
            } else {
                if ($value !== null || ! is_array($rankings) || $rankings === []) {
                    throw new ConstitutionalViolation(__('A ranked vote takes a non-empty ranking list (no yes/no value).'),
                        'Art. III §6 · as implemented'
                    );
                }
                $rankings = array_values(array_map('strval', $rankings));
            }

            if (VoteCast::query()->where('vote_id', $fresh->id)->where('board_seat_id', $seat->id)->exists()) {
                throw new ConstitutionalViolation(__('This seat has already cast on this vote. Casts are immutable (the record is the record).'),
                    'Art. III §6 · as implemented'
                );
            }

            // Board votes are governance acts — PUBLIC, like every chamber
            // cast (the exact opposite of ballots). Published first so the id
            // rides the INSERT (2026-09-07 perf, no per-cast second UPDATE).
            $record = $this->records->publish(
                kind: 'vote',
                title: sprintf(
                    'Board vote cast on %s: %s',
                    $fresh->vote_type,
                    $fresh->vote_method === ChamberVote::METHOD_YES_NO ? $value : 'ranked ballot'
                ),
                body: $explanation,
                attrs: [
                    'actor_user_id'   => $seat->holder_user_id !== null ? (string) $seat->holder_user_id : null,
                    'jurisdiction_id' => (string) $fresh->jurisdiction_id,
                    'via_form'        => str_starts_with($viaForm, 'F-') ? $viaForm : null,
                    'via_workflow'    => str_starts_with($viaForm, 'WF-') ? $viaForm : 'WF-ORG-05',
                    'subject_type'    => 'chamber_vote',
                    'subject_id'      => (string) $fresh->id,
                ],
            );

            $cast = VoteCast::create([
                'vote_id'          => $fresh->id,
                'member_id'        => null,
                'board_seat_id'    => $seat->id,
                'lane'             => ChamberVoteTally::LANE_ALL,
                'value'            => $value,
                'rankings'         => $rankings,
                'explanation'      => $explanation,
                'cast_via_form'    => $viaForm,
                'public_record_id' => $record->id,
                'cast_at'          => now(),
            ]);

            if ($fresh->vote_method === ChamberVote::METHOD_YES_NO) {
                ChamberVoteTally::query()
                    ->where('vote_id', $fresh->id)
                    ->where('lane', ChamberVoteTally::LANE_ALL)
                    ->increment($value);
            }

            // Auto-close at full participation (every seated seat cast).
            if (VoteCast::query()->where('vote_id', $fresh->id)->where('is_tiebreak', false)->count() >= $fresh->serving_snapshot) {
                $this->close($fresh);
            }

            return $cast;
        };

        return DB::transactionLevel() > 0 ? $run() : DB::transaction($run);
    }

    /**
     * Synthetic full-board participation, equivalent to successive castBoardSeat
     * calls with the same ranking. The vote and current roster remain locked;
     * existing immutable casts are retained, and the real RCV closer decides.
     */
    public function castRemainingBoardRankings(ChamberVote $vote, array $rankings, string $explanation, string $viaForm): int
    {
        $run = function () use ($vote, $rankings, $explanation, $viaForm): int {
            $fresh = ChamberVote::whereKey($vote->id)->lockForUpdate()->firstOrFail();
            if ($fresh->status !== ChamberVote::STATUS_OPEN || $fresh->body_type !== ChamberVote::BODY_BOARD
                || $fresh->vote_method !== ChamberVote::METHOD_RCV || $rankings === []) {
                throw new ConstitutionalViolation(__('An open ranked board vote is required.'), 'Art. III §6');
            }
            $seats = \App\Models\BoardSeat::where('board_id', $fresh->body_id)->seated()->orderBy('id')->lockForUpdate()->get();
            if ($seats->count() !== (int) $fresh->serving_snapshot || $seats->contains(fn ($s) => $s->holder_user_id === null)) {
                throw new ConstitutionalViolation(__('The current seated board must match the vote electorate.'), 'Art. III §6');
            }
            $casts = VoteCast::where('vote_id', $fresh->id)->get(['board_seat_id', 'is_tiebreak']);
            $existing = $casts->pluck('board_seat_id')->all();
            $missing = $seats->reject(fn ($s) => in_array($s->id, $existing, true))->values();
            $records = [];
            foreach ($missing as $seat) {
                $records[] = ['kind' => 'vote', 'title' => sprintf('Board vote cast on %s — ranked ballot', $fresh->vote_type),
                    'body' => $explanation, 'attrs' => ['actor_user_id' => (string) $seat->holder_user_id,
                        'jurisdiction_id' => (string) $fresh->jurisdiction_id,
                        'via_form' => str_starts_with($viaForm, 'F-') ? $viaForm : null,
                        'via_workflow' => str_starts_with($viaForm, 'WF-') ? $viaForm : 'WF-ORG-05',
                        'subject_type' => 'chamber_vote', 'subject_id' => (string) $fresh->id]];
            }
            $recordIds = $this->records->publishMany($records);
            $rows = []; $now = now();
            foreach ($missing as $i => $seat) {
                $rows[] = ['id' => (string) Str::uuid7(), 'vote_id' => $fresh->id, 'member_id' => null, 'board_seat_id' => $seat->id,
                    'lane' => ChamberVoteTally::LANE_ALL, 'value' => null, 'rankings' => json_encode(array_values(array_map('strval', $rankings)), JSON_THROW_ON_ERROR),
                    'explanation' => $explanation, 'cast_via_form' => $viaForm, 'public_record_id' => $recordIds[$i], 'cast_at' => $now];
            }
            foreach (array_chunk($rows, 500) as $chunk) { DB::table('vote_casts')->insert($chunk); }
            if ($casts->where('is_tiebreak', false)->count() + $missing->count() >= (int) $fresh->serving_snapshot) { $this->close($fresh); }
            return $missing->count();
        };
        return DB::transactionLevel() > 0 ? $run() : DB::transaction($run);
    }

    // =========================================================================
    // close
    // =========================================================================

    /**
     * Close the vote: per-lane presence + quorum + threshold, outcome =
     * dual agreement across ALL lanes, votable side-effects in the same
     * transaction. Absence/abstention semantics are hardened in
     * laneResult() — the denominator is `serving`, full stop. A member who
     * voted is present (presenceFor), so a vote that every member casts on
     * always meets quorum.
     */
    public function close(ChamberVote $vote, ?LegislatureMember $closer = null, ?string $closedBy = null): ChamberVote
    {
        $run = function () use ($vote, $closedBy, $closer): ChamberVote {
            $fresh = ChamberVote::query()->whereKey($vote->id)->lockForUpdate()->firstOrFail();

            if ($fresh->status !== ChamberVote::STATUS_OPEN) {
                return $fresh->load('tallies'); // idempotent
            }

            if ($fresh->vote_method === ChamberVote::METHOD_RCV) {
                return $this->closeRcv($fresh, $closedBy);
            }

            $laneResults = [];

            foreach ($fresh->tallies()->lockForUpdate()->get() as $tally) {
                $present = $this->presenceFor($fresh, $tally->lane);

                $result = self::laneResult(
                    serving: $tally->serving,
                    quorumRequired: $tally->quorum_required,
                    requiredYes: $tally->required_yes,
                    present: $present,
                    yes: $tally->yes,
                    no: $tally->no,
                );

                $tally->forceFill([
                    'present' => $present,
                    'quorate' => $result['quorate'],
                    'passed'  => $result['passed'],
                ])->save();

                $laneResults[$tally->lane] = $result + [
                    'yes' => $tally->yes, 'no' => $tally->no, 'abstain' => $tally->abstain,
                    'serving' => $tally->serving, 'quorum_required' => $tally->quorum_required,
                    'required_yes' => $tally->required_yes, 'present' => $present,
                ];
            }

            $outcome = self::voteOutcome($laneResults);

            $fresh->forceFill([
                'status'     => ChamberVote::STATUS_CLOSED,
                'outcome'    => $outcome,
                'decided_at' => now(),
            ])->save();

            $failingLanes = array_keys(array_filter($laneResults, fn (array $r) => ! $r['passed']));

            // WHY each failing lane failed, not just that it did. An empty
            // chamber is not a rejection, and the record should never let the
            // two read the same — see laneFailureReason().
            $failureReasons = [];

            foreach ($failingLanes as $lane) {
                $failureReasons[$lane] = self::laneFailureReason($laneResults[$lane], $lane);
            }

            $this->audit->append(
                module: 'legislature',
                event: 'vote.closed',
                payload: [
                    'vote_id'       => $fresh->id,
                    'vote_type'     => $fresh->vote_type,
                    'stage'         => $fresh->stage,
                    'outcome'       => $outcome,
                    'lanes'         => array_map(
                        fn (string $lane) => ['lane' => $lane] + $laneResults[$lane],
                        array_keys($laneResults)
                    ),
                    'failing_lanes' => $outcome === ChamberVote::OUTCOME_ADOPTED ? [] : $failingLanes,
                    'why'           => $outcome === ChamberVote::OUTCOME_ADOPTED ? [] : $failureReasons,
                ] + ($closedBy !== null ? ['closed_by' => $closedBy] : [])
                  + ($closer !== null ? ['closed_by_member_id' => (string) $closer->id] : []),
                ref: 'WF-LEG-06',
                jurisdictionId: (string) $fresh->jurisdiction_id,
            );

            if ($outcome !== ChamberVote::OUTCOME_TIED) {
                $this->dispatchVotableEffects($fresh, $outcome);
            }

            return $fresh->load('tallies');
        };

        return DB::transactionLevel() > 0 ? $run() : DB::transaction($run);
    }

    // =========================================================================
    // The closing time (ruling floor-vote-closing, operator 2026-12-19)
    // =========================================================================

    /**
     * The hours a floor vote of this place stays open: the amendable setting, held inside
     * the PROTECTED range. A guide or a page that states the number reads it here.
     */
    public function closingHours(string $jurisdictionId): int
    {
        return $this->closingHoursFor(ChamberVote::BODY_LEGISLATURE, $jurisdictionId);
    }

    /** The setting that holds the hours a vote of this kind of body stays open. */
    public static function closingSettingFor(string $bodyType): string
    {
        return $bodyType === ChamberVote::BODY_LEGISLATURE ? self::CLOSING_SETTING : self::BODY_CLOSING_SETTING;
    }

    /**
     * The hours a vote of this kind of body stays open in this place: the floor vote setting for
     * a legislature, the body vote setting for a committee, a board, an organization or a
     * household. A body with no place (a household) takes the default.
     */
    public function closingHoursFor(string $bodyType, ?string $jurisdictionId): int
    {
        $setting = self::closingSettingFor($bodyType);
        $default = $setting === self::CLOSING_SETTING ? self::CLOSING_DEFAULT_HOURS : self::BODY_CLOSING_DEFAULT_HOURS;
        $bounds = ConstitutionalValidator::SETTING_BOUNDS[$setting];
        $hours = $jurisdictionId === null || $jurisdictionId === ''
            ? $default
            : $this->settings->resolveInt($jurisdictionId, $setting, $default);

        return max((int) $bounds['min'], min((int) $bounds['max'], $hours));
    }

    /**
     * The closing time of a new vote. A floor vote (a vote of the whole legislature) always has
     * one: the time asked for when the vote is opened (the Speaker's act), or the opening time
     * plus the setting. A time asked for must lie inside the range of the setting, counted from
     * the opening, so nobody can close a vote at once or keep it open without end. A vote of a
     * committee or a board has one too (ruling vote-closing-committee-board): the time its
     * caller gives, inside the range of the body vote setting, or the opening time plus that
     * setting. No vote of any body opens with no closing time.
     */
    private function closingTime(string $bodyType, string $jurisdictionId, \Carbon\CarbonInterface $openedAt, ?DateTimeInterface $asked): \Carbon\CarbonInterface
    {
        if ($asked === null) {
            return $openedAt->copy()->addHours($this->closingHoursFor($bodyType, $jurisdictionId));
        }

        $bounds = ConstitutionalValidator::SETTING_BOUNDS[self::closingSettingFor($bodyType)];
        $at = \Illuminate\Support\Carbon::instance($asked);

        if ($at->lessThan($openedAt->copy()->addHours((int) $bounds['min']))
            || $at->greaterThan($openedAt->copy()->addHours((int) $bounds['max']))) {
            throw new ConstitutionalViolation(
                $bodyType === ChamberVote::BODY_LEGISLATURE
                    ? trans_choice('{1} The closing time of a floor vote is from :min to :max hour after the vote opens.|[2,*] The closing time of a floor vote is from :min to :max hours after the vote opens.', (int) $bounds['max'], ['min' => (int) $bounds['min'], 'max' => (int) $bounds['max']])
                    : trans_choice('{1} The closing time of this vote is from :min to :max hour after the vote opens.|[2,*] The closing time of this vote is from :min to :max hours after the vote opens.', (int) $bounds['max'], ['min' => (int) $bounds['min'], 'max' => (int) $bounds['max']]),
                $bounds['citation']
            );
        }

        $this->assertInsideAdoptedHours($bodyType, $jurisdictionId, $openedAt, $at);

        return $at;
    }

    /**
     * W-0938 (ruling floor-vote-closing): "set by the Speaker, or by the legislature in its rules
     * if it votes on that." The hours of a floor vote that the legislature adopted by its own act
     * (F-LEG-031, recorded in jurisdiction_own_settings for its place), or null when it adopted
     * none. One read of one row by its unique pair. A place that adopted nothing leaves the
     * Speaker the range of the setting.
     */
    public function adoptedClosingHours(?string $jurisdictionId): ?int
    {
        if ($jurisdictionId === null || $jurisdictionId === '' || ! \App\Services\Settings\SettingReach::active()) {
            return null;
        }

        $adopted = DB::table(\App\Services\Settings\SettingReach::TABLE)
            ->where('jurisdiction_id', $jurisdictionId)
            ->where('setting_key', self::CLOSING_SETTING)
            ->exists();

        return $adopted ? $this->closingHours($jurisdictionId) : null;
    }

    /** A closing time the Speaker asks for is at most the hours the legislature adopted. */
    private function assertInsideAdoptedHours(string $bodyType, ?string $jurisdictionId, \Carbon\CarbonInterface $openedAt, \Carbon\CarbonInterface $at): void
    {
        if ($bodyType !== ChamberVote::BODY_LEGISLATURE) {
            return;
        }

        $hours = $this->adoptedClosingHours($jurisdictionId);
        if ($hours !== null && $at->greaterThan($openedAt->copy()->addHours($hours))) {
            throw new ConstitutionalViolation(
                trans_choice('{1} The legislature adopted floor votes of :hours hours. A closing time later than :hours hour after the vote opens is refused.|[2,*] The legislature adopted floor votes of :hours hours. A closing time later than :hours hours after the vote opens is refused.', (int) $hours, ['hours' => $hours]),
                'Art. II §2 · as implemented'
            );
        }
    }

    /**
     * Votes opened before every vote had a closing time: each open vote with none gets its
     * opening time plus the hours of its body, a bounded chunk at each sweep of the clock
     * (CloseDueChamberVotesJob). A vote whose time is then past closes in the same sweep.
     *
     * @return int the votes given a closing time
     */
    public function giveMissingClosingTimes(int $limit): int
    {
        $done = 0;
        $rows = ChamberVote::query()->where('status', ChamberVote::STATUS_OPEN)->whereNull('closes_at')
            ->orderBy('id')->limit(max(1, $limit))->get(['id', 'body_type', 'jurisdiction_id', 'opened_at', 'created_at']);

        foreach ($rows as $row) {
            $from = $row->opened_at ?? $row->created_at ?? now();
            $done += ChamberVote::query()->whereKey($row->id)->whereNull('closes_at')->update([
                'closes_at' => \Illuminate\Support\Carbon::parse($from)->addHours($this->closingHoursFor((string) $row->body_type, $row->jurisdiction_id !== null ? (string) $row->jurisdiction_id : null)),
            ]);
        }

        return $done;
    }

    /** Whether the closing time of the vote has passed. A vote with no closing time has none to pass. */
    public static function closingTimePassed(ChamberVote $vote): bool
    {
        return $vote->closes_at !== null && now()->greaterThan($vote->closes_at);
    }

    /**
     * Whether every member able to vote has voted: the count the casts close a vote on. On a
     * yes/no vote the Speaker cannot cast, so the count leaves the Speaker out.
     */
    public function everyMemberHasVoted(ChamberVote $vote): bool
    {
        return $this->votesLeft($vote) === 0;
    }

    /** The members able to vote who have not voted yet. */
    public function votesLeft(ChamberVote $vote): int
    {
        $expected = (int) $vote->serving_snapshot;

        if ($vote->vote_method === ChamberVote::METHOD_YES_NO && $vote->legislature_id !== null) {
            $speakerId = Legislature::query()->whereKey($vote->legislature_id)->value('speaker_id');

            if ($speakerId !== null && $this->memberBelongsToBody($vote, (string) $speakerId)) {
                $expected -= 1;
            }
        }

        $cast = VoteCast::query()->where('vote_id', $vote->id)->where('is_tiebreak', false)->count();

        return max(0, $expected - $cast);
    }

    /**
     * Close a vote that is due: its closing time has passed, or every member able to vote has
     * voted. The outcome is the rule of close(): quorum and the yes votes needed are of ALL
     * serving members, so a member who did not vote counts as a no. Returns null when the vote
     * is not open or not due (nothing changes). Called by the clock (CLK-23) and by the
     * Speaker's act (F-SPK-012). Safe to call again: a closed vote is left as it is.
     */
    public function closeDue(ChamberVote $vote, string $closedBy, ?LegislatureMember $closer = null): ?ChamberVote
    {
        $run = function () use ($vote, $closedBy, $closer): ?ChamberVote {
            $fresh = ChamberVote::query()->whereKey($vote->id)->lockForUpdate()->first();

            if ($fresh === null || $fresh->status !== ChamberVote::STATUS_OPEN) {
                return null;
            }

            if (! self::closingTimePassed($fresh) && ! $this->everyMemberHasVoted($fresh)) {
                return null;
            }

            return $this->close($fresh, $closer, $closedBy);
        };

        return DB::transactionLevel() > 0 ? $run() : DB::transaction($run);
    }

    // =========================================================================
    // End or move an open vote (ruling speaker-early-close, operator 2026-12-19, night)
    // =========================================================================

    /**
     * The power of the Speaker over an open floor vote in this place: 2 ends or moves it (the
     * default), 1 moves its closing time only, 0 none. The legislature changes it by the
     * setting-change act (F-LEG-031). A vote of the legislature keeps the power in every case.
     */
    public function speakerPower(string $jurisdictionId): int
    {
        $power = $this->settings->resolveInt($jurisdictionId, self::SPEAKER_POWER_SETTING, self::SPEAKER_POWER_END_AND_MOVE);

        return max(self::SPEAKER_POWER_NONE, min(self::SPEAKER_POWER_END_AND_MOVE, $power));
    }

    /**
     * End an open vote now, before its closing time. The outcome is the one rule of close():
     * quorum and the yes votes needed are of ALL serving members, so a member who did not vote
     * counts as a no. Returns null when the vote is not open. The caller holds the authority:
     * the Speaker's act (F-SPK-012) or an adopted motion of the legislature.
     */
    public function endNow(ChamberVote $vote, string $closedBy, ?LegislatureMember $closer = null): ?ChamberVote
    {
        $run = function () use ($vote, $closedBy, $closer): ?ChamberVote {
            $fresh = ChamberVote::query()->whereKey($vote->id)->lockForUpdate()->first();

            if ($fresh === null || $fresh->status !== ChamberVote::STATUS_OPEN) {
                return null;
            }

            return $this->close($fresh, $closer, $closedBy);
        };

        return DB::transactionLevel() > 0 ? $run() : DB::transaction($run);
    }

    /**
     * Set a new closing time for an open vote. The new time is later than now and at most the
     * top of the range of the setting, counted from the opening of the vote, so no act keeps a
     * vote open without end. The record names who moved it, the old time and the new time.
     */
    public function moveClosingTime(ChamberVote $vote, DateTimeInterface $to, string $movedBy, ?LegislatureMember $mover = null): ChamberVote
    {
        $run = function () use ($vote, $to, $movedBy, $mover): ChamberVote {
            $fresh = ChamberVote::query()->whereKey($vote->id)->lockForUpdate()->firstOrFail();

            if ($fresh->status !== ChamberVote::STATUS_OPEN) {
                throw new ConstitutionalViolation(__('This vote is closed already.'), 'Art. II §2 · as implemented');
            }

            $bounds = ConstitutionalValidator::SETTING_BOUNDS[self::closingSettingFor((string) $fresh->body_type)];
            $at = \Illuminate\Support\Carbon::instance($to);
            $last = $fresh->opened_at->copy()->addHours((int) $bounds['max']);

            if (! $at->greaterThan(now()) || $at->greaterThan($last)) {
                throw new ConstitutionalViolation(
                    trans_choice('{1} The new closing time of this vote is later than now and at most :max hour after the vote opened.|[2,*] The new closing time of this vote is later than now and at most :max hours after the vote opened.', (int) $bounds['max'], ['max' => (int) $bounds['max']]),
                    $bounds['citation']
                );
            }

            // The Speaker's act moves the time inside the hours the legislature adopted. A vote
            // of the legislature itself (an adopted motion) is the legislature's own word.
            if ($movedBy === 'F-SPK-012') {
                $this->assertInsideAdoptedHours((string) $fresh->body_type, $fresh->jurisdiction_id !== null ? (string) $fresh->jurisdiction_id : null, $fresh->opened_at, $at);
            }

            $from = $fresh->closes_at;
            $fresh->forceFill(['closes_at' => $at])->save();

            $this->audit->append(
                module: 'legislature',
                event: 'vote.closing_moved',
                payload: [
                    'vote_id'   => (string) $fresh->id,
                    'from'      => $from?->format(DateTimeInterface::ATOM),
                    'to'        => $at->format(DateTimeInterface::ATOM),
                    'moved_by'  => $movedBy,
                    'moved_at'  => now()->format(DateTimeInterface::ATOM),
                ] + ($mover !== null ? ['moved_by_member_id' => (string) $mover->id] : []),
                ref: 'WF-LEG-06',
                jurisdictionId: (string) $fresh->jurisdiction_id,
            );

            return $fresh;
        };

        return DB::transactionLevel() > 0 ? $run() : DB::transaction($run);
    }

    /** A cast after the closing time is refused: the vote closes with the votes already cast. */
    private function assertBeforeClosingTime(ChamberVote $vote): void
    {
        if (self::closingTimePassed($vote)) {
            throw new ConstitutionalViolation(
                __('The closing time of this vote has passed. The vote closes with the votes already cast.'),
                'Art. II §2 · as implemented'
            );
        }
    }

    /**
     * Ruling committee-vote-needs-meeting (operator, 2026-12-19): a committee vote is cast only
     * while a meeting of that committee is open. The chair opens one, also only for the vote
     * (F-CHR-005).
     */
    private function assertCommitteeMeetingOpen(ChamberVote $vote): void
    {
        if ($vote->body_type !== ChamberVote::BODY_COMMITTEE) {
            return;
        }

        if (! self::committeeMeetingOpen((string) $vote->body_id)) {
            throw new ConstitutionalViolation(
                __('No meeting of this committee is open. A committee vote is cast in an open meeting. The chair opens a meeting on the committee page.'),
                'Art. II §4 · as implemented'
            );
        }
    }

    /** Whether a meeting of the committee is open now. The pages and guides read the rule here. */
    public static function committeeMeetingOpen(string $committeeId): bool
    {
        return \App\Models\CommitteeMeeting::query()
            ->where('committee_id', $committeeId)
            ->where('status', \App\Models\CommitteeMeeting::STATUS_OPEN)
            ->exists();
    }

    // =========================================================================
    // tiebreak — F-SPK-004 seam (the chamber-ops handler calls this)
    // =========================================================================

    /**
     * The ONLY speaker vote (Art. II §3). Guards: the vote closed `tied`;
     * a single vote can actually resolve it (structurally majority-basis
     * only — a supermajority tie is unbreakable by one vote and the form
     * is rejected with citation); the actor is the chamber's Speaker.
     * Bicameral: applies only to the lane matching the Speaker's own seat
     * kind (one person, one vote — flagged interpretation, q-ledger
     * candidate). Records the is_tiebreak cast and re-closes.
     */
    public function tiebreak(ChamberVote $vote, User $speaker, string $value, ?string $explanation = null): ChamberVote
    {
        $run = function () use ($vote, $speaker, $value, $explanation): ChamberVote {
            $fresh = ChamberVote::query()->whereKey($vote->id)->lockForUpdate()->firstOrFail();

            if ($fresh->status !== ChamberVote::STATUS_CLOSED || $fresh->outcome !== ChamberVote::OUTCOME_TIED) {
                throw new ConstitutionalViolation(__('A tie-breaking vote may only be cast on a vote that closed tied.'),
                    'Art. II §3'
                );
            }

            if (! in_array($value, [VoteCast::VALUE_YES, VoteCast::VALUE_NO], true)) {
                throw new ConstitutionalViolation(__('A tie-breaking vote is yes or no.'),
                    'Art. II §3'
                );
            }

            if ($fresh->threshold_basis === ChamberVote::BASIS_SUPERMAJORITY) {
                throw new ConstitutionalViolation(__('A supermajority tie is unbreakable by a single vote. The tie-break never manufactures a supermajority.'),
                    'Art. II §3 · Art. VII'
                );
            }

            $legislature = Legislature::query()->findOrFail($fresh->legislature_id);

            $speakerMember = LegislatureMember::query()
                ->whereKey($legislature->speaker_id)
                ->whereIn('status', LegislatureMember::CURRENT_STATUSES)
                ->first();

            if ($speakerMember === null || (string) $speakerMember->user_id !== (string) $speaker->getKey()) {
                throw new ConstitutionalViolation(__('Only the chamber\'s Speaker may cast the tie-breaking vote.'),
                    'Art. II §3'
                );
            }

            // Lane scope: the Speaker's own seat kind (bicameral) or 'all'.
            $lane = $fresh->bicameral ? $speakerMember->seatKind() : ChamberVoteTally::LANE_ALL;

            $tally = $fresh->tallies()->where('lane', $lane)->lockForUpdate()->first();

            if ($tally === null || ! ($tally->yes === $tally->no && $tally->yes === $tally->required_yes - 1)) {
                throw new ConstitutionalViolation(__('The :lane lane is not in a resolvable tie state for the Speaker\'s vote.', ['lane' => $lane]),
                    'Art. II §3'
                );
            }

            $record = $this->records->publish(
                kind: 'vote',
                title: "Speaker tie-breaking vote: {$value}",
                body: $explanation,
                attrs: [
                    'actor_user_id'   => (string) $speakerMember->user_id,
                    'jurisdiction_id' => (string) $fresh->jurisdiction_id,
                    'legislature_id'  => (string) $fresh->legislature_id,
                    'via_form'        => 'F-SPK-004',
                    'subject_type'    => 'chamber_vote',
                    'subject_id'      => (string) $fresh->id,
                ],
            );

            $cast = VoteCast::create([
                'vote_id'          => $fresh->id,
                'member_id'        => $speakerMember->id,
                'lane'             => $lane,
                'value'            => $value,
                'explanation'      => $explanation,
                'is_tiebreak'      => true,
                'cast_via_form'    => 'F-SPK-004',
                'public_record_id' => $record->id,
                'cast_at'          => now(),
            ]);

            $tally->increment($value);
            $this->markPresent($fresh, [(string) $speakerMember->id], 'F-SPK-004');

            // Re-close: recompute every lane against the UNCHANGED peg
            // thresholds (no special outcome math).
            $laneResults = [];
            foreach ($fresh->tallies()->get() as $t) {
                $result = self::laneResult(
                    serving: $t->serving,
                    quorumRequired: $t->quorum_required,
                    requiredYes: $t->required_yes,
                    present: $t->present ?? ($t->yes + $t->no + $t->abstain),
                    yes: $t->yes,
                    no: $t->no,
                );
                $t->forceFill(['quorate' => $result['quorate'], 'passed' => $result['passed']])->save();
                $laneResults[$t->lane] = $result;
            }

            $outcome = self::voteOutcome($laneResults);

            // A tie-break is terminal: a still-tied lane after the Speaker's
            // one vote (impossible arithmetically) or any failing lane fails.
            if ($outcome === ChamberVote::OUTCOME_TIED) {
                $outcome = ChamberVote::OUTCOME_FAILED;
            }

            $fresh->forceFill([
                'outcome'          => $outcome,
                'speaker_tiebreak' => true,
                'decided_at'       => now(),
            ])->save();

            $this->audit->append(
                module: 'legislature',
                event: 'vote.tiebreak',
                payload: [
                    'vote_id' => $fresh->id,
                    'lane'    => $lane,
                    'value'   => $value,
                    'outcome' => $outcome,
                ],
                ref: 'F-SPK-004',
                actorId: (string) $speakerMember->user_id,
                jurisdictionId: (string) $fresh->jurisdiction_id,
            );

            $this->dispatchVotableEffects($fresh, $outcome);

            return $fresh->load('tallies');
        };

        return DB::transactionLevel() > 0 ? $run() : DB::transaction($run);
    }

    // =========================================================================
    // PURE constitutional math — pinned DB-free by the constitutional suite
    // =========================================================================

    /**
     * Per-lane threshold snapshot. DELEGATES to the PROTECTED functions —
     * the only place the vote engine touches threshold arithmetic.
     *
     * @return array{serving: int, quorum_required: int, required_yes: int}
     */
    public static function laneThresholds(int $serving, string $basis, int $numerator = 2, int $denominator = 3): array
    {
        $quorum = ConstitutionalValidator::quorum($serving);

        $requiredYes = $basis === ChamberVote::BASIS_SUPERMAJORITY
            ? ConstitutionalValidator::supermajority($serving, $numerator, $denominator)
            : $quorum;

        return [
            'serving'         => $serving,
            'quorum_required' => $quorum,
            'required_yes'    => $requiredYes,
        ];
    }

    /**
     * Lane plan for a body (pure given the counts): bicameral chambers
     * vote in exactly two kind lanes; everything else in one 'all' lane.
     *
     * @param  array{type_a?: int, type_b?: int, all?: int}  $servingByKind
     * @return array<string, int> lane => serving
     */
    public static function lanePlan(bool $bicameral, array $servingByKind): array
    {
        if (! $bicameral) {
            return [ChamberVoteTally::LANE_ALL => (int) ($servingByKind['all']
                ?? array_sum($servingByKind))];
        }

        return [
            ChamberVoteTally::LANE_TYPE_A => (int) ($servingByKind['type_a'] ?? 0),
            ChamberVoteTally::LANE_TYPE_B => (int) ($servingByKind['type_b'] ?? 0),
        ];
    }

    /**
     * One lane's result. HARDENED: `passed` compares yes against the
     * serving-denominated required_yes — `present` feeds ONLY the quorum
     * gate; an absent or abstaining member is arithmetically identical to
     * a no. The outcome can never be computed from present.
     *
     * @return array{quorate: bool, passed: bool, tie_state: bool}
     */
    public static function laneResult(
        int $serving,
        int $quorumRequired,
        int $requiredYes,
        int $present,
        int $yes,
        int $no,
    ): array {
        $quorate = $present >= $quorumRequired;
        $passed  = $quorate && $yes >= $requiredYes;

        // Resolvable tie: one more yes would pass (and quorum holds) —
        // the F-SPK-004 window. Anything else that misses the threshold
        // is a plain failure.
        $tieState = $quorate && ! $passed && $yes === $no && $yes === $requiredYes - 1;

        return ['quorate' => $quorate, 'passed' => $passed, 'tie_state' => $tieState];
    }

    /**
     * WHY a lane did not pass, in words a person can act on.
     *
     * "The vote did not carry" is true of every failure and useful for none of
     * them. The three causes need different responses, and one of them is not
     * a rejection at all:
     *
     *   NO MEMBERS  — the chamber is empty. Nobody refused anything; there is
     *                 nobody there. The answer is an election, not another vote.
     *   NO QUORUM   — enough members exist, too few took part.
     *   VOTED DOWN  — the chamber met, considered it, and said no. The only
     *                 one of the three that is actually a decision.
     *
     * This matters most at exactly the moment it is least obvious. On a freshly
     * launched node, activation DECLARES a second chamber's seats but only an
     * election FILLS them, so every bicameral act correctly refuses until a
     * community holds one. Without this distinction that reads as a broken
     * launch, and it has already cost real diagnosis time once: an act-numbering
     * collision surfaced as "the bicameral vote is refusing to pass" and was
     * investigated as a constitutional failure.
     *
     * Pure and DB-free so it can be pinned, and so the same words appear
     * wherever a failure is reported.
     *
     * @param  array{serving:int, quorate:bool, passed:bool, present?:int, yes?:int, required_yes?:int}  $lane
     * @return array{code:string, message:string}
     */
    public static function laneFailureReason(array $lane, string $laneName = 'all'): array
    {
        $chamber = match ($laneName) {
            ChamberVoteTally::LANE_TYPE_A => __('The first chamber'),
            ChamberVoteTally::LANE_TYPE_B => __('The second chamber'),
            default                       => __('The chamber'),
        };

        if ((int) ($lane['serving'] ?? 0) < 1) {
            return [
                'code'    => 'no_members',
                'message' => __(':chamber has no members yet: hold an election. Nothing was refused; there is nobody seated to consider it.', ['chamber' => $chamber]),
            ];
        }

        if (! ($lane['quorate'] ?? false)) {
            return [
                'code'    => 'no_quorum',
                'message' => trans_choice('{1} :chamber did not reach quorum: :present of :serving serving member took part.|[2,*] :chamber did not reach quorum: :present of :serving serving members took part.', (int) $lane['serving'], ['chamber' => $chamber, 'present' => (int) ($lane['present'] ?? 0), 'serving' => (int) $lane['serving']]),
            ];
        }

        return [
            'code'    => 'voted_down',
            'message' => __(':chamber considered it and did not agree: :yes yes of :required_yes needed.', ['chamber' => $chamber, 'yes' => (int) ($lane['yes'] ?? 0), 'required_yes' => (int) ($lane['required_yes'] ?? 0)]),
        ];
    }

    /**
     * Dual agreement across lanes (q-ledger #q7): adopted iff EVERY lane
     * passed; tied iff nothing failed irrecoverably and at least one lane
     * sits in a resolvable tie; else failed.
     *
     * @param  array<string, array{quorate: bool, passed: bool, tie_state: bool}>  $laneResults
     */
    public static function voteOutcome(array $laneResults): string
    {
        if ($laneResults === []) {
            throw new InvalidArgumentException(__('A vote has at least one lane.'));
        }

        $allPassed = true;
        $anyTie    = false;

        foreach ($laneResults as $result) {
            if ($result['passed']) {
                continue;
            }

            $allPassed = false;

            if ($result['tie_state']) {
                $anyTie = true;
            } else {
                return ChamberVote::OUTCOME_FAILED; // irrecoverable lane
            }
        }

        if ($allPassed) {
            return ChamberVote::OUTCOME_ADOPTED;
        }

        return $anyTie ? ChamberVote::OUTCOME_TIED : ChamberVote::OUTCOME_FAILED;
    }

    /**
     * Speaker neutrality guard (Art. II §3), pure: the Speaker may not
     * cast on yes/no business except via F-SPK-004; constitutive RCV
     * elections are cast by all serving members, Speaker included.
     */
    public static function assertMemberMayCast(bool $isSpeaker, string $voteMethod, string $viaForm): void
    {
        if ($isSpeaker && $voteMethod === ChamberVote::METHOD_YES_NO && $viaForm !== 'F-SPK-004') {
            throw new ConstitutionalViolation(__('The Speaker votes only to break ties. They remain a serving member and stay in every denominator.'),
                'Art. II §3'
            );
        }
    }

    /** Registry lookup with existence check (boot-pinned by VoteTypeRegistryTest). */
    public static function voteTypeConfig(string $voteType): array
    {
        $config = config("constitution.vote_types.{$voteType}");

        if (! is_array($config)) {
            throw new InvalidArgumentException(__('Unknown vote type [:vote_type]: not in the 33-row registry.', ['vote_type' => $voteType]));
        }

        return $config;
    }

    /**
     * Lane Q2: the lanes a vote of this type on this body would open with NOW, and each lane's
     * serving count, quorum and yes votes needed. The same resolution open() snapshots (the body's
     * lanes per kind, the vote type's basis, the place's supermajority fraction), so a guide that
     * states these numbers reads them here and does no arithmetic of its own. A two-chamber body
     * answers two lanes (type_a, type_b); every other body one lane (all).
     *
     * @return array<string, array{serving: int, quorum_required: int, required_yes: int}> lane => thresholds
     */
    public function lanesFor(string $bodyType, string $bodyId, string $voteType): array
    {
        $config = self::voteTypeConfig($voteType);
        $basis = in_array($config['basis'], ['supermajority', 'rcv_supermajority'], true)
            ? ChamberVote::BASIS_SUPERMAJORITY
            : ChamberVote::BASIS_MAJORITY;
        [, $jurisdictionId, $laneCounts] = $this->resolveBody($bodyType, $bodyId, ($config['bicameral'] ?? 'n/a') === 'per_kind');

        return $this->thresholdsFor($jurisdictionId, $laneCounts, $basis);
    }

    // =========================================================================
    // Internals
    // =========================================================================

    /**
     * The thresholds of each lane, from the place's supermajority fraction.
     *
     * @param  array<string, int>  $laneCounts  lane => serving
     * @return array<string, array{serving: int, quorum_required: int, required_yes: int}>
     */
    private function thresholdsFor(string $jurisdictionId, array $laneCounts, string $thresholdBasis): array
    {
        $numerator   = $this->settings->resolveInt($jurisdictionId, 'supermajority_numerator', 2);
        $denominator = $this->settings->resolveInt($jurisdictionId, 'supermajority_denominator', 3);

        $lanes = [];
        foreach ($laneCounts as $lane => $serving) {
            $lanes[$lane] = self::laneThresholds((int) $serving, $thresholdBasis, $numerator, $denominator);
        }

        return $lanes;
    }

    /**
     * @return array{0: ?Legislature, 1: string, 2: array<string, int>}
     */
    private function resolveBody(string $bodyType, string $bodyId, bool $perKind = true): array
    {
        if ($bodyType === ChamberVote::BODY_LEGISLATURE) {
            $legislature = Legislature::query()->findOrFail($bodyId);

            $byKind = LegislatureMember::query()
                ->where('legislature_id', $legislature->id)
                ->whereIn('status', LegislatureMember::CURRENT_STATUSES)
                ->selectRaw('seat_type, count(*) as n')
                ->groupBy('seat_type')
                ->pluck('n', 'seat_type');

            $bicameral = $perKind && (int) $legislature->type_b_seats > 0;

            $lanes = self::lanePlan($bicameral, [
                'type_a' => (int) ($byKind['a'] ?? 0),
                'type_b' => (int) ($byKind['b'] ?? 0),
                'all'    => (int) $byKind->sum(),
            ]);

            return [$legislature, (string) $legislature->jurisdiction_id, $lanes];
        }

        if ($bodyType === ChamberVote::BODY_COMMITTEE) {
            $roster = $this->roster->laneCounts($bodyId);

            if (($roster['lanes'] ?? []) === [] || ($roster['legislature_id'] ?? null) === null) {
                throw new RuntimeException(
                    __('Committee [:body_id] is unknown to the bound CommitteeRoster: the chamber-ops committees substrate is not wired yet (NoopCommitteeRoster).', ['body_id' => $bodyId])
                );
            }

            $legislature = Legislature::query()->findOrFail($roster['legislature_id']);

            return [$legislature, (string) ($roster['jurisdiction_id'] ?? $legislature->jurisdiction_id), $roster['lanes']];
        }

        // Phase D (D-O8 — PHASE_D_DESIGN_organizations §C.3): board votes
        // run ONE 'all' lane over the SEATED board seats — owner-elected,
        // worker-elected, and governor seats all cast with equal votes
        // (Art. III §6 "chair elected jointly by entire board").
        // `legislature_id` stays NULL, as the chamber_votes migration
        // anticipated; jurisdiction resolves through the boardable.
        if ($bodyType === ChamberVote::BODY_BOARD) {
            $board = \App\Models\Board::query()->findOrFail($bodyId);

            $seated = \App\Models\BoardSeat::query()
                ->where('board_id', $board->id)
                ->where('status', \App\Models\BoardSeat::STATUS_SEATED)
                ->count();

            if ($seated < 1) {
                throw new ConstitutionalViolation(__('A board vote needs at least one seated board member.'),
                    'Art. III §6'
                );
            }

            $jurisdictionId = $board->jurisdictionId();

            if ($jurisdictionId === null) {
                throw new RuntimeException(__('Board [:body_id] resolves to no jurisdiction.', ['body_id' => $bodyId]));
            }

            return [null, $jurisdictionId, [ChamberVoteTally::LANE_ALL => $seated]];
        }

        throw new RuntimeException(__('Unknown chamber-vote body type [:body_type].', ['body_type' => $bodyType]));
    }

    private function laneForMember(ChamberVote $vote, LegislatureMember $member): string
    {
        if ($vote->body_type === ChamberVote::BODY_COMMITTEE) {
            if (! $this->roster->isMember($vote->body_id, (string) $member->id)) {
                throw new ConstitutionalViolation(__('Only seated members of the committee may cast on its votes.'),
                    'Art. II §2'
                );
            }

            // Committee seats retain their constitutional kind even in a
            // unicameral body. An unsplit vote counts every member in `all`.
            $lane = $vote->bicameral ? $this->roster->laneOf($vote->body_id, (string) $member->id) : ChamberVoteTally::LANE_ALL;

            if ($lane === null || ! $vote->tallies()->where('lane', $lane)->exists()) {
                throw new ConstitutionalViolation(__('Member has no lane on this committee vote.'), 'Art. V §3');
            }

            return $lane;
        }

        if ((string) $member->legislature_id !== (string) $vote->legislature_id) {
            throw new ConstitutionalViolation(__('Only members of the voting body may cast.'),
                'Art. II §2'
            );
        }

        $lane = $vote->bicameral ? $member->seatKind() : ChamberVoteTally::LANE_ALL;

        if (! $vote->tallies()->where('lane', $lane)->exists()) {
            throw new ConstitutionalViolation(__("Member's seat kind has no lane on this vote."), 'Art. V §3');
        }

        return $lane;
    }

    private function memberBelongsToBody(ChamberVote $vote, string $memberId): bool
    {
        if ($vote->body_type === ChamberVote::BODY_COMMITTEE) {
            return $this->roster->isMember($vote->body_id, $memberId);
        }

        return LegislatureMember::query()
            ->whereKey($memberId)
            ->where('legislature_id', $vote->legislature_id)
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)
            ->exists();
    }

    /**
     * §B presence rule, with the ruling vote-counts-as-present (operator, 2026-12-19): a member
     * who votes is present by definition. Presence of a lane = the members who cast in the lane,
     * plus, for a floor vote held in a session, the lane members with attendance
     * present|compelled who did not cast. Presence feeds ONLY the quorum gate. This is the one
     * count of presence of a vote: close() and the guides read it here.
     */
    public function presenceFor(ChamberVote $vote, string $lane): int
    {
        $casts = VoteCast::query()->where('vote_id', $vote->id)->where('lane', $lane)->count();

        if ($vote->held_in_session_id === null || $vote->body_type !== ChamberVote::BODY_LEGISLATURE) {
            return $casts;
        }

        $attending = SessionAttendance::query()
            ->where('session_id', $vote->held_in_session_id)
            ->whereIn('status', SessionAttendance::COUNTED_PRESENT)
            ->whereIn('member_id', function ($sub) use ($vote, $lane) {
                $sub->select('id')
                    ->from('legislature_members')
                    ->where('legislature_id', $vote->legislature_id)
                    ->whereIn('status', LegislatureMember::CURRENT_STATUSES);

                if ($lane !== ChamberVoteTally::LANE_ALL) {
                    $sub->where('seat_type', $lane === ChamberVoteTally::LANE_TYPE_A ? 'a' : 'b');
                }
            })
            ->whereNotIn('member_id', function ($sub) use ($vote, $lane) {
                $sub->select('member_id')->from('vote_casts')
                    ->where('vote_id', $vote->id)->where('lane', $lane)->whereNotNull('member_id');
            });

        return $casts + $attending->count();
    }

    /** Mark the voters present in the sitting the vote is held in (SessionService owns the rows). */
    private function markPresent(ChamberVote $vote, array $memberIds, string $viaForm): void
    {
        if ($memberIds === [] || $vote->held_in_session_id === null || $vote->body_type !== ChamberVote::BODY_LEGISLATURE) {
            return;
        }

        SessionService::markPresentByVote((string) $vote->held_in_session_id, $memberIds, $viaForm);
    }

    /**
     * RCV close: VoteCountingService::countRcv over the PUBLIC rankings.
     * For rcv_supermajority (speaker) the final-round winner must reach
     * required_yes of serving, else the balloting fails (re-ballot = a
     * new vote, WF-LEG-02 — the engine never auto-loops).
     */
    private function closeRcv(ChamberVote $vote, ?string $closedBy = null): ChamberVote
    {
        $casts = VoteCast::query()->where('vote_id', $vote->id)->get();

        // Candidates: every serving member of the body (any member is
        // nominable — neutrality is a duty of the office, not an
        // eligibility test). Board votes (Phase D): every SEATED board
        // seat — owner-elected, worker-elected, governor alike
        // (Art. III §6 joint chair).
        $candidateIds = $vote->body_type === ChamberVote::BODY_BOARD
            ? \App\Models\BoardSeat::query()
                ->where('board_id', $vote->body_id)
                ->where('status', \App\Models\BoardSeat::STATUS_SEATED)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (string) $id)
                ->all()
            : LegislatureMember::query()
                ->where('legislature_id', $vote->legislature_id)
                ->whereIn('status', LegislatureMember::CURRENT_STATUSES)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (string) $id)
                ->all();

        $ballots = BallotSet::fromRankings(
            $casts->map(fn (VoteCast $c) => array_values($c->rankings ?? []))->filter(fn ($r) => $r !== [])
        );

        // Deterministic public seed: the vote id is published at open.
        $result = $this->counter->countRcv(new CountInput(
            $candidateIds,
            1,
            $ballots,
            [],
            hash('sha256', (string) $vote->id),
        ));

        $tally = $vote->tallies()->lockForUpdate()->first();

        $winnerId = $result->elected[0]['candidacy_id'] ?? null;
        $passed   = $winnerId !== null;

        if ($passed && ($vote->threshold_basis === ChamberVote::BASIS_SUPERMAJORITY
            || $vote->body_type === ChamberVote::BODY_BOARD)) {
            // Peg: final-round tally must reach required_yes OF SERVING —
            // non-casters and exhausted ballots stay in the denominator.
            // Board chair votes (rcv_majority, Phase D): the winner must
            // reach a MAJORITY of ALL SEATED board seats — required_yes
            // snapshots quorum(seated) at open (Art. III §6; the mockup's
            // "12 ballots, majority is 7").
            $finalMicro = $result->finalTallies[$winnerId] ?? 0;
            $passed     = $finalMicro >= $tally->required_yes * VoteCountingService::SCALE;
        }

        $present = $casts->count();

        $tally->forceFill([
            'present' => $present,
            'quorate' => $present >= $tally->quorum_required,
            'passed'  => $passed && $present >= $tally->quorum_required,
        ])->save();

        $outcome = $tally->passed ? ChamberVote::OUTCOME_ADOPTED : ChamberVote::OUTCOME_FAILED;

        $vote->forceFill([
            'status'     => ChamberVote::STATUS_CLOSED,
            'outcome'    => $outcome,
            'decided_at' => now(),
            'rcv_record' => $result->toArray() + ['winner_member_id' => $passed ? $winnerId : null],
        ])->save();

        $this->audit->append(
            module: 'legislature',
            event: 'vote.closed',
            payload: [
                'vote_id'     => $vote->id,
                'vote_type'   => $vote->vote_type,
                'outcome'     => $outcome,
                'winner'      => $passed ? $winnerId : null,
                'record_hash' => $result->recordHash(),
            ] + ($closedBy !== null ? ['closed_by' => $closedBy] : []),
            ref: 'WF-LEG-02',
            jurisdictionId: (string) $vote->jurisdiction_id,
        );

        $this->dispatchVotableEffects($vote, $outcome);

        return $vote->load('tallies');
    }

    /**
     * Votable side-effects, each in the SAME transaction as the closing
     * filing. Cases this batch knows: motions (ESM-08 consequences) and
     * bills (stage transitions + enactment). Emergency/referendum
     * votables land with their batch; unknown votables are a no-op (the
     * vote record itself is complete).
     */
    private function dispatchVotableEffects(ChamberVote $vote, string $outcome): void
    {
        if ($vote->votable_type === null || $outcome === ChamberVote::OUTCOME_TIED) {
            return;
        }

        match ($vote->votable_type) {
            'motion' => app(SessionService::class)->resolveMotionVote($vote, $outcome),
            'bill'   => app(BillService::class)->resolveBillVote($vote, $outcome),
            // Chamber-ops batch (PHASE_C_DESIGN_chamber_ops §C/§D/§E):
            // creation-act proposals, appointment consents, removal
            // proceedings, committee chair elections.
            'chamber_vote_proposal' => app(\App\Services\Legislature\ChamberActService::class)->resolveProposalVote($vote, $outcome),
            'appointment_consent'   => app(\App\Services\Legislature\ChamberActService::class)->resolveConsentVote($vote, $outcome),
            'removal_proceeding'    => app(\App\Services\Legislature\OversightService::class)->resolveRemovalVote($vote, $outcome),
            'committee'             => app(\App\Services\Legislature\CommitteeService::class)->resolveChairVote($vote, $outcome),
            // Phase D (D-O8): board joint-chair election (Art. III §6).
            'board'                 => app(\App\Services\Organizations\OrgBoardService::class)->resolveChairVote($vote, $outcome),
            // Phase D executive scope (PHASE_D_DESIGN_executive §B/§C/§D):
            // constituent consent (F-LEG-015 dual leg — generic, Phase E
            // judiciary conversion reuses it), governor removal (ordinary
            // majority, owner ruling #14), department policy proposals
            // (the board decides).
            'constituent_consent' => app(\App\Services\Executive\ExecutiveFormationService::class)->resolveConstituentConsentVote($vote, $outcome),
            'governor_removal'    => app(\App\Services\Executive\BoardGovernorService::class)->resolveRemovalVote($vote, $outcome),
            'policy_proposal'     => app(\App\Services\Executive\DepartmentService::class)->resolvePolicyVote($vote, $outcome),
            // Work row W-1076: a committee or a public board decides on its transcript power.
            'transcript_power_question' => app(\App\Services\Transcripts\TranscriptPower::class)->resolveVote($vote, $outcome),
            default  => null,
        };
    }

    private static function votableType(Model $votable): string
    {
        return match ($votable::class) {
            \App\Models\Motion::class              => 'motion',
            \App\Models\Bill::class                => 'bill',
            // Chamber-ops votables (sibling batch):
            \App\Models\ChamberVoteProposal::class => 'chamber_vote_proposal',
            \App\Models\Appointment::class         => 'appointment_consent',
            \App\Models\RemovalProceeding::class   => 'removal_proceeding',
            \App\Models\Committee::class           => 'committee',
            // Phase D (D-O8): board chair elections carry the board itself.
            \App\Models\Board::class               => 'board',
            // Phase D executive votables:
            \App\Models\ConstituentConsent::class      => 'constituent_consent',
            \App\Models\GovernorRemovalRequest::class  => 'governor_removal',
            \App\Models\PolicyProposal::class          => 'policy_proposal',
            \App\Models\TranscriptPowerQuestion::class => 'transcript_power_question',
            default                                => str_replace('\\', '.', strtolower(class_basename($votable))),
        };
    }
}
