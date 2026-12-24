<?php

namespace App\Http\Controllers\Legislature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Legislature\Concerns\ResolvesChamber;
use App\Http\Presenters\ChamberVotePresenter;
use App\Models\AuditEntry;
use App\Models\Bill;
use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\Committee;
use App\Models\CommitteeMeeting;
use App\Models\CommitteePreference;
use App\Models\CommitteeSeat;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\PublicRecord;
use App\Models\VoteCast;
use App\Services\Legislature\CommitteeAssignmentService;
use App\Services\PublicRecordService;
use App\Support\CommitteeRecordDirectories;
use App\Support\CommitteeTestimonyDirectory;
use App\Support\SurfaceMeta;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * FE-C6 — Committees + CommitteeDetail (PHASE_C_DESIGN_frontend.md §B.5/§B.6).
 *
 * Route table (registered in routes/web.php by the route owner — FE-C0/E):
 *
 *   GET  /legislatures/{legislature}/committees                 index
 *   GET  /committees/{committee}                                show
 *   POST /legislatures/{legislature}/committees                 store              F-LEG-009
 *   POST /legislatures/{legislature}/committee-preferences      storePreferences   F-LEG-010
 *   POST /legislatures/{legislature}/committees/assign          assign             F-SPK-005
 *   POST /committees/{committee}/meetings                       storeMeeting       F-CHR-001
 *   POST /meetings/{meeting}/agenda                             meetingAgenda      F-CHR-002
 *   POST /bills/{bill}/refer-to-floor                           referToFloor       F-CHR-003
 *   POST /committees/{committee}/reports                        storeReport        F-CHR-004
 *   POST /meetings/{meeting}/testimony                          testimony          (audited non-form, R-03)
 *   POST /committees/{committee}/chair-ballot                   openChairBallot    F-LEG-011 (open) — re-ballot
 *                                                               affordance; NOT YET REGISTERED in routes/web.php
 *                                                               (normal flow: assign() system-opens the ballot)
 *
 * Casting rides the ONE registered endpoint — POST /votes/{vote}/cast
 * (SessionController::cast resolves F-LEG-004/005/008/011 by vote shape).
 * Every state change flows through ConstitutionalEngine::file() except
 * testimony (documented non-form audited action — registry gap). Role
 * gates live in the handlers; this controller only shapes `can.*` for
 * honest UI (engine 422 is the boundary).
 */
class CommitteeController extends Controller
{
    use ResolvesChamber;

    /** The most names of members without preferences the register lists. */
    public const PENDING_NAMES = 50;

    /** The most ids one users or members read carries. */
    public const NAME_CHUNK = 300;

    public function __construct(
        private readonly ConstitutionalEngine $engine,
        private readonly PublicRecordService $records,
        private readonly ChamberVotePresenter $votes,
    ) {
    }

    // =========================================================================
    // B.5 — Committees (the chamber's committee register + assignment)
    // =========================================================================

    public function index(Request $request, Legislature $legislature): Response
    {
        $legislature->loadMissing('jurisdiction:id,name');

        $viewer    = $this->viewerMember($legislature, $request->user());
        $isSpeaker = $this->viewerIsSpeaker($legislature, $viewer);
        $summary   = $this->legislatureProps($legislature);
        $bicameral = $summary['mode'] === 'bicameral';

        $committees = Committee::query()
            ->where('legislature_id', $legislature->id)
            ->live()
            ->orderBy('created_at')
            ->orderBy('id')
            ->with(['chair.user:id,name,display_name', 'alternate.user:id,name,display_name'])
            ->get();

        $recheckNotes = [];
        foreach (app(CommitteeAssignmentService::class)->recheck($legislature) as $note) {
            $recheckNotes[$note['committee_id']][] = $note['note'];
        }

        // READ COST (2027-01-09, the 22-second committees page): a planet chamber
        // seats 1,999 members. The serving roster is read with narrow columns and
        // no user join; names are read only for the rows the page shows, at most
        // NAME_CHUNK ids per users read.
        $serving = LegislatureMember::query()
            ->where('legislature_id', $legislature->id)
            ->current()
            ->orderBy('seat_no')
            ->get(['id', 'user_id', 'seat_no']);

        $prefRows = CommitteePreference::query()
            ->where('legislature_id', $legislature->id)
            ->get()
            ->keyBy(fn (CommitteePreference $row) => (string) $row->member_id);

        $pending = $serving->filter(fn (LegislatureMember $m) => ! $prefRows->has((string) $m->id))->values();
        $pendingShown = $pending->take(self::PENDING_NAMES);
        $pendingNames = $this->memberNames($pendingShown);

        // Every live seat of every committee, one read, names once per member.
        $seatsByCommittee = $this->liveSeats($committees);
        $billCounts = $committees->isEmpty() ? collect() : Bill::query()
            ->whereIn('committee_id', $committees->modelKeys())
            ->groupBy('committee_id')
            ->selectRaw('committee_id, count(*) as total')
            ->pluck('total', 'committee_id');

        return Inertia::render('Legislature/Committees', [
            'surface'     => SurfaceMeta::for('legislature/committees'),
            'legislature' => $summary,
            'committees'  => $committees
                ->map(fn (Committee $committee) => $this->committeeRow(
                    $committee, $viewer, $recheckNotes,
                    $seatsByCommittee[(string) $committee->id] ?? collect(),
                    (int) ($billCounts[(string) $committee->id] ?? 0),
                ))
                ->all(),
            'pendingProposals' => $this->pendingCreationProposals($legislature, $viewer),
            'allocation'       => $this->allocation($committees, $summary),
            'myPreferences'    => $this->myPreferences($viewer, $prefRows),
            'preferencesState' => [
                'submitted' => $prefRows->count(),
                'serving'   => $serving->count(),
                // The first PENDING_NAMES names; pending_count is the whole number.
                'pending'   => $pendingShown
                    ->map(fn (LegislatureMember $m) => $pendingNames[(string) $m->id] ?? __('Unknown member'))
                    ->values()
                    ->all(),
                'pending_count' => $pending->count(),
            ],
            'assignment'  => $this->assignmentSnapshot($legislature),
            'seatMachine' => config('cga.state_machines.committee_seat', []),
            'can'         => [
                'create'            => $viewer !== null,
                'submitPreferences' => $viewer !== null && $committees->isNotEmpty(),
                'runAssignment'     => $isSpeaker
                    && $committees->contains(fn (Committee $c) => $c->status === Committee::STATUS_CREATED),
                'voteChair'         => $viewer !== null,
            ],
            'urls' => [
                'store'       => "/legislatures/{$legislature->id}/committees",
                'preferences' => "/legislatures/{$legislature->id}/committee-preferences",
                'assign'      => "/legislatures/{$legislature->id}/committees/assign",
            ],
            'bicameral' => $bicameral,
        ]);
    }

