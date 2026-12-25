<?php

namespace App\Http\Controllers\Legislature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Legislature\Concerns\ResolvesChamber;
use App\Http\Presenters\ChamberVotePresenter;
use App\Models\ChamberVote;
use App\Models\Legislature;
use App\Models\LegislatureSession;
use App\Models\Motion;
use App\Models\PublicRecord;
use App\Models\SessionAttendance;
use App\Services\RoleService;
use App\Support\SurfaceMeta;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * FE-C3 — SessionConsole (PHASE_C_DESIGN_frontend.md §B.2; surface
 * legislature/session-console).
 *
 * Sessions are public to read. Chamber membership and admin roles resolve
 * controls separately, and the engine validates each filing.
 *
 * Every POST is one engine filing (F-SPK-001/002/003/008/009,
 * F-LEG-002/006/007, F-LEG-004/005/008/011 casts, F-SPK-004 tie-break);
 * ConstitutionalViolation 422s surface as errors.constitution with the
 * citation verbatim.
 */
class SessionController extends Controller
{
    use ResolvesChamber;

    public function __construct(
        private readonly ConstitutionalEngine $engine,
        private readonly ChamberVotePresenter $votes,
        private readonly RoleService $roles,
    ) {
    }

    // =========================================================================
    // GET /legislatures/{legislature}/session
    // =========================================================================

    public function show(Request $request, Legislature $legislature): Response
    {
        if ($request->has('session')) {
            $record = app(\App\Services\Legislature\SessionArchive::class)->record($request, (string) $legislature->id);
            // Lane minutes-rooms (W-0692): the read-only check that every act of this session
            // has a published record. Bounded: one session's audit range, at most WEB_MAX_ROWS entries.
            $record['recordCheck'] = app(\App\Services\Legislature\RecordCompleteness::class)->forSession((string) $record['session']['id']);

            return Inertia::render('Legislature/SessionRecord', array_merge($this->archiveFrame($legislature), $record));
        }
        $legislature->loadMissing('jurisdiction:id,name,slug,parent_id,adm_level');

        $viewer = $this->viewerMember($legislature, $request->user());
        $isAdminStaff = in_array('R-29', $this->roles->rolesFor($request->user()), true);

        // §10-1 SESSION GALLERY (operator ruling 2026-07-28): a legislature
        // session is a civic/government proceeding, so it is PUBLIC to watch —
        // even for a guest or a non-resident. This used to redirect any
        // non-member (and non-R-29) to the Chamber; that gate is gone, and the
        // route now drops the `auth` middleware to match chamber.show. A pure
        // spectator falls through to the identical SessionConsole page, which is
        // already read-only by construction: every `can.*` below resolves false
        // for a null $viewer, so no action control renders and the vote tally is
        // non-castable. `isGallery` merely labels that state with a banner. The
        // private org/board/group rooms make their OWN visibility call and live
        // in entirely separate controllers — this ruling touches only the
        // government proceeding here.
        $isGallery = $viewer === null && ! $isAdminStaff;

        $session = LegislatureSession::query()
            ->where('legislature_id', $legislature->id)
            ->orderByDesc('session_no')
            ->first();

        $isSpeaker = $viewer !== null
            && $legislature->speaker_id !== null
            && (string) $legislature->speaker_id === (string) $viewer->id;

        $live = $session !== null && in_array($session->status, [
            LegislatureSession::STATUS_SCHEDULED,
            LegislatureSession::STATUS_OPEN,
            LegislatureSession::STATUS_FAILED_QUORUM,
        ], true);

        return Inertia::render('Legislature/SessionConsole', [
            'workspace' => \App\Support\LegislatureWorkspace::for($legislature, $legislature->jurisdiction, $viewer !== null),
            'jurisdictionContext' => $legislature->jurisdiction ? \App\Support\JurisdictionContext::for($legislature->jurisdiction) : null,
            'surface'       => SurfaceMeta::for('legislature/session-console'),
            'legislature'   => $this->legislatureProps($legislature),
            'session'       => $session !== null ? $this->sessionProps($session) : null,
            'dueBanner'     => $this->dueBanner($legislature),
            'motions'       => $session !== null ? $this->motionRows($session, $isSpeaker, $viewer) : [],
            // Ruling floor-vote-closing: the hours a floor vote stays open here, and the range the Speaker may set.
            'voteClosing'   => [
                'hours' => app(\App\Services\ChamberVoteService::class)->closingHours((string) $legislature->jurisdiction_id),
                'min'   => (int) \App\Services\ConstitutionalValidator::SETTING_BOUNDS[\App\Services\ChamberVoteService::CLOSING_SETTING]['min'],
                'max'   => (int) \App\Services\ConstitutionalValidator::SETTING_BOUNDS[\App\Services\ChamberVoteService::CLOSING_SETTING]['max'],
            ],
            'speakerBallot' => $this->speakerBallotProps($legislature),
            'myAttendanceMarked' => $session !== null && $viewer !== null
                && SessionAttendance::query()
                    ->where('session_id', $session->id)
                    ->where('member_id', $viewer->id)
                    ->whereIn('status', SessionAttendance::COUNTED_PRESENT)
                    ->exists(),
            'can' => [
                'call'          => $isSpeaker && ! $live,
                'launchSpeakerBallot' => $viewer !== null && $legislature->speaker_id === null,
                'setAgenda'     => $isSpeaker && $session?->status === LegislatureSession::STATUS_OPEN,
                'publishQuorum' => $isSpeaker && in_array($session?->status, [LegislatureSession::STATUS_OPEN, LegislatureSession::STATUS_FAILED_QUORUM], true),
                'compel'        => $isSpeaker && $session?->status === LegislatureSession::STATUS_FAILED_QUORUM,
                'adjourn'       => ($isSpeaker || $isAdminStaff) && in_array($session?->status, [LegislatureSession::STATUS_OPEN, LegislatureSession::STATUS_FAILED_QUORUM], true),
                'submitMotion'  => $viewer !== null && $session?->status === LegislatureSession::STATUS_OPEN,
                'vote'          => $viewer !== null,
                'statement'     => $viewer !== null,
                'attendance'    => $viewer !== null && $session?->status === LegislatureSession::STATUS_OPEN,
                'isSpeaker'     => $isSpeaker,
                'isGallery'     => $isGallery,
            ],
        ]);
    }