    /** F-LEG-009 — Committee Creation Act → supermajority chamber vote. */
    public function store(Request $request, Legislature $legislature): RedirectResponse
    {
        $validated = $request->validate([
            'name'    => ['required', 'string', 'max:160'],
            'purpose' => ['nullable', 'string', 'max:2000'],
            'seats'   => ['required', 'integer', 'min:1', 'max:99'],
        ]);

        $this->engine->file('F-LEG-009', $request->user(), [
            'legislature_id'  => (string) $legislature->id,
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
            'name'            => $validated['name'],
            'purpose'         => $validated['purpose'] ?? null,
            'seats'           => (int) $validated['seats'],
        ]);

        return back()->with(
            'status',
            __("Committee creation act filed. The supermajority vote is open; the committee exists only on adoption · Art. II §4.")
        );
    }

    /** F-LEG-010 — Committee Preference Ranking (rank every committee). */
    public function storePreferences(Request $request, Legislature $legislature): RedirectResponse
    {
        $validated = $request->validate([
            'rankings'   => ['required', 'array', 'min:1'],
            'rankings.*' => ['uuid'],
        ]);

        $this->engine->file('F-LEG-010', $request->user(), [
            'legislature_id'  => (string) $legislature->id,
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
            'rankings'        => array_values($validated['rankings']),
        ]);

        return back()->with(
            'status',
            __('Committee preferences recorded: input to the assignment algorithm; re-submittable until a run consumes them.')
        );
    }

    /** F-SPK-005 — the assignment run (R-10; the snapshot is the audit payload). */
    public function assign(Request $request, Legislature $legislature): RedirectResponse
    {
        $payload = [
            'legislature_id'  => (string) $legislature->id,
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
        ];

        if ($request->filled('committee_ids')) {
            $payload['committee_ids'] = array_values((array) $request->input('committee_ids'));
        }

        $result = $this->engine->file('F-SPK-005', $request->user(), $payload);

        $placements = count($result->recorded['placements'] ?? []);
        $contests   = count($result->recorded['contests'] ?? []);

        // Chamber ops §C.5: the SYSTEM opens chair ballotings once the
        // assignment seats a committee (F-LEG-011 action=open, actor null
        // — the engine records the system filing on the chain).
        $chairless = Committee::query()
            ->where('legislature_id', $legislature->id)
            ->where('status', Committee::STATUS_SEATED)
            ->whereNull('chair_member_id')
            ->get();

        foreach ($chairless as $committee) {
            $open = ChamberVote::query()
                ->where('votable_type', 'committee')
                ->where('votable_id', (string) $committee->id)
                ->where('vote_type', 'committee_chair')
                ->where('status', ChamberVote::STATUS_OPEN)
                ->exists();

            if (! $open) {
                $this->engine->file('F-LEG-011', null, [
                    'committee_id'    => (string) $committee->id,
                    'jurisdiction_id' => (string) $legislature->jurisdiction_id,
                    'action'          => 'open',
                ]);
            }
        }

        return back()->with(
            'status',
            __('Assignment run complete: :placements placement(s), :contests contested seat(s) resolved by normalized vote share.', ['placements' => $placements, 'contests' => $contests])
        );
    }

    /** F-LEG-011 (action: open) — launch a chair balloting (Speaker). */
    public function openChairBallot(Request $request, Committee $committee): RedirectResponse
    {
        $this->engine->file('F-LEG-011', $request->user(), [
            'committee_id'    => (string) $committee->id,
            'jurisdiction_id' => (string) $committee->legislature()->value('jurisdiction_id'),
            'action'          => 'open',
        ]);

        return back()->with(
            'status',
            __('Chair balloting opened for :name. Whole-legislature ranked-choice vote; candidates are the committee\'s seated members.', ['name' => $committee->name])
        );
    }

    // =========================================================================
    // B.6 — CommitteeDetail (roster · meetings · testimony · votes · reports)
    // =========================================================================