    /** Public bounded archive for this legislature, including direct session record links. */
    public function index(Request $request, Legislature $legislature): Response
    {
        return Inertia::render('Legislature/SessionArchive', array_merge($this->archiveFrame($legislature), [
            'sessions' => app(\App\Services\Legislature\SessionArchive::class)->listing($request, (string) $legislature->id),
        ]));
    }

    private function archiveFrame(Legislature $legislature): array
    {
        $legislature->loadMissing('jurisdiction:id,name,slug,parent_id,adm_level');
        return [
            'legislature' => ['id' => (string) $legislature->id, 'name' => __(':name sessions', ['name' => $legislature->jurisdiction?->name ?? __('Legislature')]),
                // Work row W-1020: a motion that sets the transcript services reads the offers of this community.
                'jurisdiction_id' => $legislature->jurisdiction_id === null ? null : (string) $legislature->jurisdiction_id],
            'workspace' => \App\Support\LegislatureWorkspace::for($legislature, $legislature->jurisdiction, false),
            'jurisdictionContext' => $legislature->jurisdiction ? \App\Support\JurisdictionContext::forRoom($legislature->jurisdiction) : null,
        ];
    }

    // =========================================================================
    // Engine-backed POSTs
    // =========================================================================

    /** F-SPK-001 — call & open. */
    public function store(Request $request, Legislature $legislature): RedirectResponse
    {
        $this->engine->file('F-SPK-001', $request->user(), [
            'legislature_id'  => (string) $legislature->id,
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
            'scheduled_for'   => $request->input('scheduled_for'),
            'open_now'        => (bool) $request->boolean('open_now', true),
        ]);

        return back()->with('status', __('Session called and opened. Attendance and the quorum call are live.'));
    }