    public function show(Request $request, Committee $committee): Response
    {
        $input = $request->validate(['meeting' => ['nullable', 'uuid']]);
        $selectedMeeting = ! empty($input['meeting']);
        $recordDirectories = app(CommitteeRecordDirectories::class);
        $recordCursors = $recordDirectories->cursors($request, (string) $committee->id, $selectedMeeting ? $input['meeting'] : null);
        $testimonyDirectory = app(CommitteeTestimonyDirectory::class);
        $testimonyCursor = $testimonyDirectory->cursor($request, (string) $committee->id, $selectedMeeting ? $input['meeting'] : null);
        // Resolve the explicit hearing first, including historical meetings.
        // A foreign meeting must never silently substitute this committee's latest.
        $meeting = $selectedMeeting
            ? CommitteeMeeting::query()->where('committee_id', $committee->id)->whereKey($input['meeting'])->firstOrFail()
            : CommitteeMeeting::query()->where('committee_id', $committee->id)
                ->whereIn('status', [CommitteeMeeting::STATUS_SCHEDULED, CommitteeMeeting::STATUS_OPEN])
                ->orderByDesc('scheduled_for')->orderByDesc('id')->first();
        $legislature = $committee->legislature()->with('jurisdiction:id,name')->firstOrFail();
        $readOnly = ($meeting !== null && ! in_array($meeting->status, [CommitteeMeeting::STATUS_SCHEDULED, CommitteeMeeting::STATUS_OPEN], true))
            || $committee->status === Committee::STATUS_DISSOLVED || $legislature->status === Legislature::STATUS_DISSOLVED;

        $viewer      = $this->viewerMember($legislature, $request->user());
        $isSpeaker   = $this->viewerIsSpeaker($legislature, $viewer);
        $meetingOpen = \App\Services\ChamberVoteService::committeeMeetingOpen((string) $committee->id);
        $seats       = CommitteeSeat::query()
            ->where('committee_id', $committee->id)
            ->live()
            ->with('member.user:id,name,display_name')
            ->get();
        $memberIds   = $seats->pluck('member_id')->map(fn ($id) => (string) $id)->all();
        $isMember    = $viewer !== null && in_array((string) $viewer->id, $memberIds, true);
        $isChair     = $viewer !== null && (string) $committee->chair_member_id === (string) $viewer->id;
        $isAlternate = $viewer !== null && (string) $committee->alternate_member_id === (string) $viewer->id;
        // Ruling committee-no-chair (2026-12-19, night): the members present today, and the member
        // who presides over the open meeting for the day. That member holds the chair until it closes.
        $committees  = app(\App\Services\Legislature\CommitteeService::class);
        $hasMarks    = \Illuminate\Support\Facades\Schema::hasTable('committee_attendance');
        $presentIds  = $hasMarks ? $committees->presentToday($committee) : [];
        $chairForDay = \App\Services\Legislature\CommitteeService::chairForTheDayOf((string) $committee->id);
        $isChairForDay = $viewer !== null && $chairForDay !== null && $chairForDay === (string) $viewer->id;
        $isChair     = $isChair || $isChairForDay;

        $billDirectory = $recordDirectories->bills($request, $committee, $selectedMeeting ? (string) $meeting->id : null, $recordCursors['bills_cursor']);
        $reportDirectory = $recordDirectories->reports($request, $committee, $selectedMeeting ? (string) $meeting->id : null, $recordCursors['reports_cursor']);
        $latestReports = $recordDirectories->latestReports($billDirectory['rows'], $request, $committee);
        $selectedReport = $recordDirectories->selectedReport($request, $committee);
        $testimony = $testimonyDirectory->page($request, (string) $committee->id, $selectedMeeting ? (string) $meeting->id : null, $testimonyCursor);

        return Inertia::render('Legislature/CommitteeDetail', [
            'surface'   => SurfaceMeta::for('legislature/committee-detail'),
            'committee' => [
                'id'          => (string) $committee->id,
                'name'        => $committee->name,
                'purpose'     => $committee->purpose,
                'status'      => $committee->status,
                'seats'       => (int) $committee->seats,
                'by_kind'     => $committee->type_a_seats !== null
                    ? ['type_a' => (int) $committee->type_a_seats, 'type_b' => (int) $committee->type_b_seats]
                    : null,
                'split_basis' => $this->splitBasis($committee),
                'legislature' => [
                    'id'   => (string) $legislature->id,
                    'name' => trim(__(':name legislature', ['name' => $legislature->jurisdiction?->name ?? ''])),
                    'href' => "/legislatures/{$legislature->id}/committees",
                ],
                'chair'     => $this->chairCard($committee->chair, $seats),
                'alternate' => $this->chairCard($committee->alternate, $seats),
                'members'   => $seats->map(fn (CommitteeSeat $seat) => [
                    'member_id'    => (string) $seat->member_id,
                    'name'         => $this->memberDisplayName($seat->member),
                    'seat_kind'    => $seat->seat_kind,
                    'status'       => $seat->status,
                    'assigned_via' => $seat->assigned_via,
                    'is_chair'     => (string) $committee->chair_member_id === (string) $seat->member_id,
                ])->values()->all(),
            ],
            'meeting' => $meeting !== null ? [
                'id'            => (string) $meeting->id,
                'status'        => $meeting->status,
                'scheduled_for' => $meeting->scheduled_for?->toIso8601String(),
                'agenda'        => array_values((array) $meeting->agenda),
                // Work row W-1060: the record of the meeting names the members who marked their own
                // presence on the day it opened (or the day it is set for). Nobody confirms a mark.
                'marked_present' => $hasMarks ? $this->markedPresent($committees, $committee, $seats,
                    ($meeting->opened_at ?? $meeting->scheduled_for)?->toDateString()) : null,
            ] : null,
            'meetingContext' => ['explicit' => $selectedMeeting, 'readOnly' => $readOnly],
            'bills' => $billDirectory['rows']->map(fn (Bill $bill) => $this->billCard($bill, $committee, $viewer, $latestReports->get((string) $bill->id)) + ['href' => $recordDirectories->billHref($request, (string) $bill->id)])->values()->all(),
            'billPages' => $billDirectory['pages'],
            'reports' => $reportDirectory['rows'],
            'reportPages' => $reportDirectory['pages'],
            'selectedReport' => $selectedReport,
            'testimony' => $testimony['rows'],
            'testimonyPages' => $testimony['pages'],
            'can'       => [
                'call'         => ! $readOnly && ($isChair || $isAlternate),
                'setAgenda'    => ! $readOnly && ($isChair || $isAlternate),
                // F-CHR-005 / F-CHR-006: the chair (or the alternate) gavels a called meeting in, and an open one out.
                'open'         => ! $readOnly && ($isChair || $isAlternate) && $meeting?->status === CommitteeMeeting::STATUS_SCHEDULED,
                'adjourn'      => ! $readOnly && ($isChair || $isAlternate) && $meeting?->status === CommitteeMeeting::STATUS_OPEN,
                // Ruling committee-vote-needs-meeting: the chair (or the alternate) opens a meeting now, also only for a vote.
                'openNow'      => ! $readOnly && ($isChair || $isAlternate) && ! $meetingOpen && $committee->status === Committee::STATUS_SEATED,
                // Ruling committee-no-chair: a member marks presence for today; with a majority present and
                // the chair and the alternate absent, the next member in rank order opens the meeting.
                'markPresent'  => ! $readOnly && $isMember && ! in_array((string) $viewer?->id, $presentIds, true),
                'openAsChairForDay' => ! $readOnly && $isMember && ! $isChair && ! $isAlternate && ! $meetingOpen
                    && $committee->status === Committee::STATUS_SEATED && in_array((string) $viewer?->id, $presentIds, true),
                'vote'         => ! $readOnly && ($isMember || ($isSpeaker && $isMember)),
                'refer'        => ! $readOnly && ($isChair || $isAlternate),
                'fileReport'   => ! $readOnly && ($isChair || $isAlternate),
                'testify'      => ! $readOnly && $request->user() !== null,
            ],
            // A committee vote is cast only while a meeting of the committee is open (the rule is the vote service's).
            'meetingOpen' => $meetingOpen,
            'presence'    => ['present' => count($presentIds), 'members' => count($memberIds), 'needed' => intdiv(count($memberIds), 2) + 1,
                'chair_for_day' => $chairForDay !== null,
                // Work row W-1060: presence is the own mark of each member; the page names who marked today.
                'marked' => $this->namesOf($presentIds, $seats)],
            'alternateOnly' => $isAlternate && ! $isChair,
            'urls' => [
                'meetings' => "/committees/{$committee->id}/meetings",
                'openNow'  => "/committees/{$committee->id}/meetings/open-now",
                'present'  => "/committees/{$committee->id}/present",
                'reports'  => "/committees/{$committee->id}/reports",
                'cast'     => "/committees/{$committee->id}/votes",  // + /{vote}/cast
                'room'     => $meeting ? "/rooms/committee/{$meeting->id}" : null,
                'current'  => "/committees/{$committee->id}",
            ],
        ]);
    }