    /**
     * F-LEG-008 action=open — launch the speaker balloting. System-filed
     * (no R-10 exists before the first Speaker); guarded to chamber
     * members of a speakerless chamber. Replacement ballots open through
     * an adopted replace_speaker motion instead.
     */
    public function launchSpeakerBallot(Request $request, Legislature $legislature): RedirectResponse
    {
        $viewer = $this->viewerMember($legislature, $request->user());

        abort_unless($viewer !== null, 403, __('Speaker ballotings concern chamber members.'));
        abort_unless(
            $legislature->speaker_id === null,
            422,
            __('The chamber has a Speaker. Replacement runs through a replace_speaker motion (Art. II §3).')
        );

        $this->engine->file('F-LEG-008', null, [
            'action'          => 'open',
            'legislature_id'  => (string) $legislature->id,
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
        ]);

        return back()->with('status', __('Speaker balloting opened. Every serving member files their ranking (supermajority ranked-choice vote).'));
    }

    /** F-LEG-002 — own attendance. */
    public function attendance(Request $request, LegislatureSession $session): RedirectResponse
    {
        $this->engine->file('F-LEG-002', $request->user(), [
            'session_id'      => (string) $session->id,
            'jurisdiction_id' => (string) $session->legislature?->jurisdiction_id,
        ]);

        return back()->with('status', __('Attendance registered, feeds the quorum call, never a vote denominator.'));
    }

    /** F-SPK-003 — quorum count publication. */
    public function quorum(Request $request, LegislatureSession $session): RedirectResponse
    {
        $result = $this->engine->file('F-SPK-003', $request->user(), [
            'session_id'      => (string) $session->id,
            'jurisdiction_id' => (string) $session->legislature?->jurisdiction_id,
        ]);

        $met = (bool) ($result->recorded['met'] ?? false);

        return back()->with('status', $met
            ? __('Quorum met, published to the public record.')
            : __('Quorum NOT met: compel attendance, then re-count or adjourn & reschedule.'));
    }

    /** F-SPK-002 — agenda tail reorder / slot-1 acknowledgment. */
    public function agenda(Request $request, LegislatureSession $session): RedirectResponse
    {
        $this->engine->file('F-SPK-002', $request->user(), [
            'session_id'            => (string) $session->id,
            'jurisdiction_id'       => (string) $session->legislature?->jurisdiction_id,
            'items'                 => $request->input('items', []),
            'mark_addressed_ref_id' => $request->input('mark_addressed_ref_id'),
        ]);

        return back()->with('status', __('Agenda updated. The program makes the locked items at the start of the agenda. Nobody can change them.'));
    }

    /** F-LEG-007 — motion (opens its procedural_motion vote in the same filing). */
    public function motion(Request $request, LegislatureSession $session): RedirectResponse
    {
        $this->engine->file('F-LEG-007', $request->user(), [
            'session_id'      => (string) $session->id,
            'jurisdiction_id' => (string) $session->legislature?->jurisdiction_id,
            'kind'            => (string) $request->input('kind', ''),
            'text'            => (string) $request->input('text', ''),
            'bill_id'         => $request->input('bill_id'),
            'committee_id'    => $request->input('committee_id'),
            'amendment_text'  => $request->input('amendment_text'),
            'open_vote'       => ! $request->boolean('wait_for_speaker'),
            // Ruling speaker-early-close: a motion that ends an open floor vote or moves its closing time.
            // Work row W-1020: a motion that sets the transcript services names the offered accounts.
            'speech_offer_id'      => $request->input('speech_offer_id'),
            'translation_offer_id' => $request->input('translation_offer_id'),
            'target_vote_id'   => $request->input('target_vote_id'),
            'target_closes_at' => $request->filled('target_closes_in_hours')
                ? now()->addHours((int) $request->input('target_closes_in_hours'))->toIso8601String() : null,
        ]);

        return back()->with('status', $request->boolean('wait_for_speaker')
            ? __('Motion submitted. It waits for the Speaker to put it to the vote.')
            : __('Motion submitted. Its majority vote is open; every cast publishes.'));
    }

    /** F-SPK-011: the Speaker puts a waiting question to the vote, with an optional closing time. */
    public function putQuestion(Request $request, Motion $motion): RedirectResponse
    {
        $validated = $request->validate(['closes_in_hours' => ['nullable', 'integer', 'min:1']]);
        $session = $motion->session()->firstOrFail();

        $this->engine->file('F-SPK-011', $request->user(), [
            'motion_id'       => (string) $motion->id,
            'jurisdiction_id' => (string) $session->legislature?->jurisdiction_id,
            'closes_at'       => isset($validated['closes_in_hours']) ? now()->addHours((int) $validated['closes_in_hours'])->toIso8601String() : null,
        ]);

        return back()->with('status', __('The question is put. Its vote is open.'));
    }

    /** F-SPK-012: the Speaker closes a vote that is due (closing time passed, or every member has voted). */
    public function closeVote(Request $request, ChamberVote $vote): RedirectResponse
    {
        $this->engine->file('F-SPK-012', $request->user(), [
            'vote_id'         => (string) $vote->id,
            'jurisdiction_id' => (string) $vote->jurisdiction_id,
        ]);

        return back()->with('status', __('The vote is closed. The result is on the record.'));
    }

    /** F-SPK-012 with action 'end' (ruling speaker-early-close): the Speaker ends an open vote now. */
    public function endVote(Request $request, ChamberVote $vote): RedirectResponse
    {
        $this->engine->file('F-SPK-012', $request->user(), [
            'vote_id'         => (string) $vote->id,
            'jurisdiction_id' => (string) $vote->jurisdiction_id,
            'action'          => 'end',
        ]);

        return back()->with('status', __('The vote is closed. The result is on the record.'));
    }

    /** F-SPK-012 with action 'move' (ruling speaker-early-close): the Speaker sets a new closing time. */
    public function moveVote(Request $request, ChamberVote $vote): RedirectResponse
    {
        $validated = $request->validate(['closes_in_hours' => ['required', 'integer', 'min:1']]);

        $this->engine->file('F-SPK-012', $request->user(), [
            'vote_id'         => (string) $vote->id,
            'jurisdiction_id' => (string) $vote->jurisdiction_id,
            'action'          => 'move',
            'closes_at'       => now()->addHours((int) $validated['closes_in_hours'])->toIso8601String(),
        ]);

        return back()->with('status', __('The closing time of the vote is moved. The new time is on the record.'));
    }

    /** F-LEG-053 (ruling waiting-question-timer): a member requires that a waiting question be put. */
    public function demandQuestion(Request $request, Motion $motion): RedirectResponse
    {
        $session = $motion->session()->firstOrFail();

        $this->engine->file('F-LEG-053', $request->user(), [
            'motion_id'       => (string) $motion->id,
            'jurisdiction_id' => (string) $session->legislature?->jurisdiction_id,
        ]);

        return back()->with('status', Motion::query()->whereKey($motion->id)->value('vote_id') !== null
            ? __('Enough members asked. The question is put. Its vote is open.')
            : __('Your request is on the record. The question is put when enough members ask.'));
    }

    /** F-SPK-013 (ruling waiting-question-timer): the Speaker joins waiting questions or sets their order. */
    public function arrangeQuestions(Request $request, Legislature $legislature): RedirectResponse
    {
        $validated = $request->validate([
            'join'    => ['nullable', 'array'],
            'join.*'  => ['uuid'],
            'order'   => ['nullable', 'array'],
            'order.*' => ['uuid'],
        ]);

        $this->engine->file('F-SPK-013', $request->user(), [
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
            'join'            => array_values($validated['join'] ?? []),
            'order'           => array_values($validated['order'] ?? []),
        ]);

        return back()->with('status', ($validated['join'] ?? []) !== []
            ? __('The questions are joined into one. Each original stays on the record.')
            : __('The order of the waiting questions is set.'));
    }