    /** F-CHR-001 — Committee Meeting Call (chair / alternate-when-absent). */
    public function storeMeeting(Request $request, Committee $committee): RedirectResponse
    {
        $validated = $request->validate([
            'scheduled_for'     => ['nullable', 'date'],
            'agenda'            => ['nullable', 'array'],
            'agenda.*'          => ['string', 'max:300'],
            'chair_unavailable' => ['nullable', 'boolean'],
        ]);

        $this->engine->file('F-CHR-001', $request->user(), [
            'committee_id'      => (string) $committee->id,
            'jurisdiction_id'   => (string) $committee->legislature()->value('jurisdiction_id'),
            'scheduled_for'     => $validated['scheduled_for'] ?? null,
            'agenda'            => array_values($validated['agenda'] ?? []),
            'chair_unavailable' => (bool) ($validated['chair_unavailable'] ?? false),
        ]);

        return back()->with('status', __('Committee meeting called.'));
    }

    /** F-CHR-002 — Committee Agenda Setting. */
    public function meetingAgenda(Request $request, CommitteeMeeting $meeting): RedirectResponse
    {
        $validated = $request->validate([
            'agenda'            => ['required', 'array'],
            'agenda.*'          => ['string', 'max:300'],
            'chair_unavailable' => ['nullable', 'boolean'],
        ]);

        $this->engine->file('F-CHR-002', $request->user(), [
            'meeting_id'        => (string) $meeting->id,
            'jurisdiction_id'   => (string) $meeting->committee?->legislature()->value('jurisdiction_id'),
            'agenda'            => array_values($validated['agenda']),
            'chair_unavailable' => (bool) ($validated['chair_unavailable'] ?? false),
        ]);

        return back()->with('status', __('Meeting agenda set.'));
    }