    /** F-LEG-006 — statement into the immutable public record. */
    public function statement(Request $request, LegislatureSession $session): RedirectResponse
    {
        $this->engine->file('F-LEG-006', $request->user(), [
            'legislature_id'  => (string) $session->legislature_id,
            'jurisdiction_id' => (string) $session->legislature?->jurisdiction_id,
            'title'           => $request->input('title'),
            'body'            => (string) $request->input('body', ''),
            'subject_type'    => 'legislature_session',
            'subject_id'      => (string) $session->id,
        ]);

        return back()->with('status', __('Statement entered verbatim into the immutable public record.'));
    }

    /** F-SPK-008 — attendance compulsion (WF-LEG-20). */
    public function compel(Request $request, LegislatureSession $session): RedirectResponse
    {
        $this->engine->file('F-SPK-008', $request->user(), [
            'session_id'      => (string) $session->id,
            'jurisdiction_id' => (string) $session->legislature?->jurisdiction_id,
        ]);

        return back()->with('status', __('Compulsion order issued, recorded publicly; re-publish the quorum count when members arrive.'));
    }

    /** F-SPK-009 — minutes + adjournment; CLK-02 re-arms from the meeting. */
    public function adjourn(Request $request, LegislatureSession $session): RedirectResponse
    {
        $this->engine->file('F-SPK-009', $request->user(), [
            'session_id'      => (string) $session->id,
            'jurisdiction_id' => (string) $session->legislature?->jurisdiction_id,
            'minutes_body'    => (string) $request->input('minutes_body', ''),
            'minutes_title'   => $request->input('minutes_title'),
            // Lane minutes-rooms (W-0692): build the minutes from the record, then the addendum.
            'from_record'     => $request->boolean('from_record'),
            'addendum'        => $request->input('addendum'),
        ]);

        $dueBy = $session->legislature?->fresh()?->next_meeting_due_by?->toDateString();

        return back()->with('status', $dueBy !== null
            ? __('Session adjourned. Minutes sealed to the public record. The next meeting is due by :due.', ['due' => $dueBy])
            : __('Session adjourned. Minutes sealed to the public record.'));
    }

    /**
     * POST /votes/{vote}/cast — ONE endpoint for every chamber cast; the
     * vote row resolves the canonical form (§B.2/§B.4 "same endpoint, body
     * resolves the form"):
     *   committee body                → F-LEG-005
     *   speaker_elect/replace ballots → F-LEG-008 (rankings)
     *   committee_chair / seat fills  → F-LEG-011 (rankings)
     *   everything else (floor)       → F-LEG-004
     */
    public function cast(Request $request, ChamberVote $vote): RedirectResponse
    {
        $explanation = $request->input('explanation');
        $rankings    = $request->input('rankings');

        if (in_array($vote->vote_type, ['speaker_elect', 'speaker_replace'], true)) {
            $this->engine->file('F-LEG-008', $request->user(), [
                'legislature_id'  => (string) $vote->legislature_id,
                'jurisdiction_id' => (string) $vote->jurisdiction_id,
                'rankings'        => $rankings,
                'explanation'     => $explanation,
            ]);

            return back()->with('status', __('Ranking filed. The ballot closes when every serving member has cast.'));
        }

        if (in_array($vote->vote_type, ['committee_chair', 'committee_seat_fill'], true)) {
            $this->engine->file('F-LEG-011', $request->user(), [
                'committee_id'    => (string) $vote->body_id,
                'jurisdiction_id' => (string) $vote->jurisdiction_id,
                'rankings'        => $rankings,
                'explanation'     => $explanation,
            ]);

            return back()->with('status', __('Ranking filed.'));
        }

        $formId = $vote->body_type === ChamberVote::BODY_COMMITTEE ? 'F-LEG-005' : 'F-LEG-004';

        $this->engine->file($formId, $request->user(), [
            'vote_id'         => (string) $vote->id,
            'jurisdiction_id' => (string) $vote->jurisdiction_id,
            'value'           => $request->input('value'),
            'rankings'        => $rankings,
            'explanation'     => $explanation,
        ]);

        return back()->with('status', $explanation
            ? __('Vote cast, published with your name and explanation (Art. II §2).')
            : __('Vote cast, published with your name (Art. II §2).'));
    }