    /** F-CHR-005 — Committee Meeting Open (gavel in; scheduled → open). */
    public function openMeeting(Request $request, CommitteeMeeting $meeting): RedirectResponse
    {
        $validated = $request->validate([
            'chair_unavailable' => ['nullable', 'boolean'],
        ]);

        $this->engine->file('F-CHR-005', $request->user(), [
            'meeting_id'        => (string) $meeting->id,
            'jurisdiction_id'   => (string) $meeting->committee?->legislature()->value('jurisdiction_id'),
            'chair_unavailable' => (bool) ($validated['chair_unavailable'] ?? false),
        ]);

        return back()->with('status', __('Committee meeting opened. The hearing floor is live.'));
    }

    /**
     * F-CHR-005 with no called meeting: the chair opens a meeting now, also only for a vote
     * (operator ruling committee-vote-needs-meeting, 2026-12-19).
     */
    public function openMeetingNow(Request $request, Committee $committee): RedirectResponse
    {
        $validated = $request->validate([
            'chair_unavailable' => ['nullable', 'boolean'],
        ]);

        $this->engine->file('F-CHR-005', $request->user(), [
            'committee_id'      => (string) $committee->id,
            'jurisdiction_id'   => (string) $committee->legislature()->value('jurisdiction_id'),
            'chair_unavailable' => (bool) ($validated['chair_unavailable'] ?? false),
        ]);

        return back()->with('status', __('Committee meeting opened. The members can vote now.'));
    }

    /**
     * F-LEG-002 with a committee (ruling committee-no-chair, 2026-12-19, night): a member marks
     * presence at the committee for today.
     */
    public function markPresent(Request $request, Committee $committee): RedirectResponse
    {
        $this->engine->file('F-LEG-002', $request->user(), [
            'committee_id'    => (string) $committee->id,
            'jurisdiction_id' => (string) $committee->legislature()->value('jurisdiction_id'),
        ]);

        return back()->with('status', __('You are marked present at this committee for today.'));
    }

    /** F-CHR-006 — Committee Meeting Adjournment + Minutes (open → adjourned). */
    public function adjournMeeting(Request $request, CommitteeMeeting $meeting): RedirectResponse
    {
        $validated = $request->validate([
            'minutes_body'      => ['required', 'string', 'max:20000'],
            'minutes_title'     => ['nullable', 'string', 'max:200'],
            'chair_unavailable' => ['nullable', 'boolean'],
        ]);

        $this->engine->file('F-CHR-006', $request->user(), [
            'meeting_id'        => (string) $meeting->id,
            'jurisdiction_id'   => (string) $meeting->committee?->legislature()->value('jurisdiction_id'),
            'minutes_body'      => $validated['minutes_body'],
            'minutes_title'     => $validated['minutes_title'] ?? null,
            'chair_unavailable' => (bool) ($validated['chair_unavailable'] ?? false),
        ]);

        return back()->with('status', __('Committee meeting adjourned. Minutes sealed into the public record.'));
    }

    /**
     * F-CHR-003 — Bill Referral to Floor. The engine independently
     * enforces the gate (bill must stand `reported` — a passed committee
     * vote); the page's disabled Btn is UX, never the boundary.
     */
    public function referToFloor(Request $request, Bill $bill): RedirectResponse
    {
        $this->engine->file('F-CHR-003', $request->user(), [
            'bill_id'         => (string) $bill->id,
            'jurisdiction_id' => (string) $bill->legislature()->value('jurisdiction_id'),
        ]);

        return back()->with(
            'status',
            __('Bill referred to the floor. The floor vote is open at the act\'s threshold class.')
        );
    }

    /** F-CHR-004 — Committee Report Filing (report body → public record). */
    public function storeReport(Request $request, Committee $committee): RedirectResponse
    {
        $validated = $request->validate([
            'title'             => ['required', 'string', 'max:200'],
            'body'              => ['required', 'string', 'max:20000'],
            'bill_id'           => ['nullable', 'uuid'],
            'chair_unavailable' => ['nullable', 'boolean'],
        ]);

        $this->engine->file('F-CHR-004', $request->user(), [
            'committee_id'      => (string) $committee->id,
            'jurisdiction_id'   => (string) $committee->legislature()->value('jurisdiction_id'),
            'title'             => $validated['title'],
            'body'              => $validated['body'],
            'bill_id'           => $validated['bill_id'] ?? null,
            'chair_unavailable' => (bool) ($validated['chair_unavailable'] ?? false),
        ]);

        return back()->with('status', __('Committee report filed, sealed into the public record.'));
    }

    /**
     * Testimony → public record (WF-LEG-08). No catalog form exists
     * (registry gap, chamber ops §C.5) — an audited non-form action open
     * to any authenticated resident; the record row is sealed into the
     * audit chain by PublicRecordService inside this transaction.
     */
    public function testimony(Request $request, CommitteeMeeting $meeting): RedirectResponse
    {
        $validated = $request->validate([
            'text' => ['required', 'string', 'max:10000'],
        ]);

        $user      = $request->user();
        $committee = $meeting->committee()->firstOrFail();

        abort_if($user === null, 403);

        $legislature = $committee->legislature()->with('jurisdiction:id,name')->firstOrFail();

        DB::transaction(function () use ($validated, $user, $committee, $meeting, $legislature) {
            $this->records->publish(
                kind: 'testimony',
                title: sprintf('Testimony — %s hearing', $committee->name),
                body: $validated['text'],
                attrs: [
                    'actor_user_id'   => (string) $user->getKey(),
                    'actor_display'   => $user->display_name ?: $user->name,
                    'jurisdiction_id' => (string) $legislature->jurisdiction_id,
                    'legislature_id'  => (string) $legislature->id,
                    'via_workflow'    => 'WF-LEG-08',
                    'subject_type'    => 'committee_meetings',
                    'subject_id'      => (string) $meeting->id,
                ],
            );
        });

        return back()->with('status', __('Testimony entered verbatim into the immutable public record.'));
    }

    // =========================================================================
    // Presentation internals
    // =========================================================================

    /** One committees-register row (B.5). */
    private function committeeRow(Committee $committee, ?LegislatureMember $viewer, array $recheckNotes, $seats, int $billsCount): array
    {
        $creationVote = $committee->created_by_vote_id !== null
            ? ChamberVote::query()->with('tallies')->find($committee->created_by_vote_id)
            : null;

        $chairBallot = ChamberVote::query()
            ->where('votable_type', 'committee')
            ->where('votable_id', (string) $committee->id)
            ->where('vote_type', 'committee_chair')
            ->orderByDesc('opened_at')
            ->with('tallies')
            ->first();

        return [
            'id'      => (string) $committee->id,
            'name'    => $committee->name,
            'purpose' => $committee->purpose,
            'seats'   => (int) $committee->seats,
            'status'  => $committee->status,
            'by_kind' => $committee->type_a_seats !== null
                ? ['type_a' => (int) $committee->type_a_seats, 'type_b' => (int) $committee->type_b_seats]
                : null,
            'split_basis' => $this->splitBasis($committee),
            'created_by' => $creationVote !== null ? [
                'vote_id' => (string) $creationVote->id,
                'summary' => $this->voteSummaryLine($creationVote),
                'tally'   => $this->votes->tallyProps($creationVote),
            ] : null,
            'chair'     => $committee->chair !== null ? ['name' => $this->memberDisplayName($committee->chair)] : null,
            'alternate' => $committee->alternate !== null ? ['name' => $this->memberDisplayName($committee->alternate)] : null,
            'members'   => $seats->map(fn (CommitteeSeat $seat) => [
                'name'      => $seat->getAttribute('member_name'),
                'seat_kind' => $seat->seat_kind,
                'status'    => $seat->status,
            ])->values()->all(),
            'bills_count' => $billsCount,
            'notes'       => $recheckNotes[(string) $committee->id] ?? [],
            'href'        => "/committees/{$committee->id}",
            'chair_ballot' => $chairBallot !== null ? [
                'vote_id'    => (string) $chairBallot->id,
                'status'     => $chairBallot->status,
                'outcome'    => $chairBallot->outcome,
                'cast_count' => $chairBallot->voteCasts()->count(),
                'expected'   => (int) $chairBallot->serving_snapshot,
                'my_cast'    => $this->memberHasCast($viewer, $chairBallot),
                'cast_url'   => "/votes/{$chairBallot->id}/cast",
                'candidates' => $seats->map(fn (CommitteeSeat $seat) => [
                    'id'   => (string) $seat->member_id,
                    'name' => $seat->getAttribute('member_name'),
                ])->values()->all(),
            ] : null,
            'open_ballot_url' => "/committees/{$committee->id}/chair-ballot",
        ];
    }

    /**
     * Every live seat of these committees in one read, grouped by committee.
     * Each seat carries `member_name`, read once per member in NAME_CHUNK
     * batches (no per-committee seat read, no per-seat user eager load).
     *
     * @return array<string, \Illuminate\Support\Collection<int, CommitteeSeat>>
     */
    private function liveSeats($committees): array
    {
        if ($committees->isEmpty()) {
            return [];
        }

        $seats = CommitteeSeat::query()
            ->whereIn('committee_id', $committees->modelKeys())
            ->live()
            ->with('member:id,user_id')
            ->get();

        $names = $this->memberNames($seats->pluck('member')->filter()->unique('id')->values());
        foreach ($seats as $seat) {
            $seat->setAttribute('member_name', $names[(string) $seat->member_id] ?? __('Unknown member'));
        }

        return $seats->groupBy(fn (CommitteeSeat $seat) => (string) $seat->committee_id)->all();
    }

    /**
     * Display names keyed by member id, NAME_CHUNK user ids per read.
     *
     * @param  \Illuminate\Support\Collection<int, LegislatureMember>  $members  rows carrying id and user_id
     * @return array<string, string>
     */
    private function memberNames($members): array
    {
        $byUser = [];
        foreach ($members as $member) {
            $byUser[(string) $member->user_id][] = (string) $member->id;
        }

        $out = [];
        foreach (array_chunk(array_keys($byUser), self::NAME_CHUNK) as $chunk) {
            foreach (\App\Models\User::query()->whereIn('id', $chunk)->toBase()->get(['id', 'name', 'display_name']) as $user) {
                $name = $user->display_name ?:($user->name ?? __('Unknown member'));
                foreach ($byUser[(string) $user->id] as $memberId) {
                    $out[$memberId] = $name;
                }
            }
        }

        return $out;
    }