    /** F-SPK-004 — the only Speaker vote. */
    public function tiebreak(Request $request, ChamberVote $vote): RedirectResponse
    {
        $this->engine->file('F-SPK-004', $request->user(), [
            'vote_id'         => (string) $vote->id,
            'jurisdiction_id' => (string) $vote->jurisdiction_id,
            'value'           => (string) $request->input('value', ''),
            'explanation'     => $request->input('explanation'),
        ]);

        return back()->with('status', __('Tie broken, recomputed against the unchanged peg threshold.'));
    }

    // =========================================================================
    // Props assembly
    // =========================================================================

    private function sessionProps(LegislatureSession $session): array
    {
        $session->loadMissing('legislature');

        $attendance = SessionAttendance::query()
            ->where('session_id', $session->id)
            ->with('member.user:id,display_name')
            ->get()
            ->sortBy(fn (SessionAttendance $row) => $row->member?->seat_no ?? 999)
            ->values()
            ->map(fn (SessionAttendance $row) => [
                'member_id' => (string) $row->member_id,
                'name'      => ($row->member?->user?->display_name ?: __('Member')),
                'seat_no'   => $row->member?->seat_no,
                'seat_kind' => $row->member?->seatKind(),
                'status'    => $row->status,
            ])
            ->all();

        $present = SessionAttendance::query()
            ->where('session_id', $session->id)
            ->whereIn('status', SessionAttendance::COUNTED_PRESENT)
            ->count();

        $minutesHref = null;
        if ($session->minutes_record_id !== null) {
            // public_records.id is the uuid; the PK is `seq` (bigint) — query
            // by the uuid column, not whereKey().
            $seq = PublicRecord::query()->where('id', $session->minutes_record_id)->value('audit_seq');
            $minutesHref = $seq !== null ? "/system/audit-chain?seq={$seq}" : '/system/public-records';
        }

        return [
            'id'                      => (string) $session->id,
            'session_no'              => (int) $session->session_no,
            'status'                  => $session->status,
            'scheduled_for'           => $session->scheduled_for?->toIso8601String(),
            'opened_at'               => $session->opened_at?->toIso8601String(),
            'adjourned_at'            => $session->adjourned_at?->toIso8601String(),
            'serving_at_open'         => $session->serving_at_open,
            'quorum_required'         => $session->quorum_required,
            'quorum_required_by_kind' => $session->quorum_required_by_kind,
            'serving_by_kind'         => $session->serving_by_kind,
            'quorum_met'              => $session->quorum_met,
            'present'                 => $present,
            'attendance'              => $attendance,
            'agenda'                  => $this->agendaDisplay($session),
            'minutes_record_href'     => $minutesHref,
        ];
    }