    /** Open F-LEG-009 creation proposals with their live supermajority votes. */
    private function pendingCreationProposals(Legislature $legislature, ?LegislatureMember $viewer): array
    {
        return ChamberVoteProposal::query()
            ->where('legislature_id', $legislature->id)
            ->where('proposal_kind', ChamberVoteProposal::KIND_COMMITTEE_CREATION)
            ->where('status', ChamberVoteProposal::STATUS_OPEN)
            ->orderBy('created_at')
            ->get()
            ->map(function (ChamberVoteProposal $proposal) use ($viewer) {
                $vote = $proposal->vote_id !== null
                    ? ChamberVote::query()->with('tallies')->find($proposal->vote_id)
                    : null;

                return [
                    'proposal_id' => (string) $proposal->id,
                    'name'        => (string) ($proposal->payload['name'] ?? ''),
                    'seats'       => (int) ($proposal->payload['seats'] ?? 0),
                    'purpose'     => $proposal->payload['purpose'] ?? null,
                    'tally'       => $this->votes->tallyProps($vote),
                    'casts'       => $vote !== null ? $this->votes->casts($vote) : [],
                    'my_cast'     => $this->memberHasCast($viewer, $vote),
                    'cast_url'    => $vote !== null ? "/votes/{$vote->id}/cast" : null,
                ];
            })
            ->all();
    }

    /**
     * The WF-LEG-03 allocation card: P = total committee seats, M =
     * serving members, base floor(P/M), extras to highest normalized
     * share (the engine's own budget arithmetic, displayed).
     */
    private function allocation($committees, array $summary): array
    {
        $p = (int) $committees->sum('seats');
        $m = (int) $summary['serving'];

        $base   = $m > 0 ? intdiv($p, $m) : 0;
        $extras = $m > 0 ? $p % $m : 0;

        return [
            'total_reps'      => $m,
            'committee_count' => $committees->count(),
            'total_seats'     => $p,
            'base'            => $base,
            'extras'          => $extras,
            'share_formula'   => $m > 0
                ? ($extras > 0
                    ? __(':p committee seat(s) ÷ :m serving member(s) = :base placement(s) each + :extras extra to the highest normalized vote share', ['p' => $p, 'm' => $m, 'base' => $base, 'extras' => $extras])
                    : __(':p committee seat(s) ÷ :m serving member(s) = :base placement(s) each', ['p' => $p, 'm' => $m, 'base' => $base]))
                : '—',
        ];
    }

    /**
     * Lane committee-ratio: the two chamber counts a committee's split came
     * from, or null for a one-chamber committee or an older row that did not
     * record them.
     *
     * @return array{type_a: int, type_b: int}|null
     */
    private function splitBasis(Committee $committee): ?array
    {
        if ($committee->type_a_seats === null || $committee->split_basis_a === null || $committee->split_basis_b === null) {
            return null;
        }

        return ['type_a' => (int) $committee->split_basis_a, 'type_b' => (int) $committee->split_basis_b];
    }

    private function myPreferences(?LegislatureMember $viewer, $prefRows): ?array
    {
        if ($viewer === null) {
            return null;
        }

        $row = $prefRows->get((string) $viewer->id);

        return $row !== null ? [
            'rankings'     => array_values(array_map('strval', (array) $row->rankings)),
            'submitted_at' => $row->submitted_at?->toIso8601String(),
        ] : null;
    }

    /**
     * The latest F-SPK-005 run from the audit chain — the run's complete
     * input/output snapshot IS the filing's payload; the tie-break table
     * displays both contenders' normalized shares (q-ledger #q2
     * transparency).
     */
    private function assignmentSnapshot(Legislature $legislature): ?array
    {
        $entry = AuditEntry::query()
            ->where('module', 'legislature')
            ->where('event', 'committee.assignment_run')
            // The run is filed with the legislature's jurisdiction (assign() sets it),
            // so the indexed jurisdiction column narrows the read before the payload test.
            ->where('jurisdiction_id', (string) $legislature->jurisdiction_id)
            ->where('rejected', false)
            ->where('payload->legislature_id', (string) $legislature->id)
            ->orderByDesc('seq')
            ->first();

        if ($entry === null) {
            return null;
        }

        $payload = (array) $entry->payload;

        // Names for the members the tie-break table shows, never the whole chamber.
        $contestIds = [];
        foreach ((array) ($payload['contests'] ?? []) as $contest) {
            foreach (array_merge((array) ($contest['winners'] ?? []), (array) ($contest['losers'] ?? [])) as $id) {
                $contestIds[(string) $id] = true;
            }
        }
        $names = [];
        foreach (array_chunk(array_keys($contestIds), self::NAME_CHUNK) as $chunk) {
            $names += $this->memberNames(LegislatureMember::query()->whereIn('id', $chunk)->get(['id', 'user_id']));
        }

        $committeeNames = Committee::query()
            ->whereIn('id', array_keys((array) ($payload['committees'] ?? [])))
            ->pluck('name', 'id');

        $scale = CommitteeAssignmentService::SHARE_SCALE;

        $tieBreaks = [];
        foreach ((array) ($payload['contests'] ?? []) as $contest) {
            $shares = [];
            foreach ((array) ($contest['contenders'] ?? []) as $contender) {
                $shares[(string) $contender['member_id']] = number_format($contender['share'] / $scale, 4);
            }

            $tieBreaks[] = [
                'committee' => $committeeNames[(string) $contest['committee_id']] ?? $contest['committee_id'],
                'kind'      => $contest['kind'] ?? null,
                'depth'     => $contest['depth'] ?? null,
                'open'      => $contest['open'] ?? null,
                'winners'   => array_map(fn ($id) => [
                    'name'  => $names[(string) $id] ?? $id,
                    'share' => $shares[(string) $id] ?? null,
                ], (array) ($contest['winners'] ?? [])),
                'losers'    => array_map(fn ($id) => [
                    'name'  => $names[(string) $id] ?? $id,
                    'share' => $shares[(string) $id] ?? null,
                ], (array) ($contest['losers'] ?? [])),
            ];
        }

        return [
            'run_at'     => $entry->occurred_at?->toIso8601String() ?? $entry->created_at?->toIso8601String(),
            'audit_seq'  => (int) $entry->seq,
            'placements' => count((array) ($payload['placements'] ?? [])),
            'tie_breaks' => $tieBreaks,
            'exhaustion' => count((array) ($payload['exhaustion'] ?? [])),
        ];
    }