    /**
     * AgendaStrip shape with the locked head ALWAYS visible: slots 1–2
     * render even when empty — the locked slot existing-but-empty is the
     * constitutional statement (Art. II §2; §7).
     */
    private function agendaDisplay(LegislatureSession $session): array
    {
        $agenda = collect($session->agenda ?? []);

        $kindMap = [
            'emergency_power'       => 'emergency_powers',
            'constitutional_matter' => 'constitutional_matters',
            'committee_report'      => 'committee_report',
            'bill_floor'            => 'priority',
            'motion'                => 'motion',
            'statement'             => 'statement',
            'general'               => 'other',
        ];

        $items = [];

        $emergencies = $agenda->where('kind', 'emergency_power')->values();

        if ($emergencies->isEmpty()) {
            $items[] = [
                'position' => 1, 'locked' => true, 'kind' => 'emergency_powers',
                'title'    => __('No outstanding emergency powers'), 'subject' => null,
                'status'   => 'none', 'ref_id' => null,
            ];
        } else {
            foreach ($emergencies as $item) {
                $items[] = [
                    'position' => 1,
                    'locked'   => true,
                    'kind'     => 'emergency_powers',
                    'title'    => (string) ($item['title'] ?? __('Emergency powers review')),
                    'subject'  => null,
                    'status'   => ($item['status'] ?? 'pending') === 'addressed' ? 'done' : ($item['status'] ?? 'pending'),
                    'ref_id'   => $item['ref_id'] ?? null,
                ];
            }
        }

        $items[] = [
            'position' => 2, 'locked' => true, 'kind' => 'constitutional_matters',
            'title'    => __('No constitutional matters before the chamber'),
            'subject'  => null, 'status' => 'none', 'ref_id' => null,
        ];

        $position = 3;

        foreach ($agenda->filter(fn (array $item) => ! ($item['locked'] ?? false))->values() as $item) {
            $items[] = [
                'position' => $position++,
                'locked'   => false,
                'kind'     => $kindMap[$item['kind'] ?? 'general'] ?? 'other',
                'raw_kind' => $item['kind'] ?? 'general',
                'title'    => (string) ($item['title'] ?? ''),
                'subject'  => ($item['ref_type'] ?? null) === 'bill' && ($item['ref_id'] ?? null) !== null
                    ? ['type' => 'bill', 'id' => $item['ref_id'], 'href' => "/bills/{$item['ref_id']}"]
                    : null,
                'status'   => $item['status'] ?? 'pending',
                'ref_id'   => $item['ref_id'] ?? null,
            ];
        }

        return $items;
    }

    private function motionRows(LegislatureSession $session, bool $isSpeaker = false, ?\App\Models\LegislatureMember $viewer = null): array
    {
        $service = app(\App\Services\ChamberVoteService::class);
        $sessions = app(\App\Services\SessionService::class);
        $place = (string) $session->legislature?->jurisdiction_id;
        $power = $place !== '' ? $service->speakerPower($place) : 0;
        // Ruling waiting-question-timer: the waiting pile of the chamber in the order the Speaker
        // set, also the questions that wait from an earlier sitting. Then the motions of this sitting.
        $waiting = $sessions->waitingQuestions((string) $session->legislature_id)->load('movedBy.user:id,display_name');
        $serving = \App\Models\LegislatureMember::query()->where('legislature_id', $session->legislature_id)
            ->whereIn('status', \App\Models\LegislatureMember::CURRENT_STATUSES)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $needed = $place !== '' ? $sessions::demandsNeeded(count($serving), $sessions->minorityPct($place)) : 1;
        $rest = Motion::query()
            ->where('session_id', $session->id)
            ->whereNotIn('id', $waiting->pluck('id')->all())
            ->with(['movedBy.user:id,display_name', 'vote.tallies'])
            ->orderByDesc('created_at')
            ->get();

        return $waiting->concat($rest)
            ->map(fn (Motion $motion) => [
                // Ruling waiting-question-timer: the day a waiting question expires, the members who
                // asked that it be put, and its place in the pile.
                'expires_on' => $motion->isWaiting() && $place !== '' ? $sessions->expiryOf($motion, $place)->toDateString() : null,
                'demands'    => $motion->isWaiting() ? count(array_intersect((array) ($motion->put_demands ?? []), $serving)) : null,
                'demands_needed' => $motion->isWaiting() ? $needed : null,
                'can_demand' => $motion->isWaiting() && $viewer !== null && ! in_array((string) $viewer->id, (array) ($motion->put_demands ?? []), true),
                'can_arrange' => $isSpeaker && $motion->isWaiting(),
                'can_join'   => $isSpeaker && $motion->isWaiting() && in_array($motion->kind, Motion::JOINABLE_KINDS, true),
                'joined_into' => $motion->consolidated_into_id !== null ? (string) $motion->consolidated_into_id : null,
                // Ruling speaker-early-close: the Speaker ends an open vote or moves its closing time,
                // unless the legislature limited or removed that power.
                'can_end'    => $isSpeaker && $motion->vote !== null && $motion->vote->status === ChamberVote::STATUS_OPEN
                    && $power >= \App\Services\ChamberVoteService::SPEAKER_POWER_END_AND_MOVE,
                'can_move'   => $isSpeaker && $motion->vote !== null && $motion->vote->status === ChamberVote::STATUS_OPEN
                    && $power >= \App\Services\ChamberVoteService::SPEAKER_POWER_MOVE,
                'id'      => (string) $motion->id,
                'kind'    => $motion->kind,
                'text'    => $motion->text,
                'status'  => $motion->status,
                'bill_id' => $motion->bill_id !== null ? (string) $motion->bill_id : null,
                'moved_by' => ($motion->movedBy?->user?->display_name ?: __('Member')),
                'vote'    => $motion->vote !== null ? $this->votes->tallyProps($motion->vote) : null,
                'casts'   => $motion->vote !== null ? $this->votes->casts($motion->vote) : null,
                // Ruling speaker-puts-question: a question with no vote waits for the Speaker (F-SPK-011);
                // the Speaker closes a vote that is due (F-SPK-012). The clock closes it too, with no person.
                'waiting'   => $motion->vote === null && $motion->status === Motion::STATUS_SUBMITTED,
                'can_put'   => $isSpeaker && $motion->vote === null && $motion->status === Motion::STATUS_SUBMITTED
                    && $session->status === LegislatureSession::STATUS_OPEN,
                'can_close' => $isSpeaker && $motion->vote !== null && $motion->vote->status === ChamberVote::STATUS_OPEN
                    && ($service::closingTimePassed($motion->vote) || $service->everyMemberHasVoted($motion->vote)),
            ])
            ->values()
            ->all();
    }

    private function speakerBallotProps(Legislature $legislature): ?array
    {
        $ballot = ChamberVote::query()
            ->where('body_type', ChamberVote::BODY_LEGISLATURE)
            ->where('body_id', (string) $legislature->id)
            ->whereIn('vote_type', ['speaker_elect', 'speaker_replace'])
            ->orderByDesc('opened_at')
            ->with('tallies')
            ->first();

        if ($ballot === null && $legislature->speaker_id !== null) {
            return null; // seated speaker, no balloting history to show
        }

        $candidates = \App\Models\LegislatureMember::query()
            ->where('legislature_id', $legislature->id)
            ->whereIn('status', \App\Models\LegislatureMember::CURRENT_STATUSES)
            ->with('user:id,display_name')
            ->orderBy('seat_no')
            ->get()
            ->map(fn ($member) => [
                'id'   => (string) $member->id,
                'name' => ($member?->user?->display_name ?: __('Member')),
            ])
            ->values()
            ->all();

        return [
            'vote'       => $ballot !== null ? $this->votes->tallyProps($ballot) : null,
            'rounds'     => $ballot !== null ? $this->votes->rcvRounds($ballot) : null,
            'candidates' => $candidates,
            'cast_count' => $ballot !== null
                ? \App\Models\VoteCast::query()->where('vote_id', $ballot->id)->count()
                : 0,
        ];
    }

    private function dueBanner(Legislature $legislature): ?array
    {
        $dueBy = $legislature->next_meeting_due_by;

        if ($dueBy === null) {
            return null;
        }

        return [
            'due_at'    => $dueBy->toDateString(),
            'days_left' => (int) CarbonImmutable::now()->startOfDay()->diffInDays($dueBy, false),
        ];
    }
}