    /**
     * Work row W-1060: the day and the names of the members who marked their own presence at the
     * committee on that day. A member whose seat has ended since is still named.
     *
     * @return array{on: string, names: list<string>}|null
     */
    private function markedPresent(\App\Services\Legislature\CommitteeService $committees, Committee $committee, $seats, ?string $day): ?array
    {
        if ($day === null) {
            return null;
        }

        return ['on' => $day, 'names' => $this->namesOf($committees->markedOn($committee, $day), $seats)];
    }

    /** @return list<string> the display names of members, in the order given */
    private function namesOf(array $memberIds, $seats): array
    {
        $known = $seats->keyBy(fn (CommitteeSeat $seat) => (string) $seat->member_id);
        $missing = array_values(array_diff($memberIds, $known->keys()->all()));
        $others = $missing === [] ? collect() : LegislatureMember::query()->whereIn('id', $missing)
            ->with('user:id,name,display_name')->get()->keyBy(fn (LegislatureMember $m) => (string) $m->id);

        return array_values(array_filter(array_map(function (string $id) use ($known, $others) {
            $member = $known->get($id)?->member ?? $others->get($id);

            return $member !== null ? $this->memberDisplayName($member) : null;
        }, $memberIds)));
    }

    private function chairCard(?LegislatureMember $member, $seats): ?array
    {
        if ($member === null) {
            return null;
        }

        $member->loadMissing('user:id,name,display_name');

        return [
            'member_id' => (string) $member->id,
            'name'      => $this->memberDisplayName($member),
            'seat_kind' => $seats->firstWhere('member_id', $member->id)?->seat_kind,
        ];
    }

    /** "supermajority 7–1" — the creation-act chip line (B.5). */
    private function voteSummaryLine(ChamberVote $vote): string
    {
        $tallies = $vote->tallies;
        $yes     = (int) $tallies->sum('yes');
        $no      = (int) $tallies->sum('no');

        return __(':basis :yes–:no · :outcome', [
            'basis' => $vote->threshold_basis === ChamberVote::BASIS_SUPERMAJORITY ? __('supermajority') : __('majority'),
            'yes' => $yes,
            'no' => $no,
            'outcome' => $vote->outcome ?? $vote->status,
        ]);
    }

    /** One CommitteeDetail bill card (B.6). */
    private function billCard(Bill $bill, Committee $committee, ?LegislatureMember $viewer, ?array $report): array
    {
        $vote = ChamberVote::query()
            ->where('votable_type', 'bill')
            ->where('votable_id', (string) $bill->id)
            ->where('stage', ChamberVote::STAGE_COMMITTEE)
            ->orderByDesc('opened_at')
            ->with('tallies')
            ->first();

        return [
            'id'     => (string) $bill->id,
            'title'  => $bill->title,
            'status' => $bill->status,
            'vote'   => $vote !== null ? [
                'tally'    => $this->votes->tallyProps($vote),
                'casts'    => $this->votes->casts($vote),
                'passed'   => $vote->outcome === ChamberVote::OUTCOME_ADOPTED,
                'open'     => $vote->status === ChamberVote::STATUS_OPEN,
                'my_cast'  => $this->memberHasCast($viewer, $vote),
                'cast_url' => "/votes/{$vote->id}/cast",
            ] : null,
            'referable'     => $bill->status === Bill::STATUS_REPORTED,
            'refer_url'     => "/bills/{$bill->id}/refer-to-floor",
            'report' => $report,
        ];
    }

    /** Whether the member row IS the chamber's Speaker (authoritative pointer). */
    private function viewerIsSpeaker(Legislature $legislature, ?LegislatureMember $member): bool
    {
        return $member !== null
            && $legislature->speaker_id !== null
            && (string) $legislature->speaker_id === (string) $member->id;
    }

    /** Whether the member has already cast on the vote (drives "you have cast" UI). */
    private function memberHasCast(?LegislatureMember $member, ?ChamberVote $vote): bool
    {
        return $member !== null && $vote !== null && VoteCast::query()
            ->where('vote_id', $vote->id)
            ->where('member_id', (string) $member->id)
            ->exists();
    }
}
