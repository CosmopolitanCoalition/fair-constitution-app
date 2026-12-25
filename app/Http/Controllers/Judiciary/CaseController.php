<?php

namespace App\Http\Controllers\Judiciary;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Controller;
use App\Models\CaseFiling;
use App\Models\CaseParty;
use App\Models\CourtCase;
use App\Models\JudicialSeat;
use App\Models\Opinion;
use App\Models\PanelJudge;
use App\Models\User;
use App\Services\Judiciary\CaseService;
use App\Support\SurfaceMeta;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * FE-E3 — Judiciary/CaseDetail (PHASE_E_DESIGN_frontend.md §B.3; surface
 * judiciary/case-detail).
 *
 *   GET  /cases/{case} — the public case record: the Case-ESM StateStrip + the
 *        10-stage lifecycle (CaseLifecycle), the conflict-screened PanelTable,
 *        the motions/evidence dockets, the jury draw, and the verdict /
 *        sentencing / warrant / opinion stages.
 *   POST /cases/{case}/acceptance  — F-JDG-001 (accept + conflict-screened panel)
 *   POST /cases/{case}/jury-orders — F-JDG-002 (random jury draw, seed published)
 *   POST /cases/{case}/opinions    — F-JDG-003 (opinion; closes the case)
 *   POST /cases/{case}/sentencing  — F-JDG-009 (guilty-verdict sentencing order)
 *   POST /cases/{case}/warrants    — F-JDG-010 (Art. II §8 warrant)
 *
 * PUBLIC READ (Art. II §2 — proceedings are public record). Every per-stage
 * action gates by derived role (R-19/R-20 court orders) via `can.*` + the
 * engine 422 (JudicialActor::seat) — never a page 403. The court ADVANCES the
 * append-only record through the engine; no client toggle ever mutates it.
 *
 * The panel size + en-banc flag are ENGINE SNAPSHOTS read off the `panels`
 * row (PanelService / PanelSizing, CLK-16) — never recomputed from severity
 * here. The double-jeopardy flag is the persisted Art. II §8 fact off the
 * `cases` row.
 */
class CaseController extends Controller
{
    /** Case status → the 1-based lifecycle stage the live record rests at. */
    private const STATUS_STAGE = [
        CourtCase::STATUS_FILED => 1,
        CourtCase::STATUS_ACCEPTED => 2,
        CourtCase::STATUS_PANELED => 3,
        CourtCase::STATUS_JURY_EMPANELED => 6,
        CourtCase::STATUS_HEARD => 7,
        CourtCase::STATUS_DELIBERATION => 8,
        CourtCase::STATUS_DECIDED => 9,
        CourtCase::STATUS_SENTENCED => 9,
        CourtCase::STATUS_CLOSED => 10,
        CourtCase::STATUS_DISMISSED => 2,
        CourtCase::STATUS_APPEALED => 10,
        CourtCase::STATUS_VERDICT_STANDS => 10,
    ];

    /** Case status → the Case-ESM state the StateStrip highlights (1-based stage). */
    private const STAGE_STATE = [
        CourtCase::STATUS_FILED,
        CourtCase::STATUS_ACCEPTED,
        CourtCase::STATUS_PANELED,
        CourtCase::STATUS_PANELED,
        CourtCase::STATUS_PANELED,
        CourtCase::STATUS_JURY_EMPANELED,
        CourtCase::STATUS_HEARD,
        CourtCase::STATUS_DELIBERATION,
        CourtCase::STATUS_DECIDED,
        CourtCase::STATUS_CLOSED,
    ];

    /** The 10 ordinal lifecycle stage titles (the case-detail track). */
    private function stages(): array
    {
        return [
            ['index' => 1, 'title' => __('Filing')],
            ['index' => 2, 'title' => __('Classification')],
            ['index' => 3, 'title' => __('Panel assignment')],
            ['index' => 4, 'title' => __('Initial hearing')],
            ['index' => 5, 'title' => __('Evidence docket')],
            ['index' => 6, 'title' => __('Jury selection')],
            ['index' => 7, 'title' => __('Arguments')],
            ['index' => 8, 'title' => __('Deliberation')],
            ['index' => 9, 'title' => __('Judgement')],
            ['index' => 10, 'title' => __('Opinion')],
        ];
    }

    private function severityDisplay(): array
    {
        return [
            CourtCase::SEVERITY_MINOR => __('Minor'),
            CourtCase::SEVERITY_MODERATE => __('Moderate'),
            CourtCase::SEVERITY_SERIOUS => __('Serious'),
            CourtCase::SEVERITY_CONSTITUTIONAL_MAJOR => __('Major constitutional question'),
        ];
    }

    private function kindDisplay(): array
    {
        return [
            CourtCase::KIND_CONSTITUTIONAL => __('Constitutional challenge'),
            CourtCase::KIND_CIVIL => __('Civil'),
            CourtCase::KIND_CRIMINAL => __('Criminal'),
            CourtCase::KIND_ADMINISTRATIVE => __('Administrative'),
            // Lane court-paths.
            CourtCase::KIND_ORDER_REVIEW => __('Executive order review'),
            CourtCase::KIND_ORG_DISSOLUTION => __('Organization dissolution'),
        ];
    }

    public function __construct(
        private readonly ConstitutionalEngine $engine,
        private readonly CaseService $cases,
    ) {}

    // =========================================================================
    // GET /cases/{case}
    // =========================================================================

    public function show(Request $request, CourtCase $case): Response
    {
        $case->loadMissing([
            'judiciary.jurisdiction',
            'jurisdiction:id,name',
            'panel.judges.user:id,name,display_name',
            'panel.judges.seat:id,seat_number',
            'jury.eligibleJurisdiction:id,name',
            'verdict',
            'appealOf:id,docket_no,judiciary_id',
        ]);

        $isJudge = $this->isSeatedJudge($request->user(), $case);
        // Ruling 2026-12-19 (appeal-time-limit): the last day to appeal, when a limit is in force.
        $appealPeriod = app(\App\Services\Judiciary\AppealPeriod::class);
        $appealEnded = $appealPeriod->hasEnded($case);

        return Inertia::render('Judiciary/CaseDetail', [
            'surface' => SurfaceMeta::for('judiciary/case-detail'),
            'case' => $this->caseProps($case) + ['appeal_period' => [
                'days' => $case->status === CourtCase::STATUS_CLOSED ? $appealPeriod->daysFor($case) : null,
                'last_day' => $appealPeriod->lastDay($case)?->toDateString(),
                'ended' => $appealEnded,
            ]],
            'machine' => config('cga.state_machines.case', []),
            'stages' => $this->stages(),
            'stageStateMap' => self::STAGE_STATE,
            'panel' => $this->panelProps($case),
            'motions' => $this->filingRows($case, CaseFiling::KIND_MOTION),
            'evidence' => $this->filingRows($case, CaseFiling::KIND_EVIDENCE),
            // Work row W-0936: the briefs of the case, each with the file its advocate attached.
            'briefs' => $this->filingRows($case, CaseFiling::KIND_BRIEF),
            // Ruling 2026-12-19: the testimony the court recorded in the hearing (the last 50 entries).
            'testimony' => $this->testimonyRows($case),
            'jury' => $this->juryProps($case, $isJudge),
            // Ruling 2026-12-19: the vote of each judge of the panel on the judgment.
            'judgment' => $this->judgmentProps($request->user(), $case),
            // Ruling 2026-12-19, typed (double-jeopardy-claim): the claims on the case and their result.
            'jeopardy' => $this->jeopardyProps($request->user(), $case),
            // Ruling 2026-12-19: the advocates joined to the case, and the requests that wait.
            'advocates' => $this->advocateProps($request->user(), $case),
            // Lane court-paths: the order or organization this case names, with its state.
            'subject' => app(\App\Http\Presenters\CourtPathPresenter::class)->caseSubject($case),
            'can' => [
                // R-19/R-20: a seated judge of THIS court may advance the record.
                // The engine (JudicialActor::seat) is the boundary — this drives
                // the form's enabled state, never a page 403.
                'orderCourt' => $isJudge,
                // IO-2 — a party to a decided, sentenced or closed case may appeal (the
                // engine re-asserts the party check + the ESM edge on POST).
                'appeal' => in_array($case->status, CaseService::APPEALABLE_STATUSES, true)
                    && ! $appealEnded
                    && $this->isPartyTo($request->user(), $case),
                // A seated judge of an appeal case's court may record the
                // appellate outcome once the appeal case is decided/sentenced
                // (the F-JDG-003 opinion close gate).
                'record_appeal_outcome' => $isJudge && $case->isAppeal()
                    && in_array($case->status, [CourtCase::STATUS_DECIDED, CourtCase::STATUS_SENTENCED], true),
            ],
        ]);
    }

    // =========================================================================
    // POSTs (court actions — all R-19/R-20, all through the engine)
    // =========================================================================

    /** F-JDG-001 — accept + classify severity + seat the conflict-screened panel. */
    public function acceptance(Request $request, CourtCase $case): RedirectResponse
    {
        $this->engine->file('F-JDG-001', $request->user(), [
            'case_id' => (string) $case->id,
            'judiciary_id' => (string) $case->judiciary_id,
            'action' => (string) $request->input('action', 'accept'),
            'court_severity' => (string) $request->input('court_severity', ''),
            'jury_waived' => (bool) $request->input('jury_waived', false),
            'reason' => (string) $request->input('reason', ''),
        ]);

        return back()->with(
            'status',
            __('Case accepted: severity classified and the panel seated with conflict screening (Art. IV §4). Recused judges are excluded and the draw re-runs.')
        );
    }

    /** F-JDG-002 — order the random jury draw; the seed publishes to the audit chain. */
    public function juryOrder(Request $request, CourtCase $case): RedirectResponse
    {
        $this->engine->file('F-JDG-002', $request->user(), [
            'case_id' => (string) $case->id,
            'judiciary_id' => (string) $case->judiciary_id,
            'seats' => $request->filled('seats') ? (int) $request->input('seats') : null,
            'alternates' => $request->filled('alternates') ? (int) $request->input('alternates') : null,
        ]);

        return back()->with(
            'status',
            __('Jury selection ordered: jurors drawn at random from the eligible pool; the selection seed is published to the audit chain (Art. IV §4).')
        );
    }

    /**
     * F-JDG-003 — publish the opinion (commentary on the law); closes the case.
     * On an APPEAL case the opinion also carries the appellate outcome (IO-2):
     * civil affirm/reverse/remand, criminal affirm/vacate — never a re-trial
     * (Art. II §8). The engine refuses an appeal_outcome on a first-instance case.
     */
    public function opinion(Request $request, CourtCase $case): RedirectResponse
    {
        $this->engine->file('F-JDG-003', $request->user(), [
            'case_id' => (string) $case->id,
            'judiciary_id' => (string) $case->judiciary_id,
            'kind' => (string) $request->input('kind', 'majority'),
            'title' => (string) $request->input('title', ''),
            'body' => (string) $request->input('body', ''),
            'appeal_outcome' => (string) $request->input('appeal_outcome', ''),
        ]);

        return back()->with(
            'status',
            __('Opinion published to the public record. Commentary on the law as written or edited; only the Art. IV §5 process can change a law\'s text (Art. IV §4–§5).')
        );
    }

    /**
     * F-IND-027 — appeal a decided/sentenced judgement (IO-2). Files through
     * the engine: the actor must be a PARTY to the original (the handler
     * re-asserts it) and the original must be decided, sentenced or closed. The appeal
     * is a NEW linked case at the parent judiciary (or the same court en banc);
     * the original moves to `appealed` untouched. A criminal appeal may only
     * affirm or vacate — double jeopardy is never disturbed (Art. II §8).
     */
    public function appeal(Request $request, CourtCase $case): RedirectResponse
    {
        $this->engine->file('F-IND-027', $request->user(), [
            'case_id' => (string) $case->id,
            'grounds' => (string) $request->input('grounds', ''),
            'statement' => (string) $request->input('statement', ''),
        ]);

        return back()->with(
            'status',
            __('Appeal filed. A new case opens at the appellate court and the original judgement rests as appealed; its verdict and opinion are preserved (Art. II §8).')
        );
    }

    /** F-JDG-009 — issue the sentencing order (requires a guilty criminal verdict). */
    public function sentencing(Request $request, CourtCase $case): RedirectResponse
    {
        $this->engine->file('F-JDG-009', $request->user(), [
            'case_id' => (string) $case->id,
            'judiciary_id' => (string) $case->judiciary_id,
            'terms' => (string) $request->input('terms', ''),
        ]);

        return back()->with(
            'status',
            __('Sentencing order issued on the guilty verdict. The outcome record carries the double-jeopardy flag (Art. II §8).')
        );
    }

    /** F-JDG-010 — issue an arrest/search/seizure warrant (Art. II §8 facts). */
    public function warrant(Request $request, CourtCase $case): RedirectResponse
    {
        $this->engine->file('F-JDG-010', $request->user(), [
            'case_id' => (string) $case->id,
            'judiciary_id' => (string) $case->judiciary_id,
            'kind' => (string) $request->input('kind', ''),
            'stated_reason' => (string) $request->input('stated_reason', ''),
            'max_hold_duration_hours' => $request->filled('max_hold_duration_hours')
                ? (int) $request->input('max_hold_duration_hours')
                : null,
        ]);

        return back()->with(
            'status',
            __('Warrant issued with a stated reason and (for an arrest) a maximum hold duration. The two constitutional facts are mandatory (Art. II §8).')
        );
    }

    /**
     * F-ADV-002/003/004 — an advocate (R-21) appends a motion / evidence /
     * brief to an existing case. The attach-window is enforced SERVER-side by
     * the handler (a brief after deliberation 422s); the form id rides in the
     * payload from the advocate composer.
     */
    public function filing(Request $request, CourtCase $case): RedirectResponse
    {
        $formId = (string) $request->input('form_id', '');

        if (! in_array($formId, ['F-ADV-002', 'F-ADV-003', 'F-ADV-004'], true)) {
            return back()->withErrors(['constitution' => __('A case filing is a motion, evidence, or a brief.')]);
        }

        // Work row W-0936: a photo or a file with evidence or a brief. The file waits in a folder of its own
        // until the engine takes the filing; a filing that is refused leaves no file.
        $attachments = app(\App\Services\Judiciary\FilingAttachments::class);
        $held = null;
        if ($request->hasFile('attachment') || $request->has('attachment')) {
            if (! in_array($formId, \App\Services\Judiciary\FilingAttachments::FORMS, true)) {
                return back()->withErrors(['attachment' => __('A file goes with evidence or with a brief.')]);
            }
            $file = $request->file('attachment');
            if (! $file instanceof \Illuminate\Http\UploadedFile) {
                return back()->withErrors(['attachment' => __('The file did not arrive whole. Send it again.')]);
            }
            try {
                $held = $attachments->hold($file);
            } catch (\RuntimeException $e) {
                return back()->withErrors(['attachment' => $e->getMessage()]);
            }
        }

        try {
            $this->engine->file($formId, $request->user(), array_filter([
                'case_id' => (string) $case->id,
                'judiciary_id' => (string) $case->judiciary_id,
                'title' => (string) $request->input('title', ''),
                'body' => (string) $request->input('body', ''),
                'attachment' => $held,
            ], fn ($value) => $value !== null));
        } catch (\Throwable $e) {
            $attachments->discard($held);
            throw $e;
        }

        return back()->with('status', $held === null
            ? __('Filing added to the case docket under the attach-window (Art. IV §4).')
            : __('Filing added to the case docket with its file, under the attach-window (Art. IV §4).'));
    }

    /**
     * GET /cases/{case}/attachments/{attachment} — one file of the docket (work row W-0936). The docket of a
     * case is public, and so is a file on it. A picture and a PDF show in the page; every other kind downloads.
     */
    public function attachment(CourtCase $case, string $attachment): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $files = app(\App\Services\Judiciary\FilingAttachments::class);
        $row = $files->find((string) $case->id, $attachment);
        abort_if($row === null, 404);

        return $files->send($row);
    }

    /** F-JDG-011 — open arguments (paneled/jury_empaneled → heard). */
    public function hearing(Request $request, CourtCase $case): RedirectResponse
    {
        $this->engine->file('F-JDG-011', $request->user(), [
            'case_id' => (string) $case->id,
            'judiciary_id' => (string) $case->judiciary_id,
        ]);

        return back()->with('status', __('Hearing ordered. Arguments are open on the record (Art. IV §4).'));
    }

    /** F-JDG-012 — submit the case (heard → deliberation). */
    public function deliberation(Request $request, CourtCase $case): RedirectResponse
    {
        $this->engine->file('F-JDG-012', $request->user(), [
            'case_id' => (string) $case->id,
            'judiciary_id' => (string) $case->judiciary_id,
            // Row W-1007: the time the judge gives the jury to vote, in days (a jury case only).
            'jury_vote_days' => $request->filled('jury_vote_days') ? $request->input('jury_vote_days') : null,
        ]);

        return back()->with('status', __('Case submitted to deliberation, the only unrecorded space; the verdict is recorded (Art. IV §4).'));
    }

    /** F-JDG-013 — dismiss a case not justiciable or withdrawn (filed/accepted → dismissed). */
    public function dismissal(Request $request, CourtCase $case): RedirectResponse
    {
        $this->engine->file('F-JDG-013', $request->user(), [
            'case_id' => (string) $case->id,
            'judiciary_id' => (string) $case->judiciary_id,
            'reason' => (string) $request->input('reason', ''),
        ]);

        return back()->with('status', __('Case dismissed. The public record names the reason (Art. IV §4).'));
    }

    /** F-JDG-014 — rule on a motion or evidence filing (an appended follow-up). */
    public function ruling(Request $request, CourtCase $case): RedirectResponse
    {
        $this->engine->file('F-JDG-014', $request->user(), [
            'case_id' => (string) $case->id,
            'judiciary_id' => (string) $case->judiciary_id,
            'filing_kind' => (string) $request->input('filing_kind', CaseFiling::KIND_MOTION),
            'ruling' => (string) $request->input('ruling', ''),
            'ruling_reason' => (string) $request->input('ruling_reason', ''),
            'title' => (string) $request->input('title', ''),
            'references_filing_id' => $request->input('references_filing_id'),
            // Lane court-paths: a granted motion on an order review may suspend or restore the order.
            'order_effect' => $request->filled('order_effect') ? (string) $request->input('order_effect') : null,
        ]);

        return back()->with('status', __('Ruling appended to the docket with its written reason (Art. IV §4).'));
    }

    /**
     * F-JDG-017 (operator ruling 2026-12-19, rubric witness-testimony-record): a judge of the
     * panel files the testimony a witness gave in the hearing. It goes on the docket of the case.
     */
    public function testimony(Request $request, CourtCase $case): RedirectResponse
    {
        $this->engine->file('F-JDG-017', $request->user(), [
            'case_id' => (string) $case->id,
            'witness_name' => (string) $request->input('witness_name', ''),
            'body' => (string) $request->input('body', ''),
        ]);

        return back()->with('status', __('The testimony is on the docket of the case (Art. IV §4).'));
    }

    /**
     * F-JDG-016 (operator ruling 2026-12-19, rubric jury-remaining-steps): a judge of the panel
     * clears a juror, excuses a juror for a conflict or a hardship, or seats the jury.
     */
    public function jurySeating(Request $request, CourtCase $case): RedirectResponse
    {
        $action = (string) $request->input('action', '');
        $this->engine->file('F-JDG-016', $request->user(), [
            'case_id' => (string) $case->id,
            'action' => $action,
            'member_id' => $request->filled('member_id') ? (string) $request->input('member_id') : null,
            'reason' => (string) $request->input('reason', ''),
        ]);

        return back()->with('status', match ($action) {
            'seat' => __('The jury is seated. The seated jurors are in the list of the court room (Art. IV §4).'),
            'excuse' => __('The juror is excused without penalty. The draw takes a replacement when the pool has one (Art. IV §4).'),
            default => __('The juror is cleared for the jury (Art. IV §4).'),
        });
    }

    /**
     * F-JDG-018 (operator ruling 2026-12-19, typed, rubric jury-not-agree): the judge tools for a
     * jury that does not agree. `action` is more_time, new_jury or end.
     */
    public function juryDisagreement(Request $request, CourtCase $case): RedirectResponse
    {
        $action = (string) $request->input('action', '');
        $this->engine->file('F-JDG-018', $request->user(), [
            'case_id' => (string) $case->id,
            'action' => $action,
            'reason' => $request->filled('reason') ? (string) $request->input('reason') : null,
            // Row W-1007: with more time, the new time for the jury, in days.
            'jury_vote_days' => $request->filled('jury_vote_days') ? $request->input('jury_vote_days') : null,
        ]);

        return back()->with('status', match ($action) {
            'new_jury' => __('The jury is discharged. A new jury is drawn and its jurors are summoned. The order is on the docket of the case.'),
            'end' => __('The trial has ended with no verdict. The record says that the jury did not agree.'),
            default => __('The jury has more time. The order is on the docket of the case.'),
        });
    }

    /**
     * F-IND-029 (operator ruling 2026-12-19, typed, rubric double-jeopardy-claim): a party of the
     * case, or an advocate joined to it, claims that the case breaches double jeopardy.
     */
    public function doubleJeopardyClaim(Request $request, CourtCase $case): RedirectResponse
    {
        $this->engine->file('F-IND-029', $request->user(), [
            'case_id' => (string) $case->id,
            'reason' => (string) $request->input('reason', ''),
        ]);

        return back()->with('status', __('Your double jeopardy claim is filed. The judges of the case vote on it. No verdict is voted before they decide.'));
    }

    /** F-JDG-019: the vote of one judge of the panel on a double jeopardy claim. */
    public function doubleJeopardyVote(Request $request, CourtCase $case): RedirectResponse
    {
        $result = $this->engine->file('F-JDG-019', $request->user(), [
            'case_id' => (string) $case->id,
            'claim_id' => $request->filled('claim_id') ? (string) $request->input('claim_id') : null,
            'decision' => (string) $request->input('decision', ''),
            'reason' => $request->filled('reason') ? (string) $request->input('reason') : null,
        ]);

        $status = (string) ($result->recorded['status'] ?? '');

        return back()->with('status', match ($status) {
            'sustained' => __('Your vote is recorded. The panel sustained the claim. The case has ended and the record says why.'),
            'refused' => __('Your vote is recorded. The panel refused the claim. The case goes on.'),
            default => __('Your vote is recorded. The claim is decided when every judge of the panel has voted.'),
        });
    }

    /**
     * Operator ruling 2026-12-19 (rubric advocate-files-on-any-case): an advocate joins a case by
     * request or by invitation. `action` is request (the advocate asks: F-ADV-005), invite (a
     * party asks an advocate: F-IND-028), or accept / decline. The advocate answers an invitation
     * (F-ADV-005); a party or a judge of the case answers a request (F-IND-028).
     */
    public function advocateJoinder(Request $request, CourtCase $case): RedirectResponse
    {
        $action = (string) $request->input('action', '');
        $base = ['case_id' => (string) $case->id, 'action' => $action];

        if ($action === 'request') {
            $this->engine->file('F-ADV-005', $request->user(), $base + [
                'party_id' => $request->filled('party_id') ? (string) $request->input('party_id') : null,
            ]);

            return back()->with('status', __('Your request to join the case is recorded. A party of the case or a judge of the case answers it (Art. IV §4).'));
        }

        if ($action === 'invite') {
            $this->engine->file('F-IND-028', $request->user(), $base + ['advocate_id' => (string) $request->input('advocate_id', '')]);

            return back()->with('status', __('Your invitation is recorded. The advocate answers it (Art. IV §4).'));
        }

        $joinder = \App\Models\CaseAdvocateJoinder::query()
            ->whereKey((string) $request->input('joinder_id', ''))
            ->where('case_id', (string) $case->id)
            ->first();
        $form = $joinder !== null && $joinder->origin === \App\Models\CaseAdvocateJoinder::ORIGIN_INVITATION ? 'F-ADV-005' : 'F-IND-028';
        $this->engine->file($form, $request->user(), $base + ['joinder_id' => (string) $request->input('joinder_id', '')]);

        return back()->with('status', $action === 'accept'
            ? __('Accepted. The advocate is joined to the case (Art. IV §4).')
            : __('Declined. The advocate is not joined to the case (Art. IV §4).'));
    }

    /**
     * F-JDG-015: the vote of one judge of the panel on the judgment (operator ruling 2026-12-19,
     * rubric panel-votes-per-judge). Each judge of the panel files one vote. The app counts the
     * votes, and when every seated judge has voted the judgment the majority carried is recorded
     * (JudgmentVotes, then CaseService::recordVerdict): deliberation to decided. No count is
     * typed. A case with a jury is decided by its jurors, each with a vote of their own.
     */
    public function verdict(Request $request, CourtCase $case): RedirectResponse
    {
        $result = $this->engine->file('F-JDG-015', $request->user(), [
            'case_id' => (string) $case->id,
            'judiciary_id' => (string) $case->judiciary_id,
            'outcome' => (string) $request->input('outcome', ''),
            'reason' => $request->filled('summary') ? (string) $request->input('summary') : null,
        ]);

        return back()->with(
            'status',
            ($result->recorded['decided'] ?? false)
                ? __('Your vote is recorded. Every judge of the panel has voted. The judgment the majority carried is on the public record (Art. IV §4).')
                : __('Your vote is recorded. The judgment is recorded when every judge of the panel has voted (Art. IV §4).')
        );
    }

    // =========================================================================
    // Props assembly
    // =========================================================================

    /** @return array<string, mixed> */
    private function caseProps(CourtCase $case): array
    {
        $courtName = $case->judiciary?->court_name
            ?? ($case->judiciary?->jurisdiction?->name !== null
                ? __(':name court', ['name' => $case->judiciary->jurisdiction->name])
                : __('court'));
        // Work row W-1058: a case whose appeal ended with the verdict in force reads "verdict stands".
        $shown = \App\Services\Judiciary\CaseStanding::of((string) $case->id, (string) $case->status);

        return [
            'id' => (string) $case->id,
            'judiciary_id' => (string) $case->judiciary_id,
            'docket_no' => $case->docket_no,
            'title' => $case->title,
            'kind' => $this->kindDisplay()[$case->kind] ?? ucfirst((string) $case->kind),
            'kind_raw' => $case->kind,
            'severity' => $this->severityLabel($case),
            'court' => ['name' => $courtName],
            'double_jeopardy' => (bool) $case->double_jeopardy_locked,
            'jury_entitled' => (bool) $case->jury_entitled,
            'current_stage' => self::STATUS_STAGE[$shown] ?? 1,
            'current_state' => $shown,
            'accusation' => $case->statement_of_claim,
            'filed_at' => $case->created_at?->toDateString(),
            'filed_by_label' => $case->filed_via_form !== null
                ? match ($case->filed_via_form) {
                    'F-IND-017' => __('filed by a resident'),
                    'F-ADV-001' => __('filed by an advocate for a client'),
                    'F-IND-027' => __('filed as an appeal'),
                    default => __('filed with the court'),
                }
                : null,
            // IO-2 — appeal links (both directions) + the en-banc fact.
            'is_appeal' => $case->isAppeal(),
            // Heard by the same court en banc when the appeal court IS the
            // original's court (no parent judiciary existed).
            'en_banc' => $case->isAppeal()
                && $case->appealOf !== null
                && (string) $case->judiciary_id === (string) $case->appealOf->judiciary_id,
            'appeal_of' => $case->isAppeal() && $case->appealOf !== null ? [
                'id' => (string) $case->appealOf->id,
                'docket_number' => $case->appealOf->docket_no,
                'href' => "/cases/{$case->appealOf->id}",
            ] : null,
            'appeals' => $this->appealRows($case),
            // The lawful appellate outcomes for THIS case's kind (the appeal
            // opinion's select). Empty for a first-instance case.
            'appeal_outcomes' => $case->isAppeal()
                ? array_values(Opinion::APPEAL_OUTCOMES[$case->kind] ?? Opinion::APPEAL_OUTCOMES['civil'])
                : [],
        ];
    }

    /**
     * The appeal cases filed against THIS case (IO-2). Bounded to the latest 20
     * by id desc; each row carries the appeal case's status and its recorded
     * appellate outcome (the opinion's appeal_outcome, once ruled).
     *
     * @return list<array<string, mixed>>
     */
    private function appealRows(CourtCase $case): array
    {
        $appeals = $case->appeals()
            ->orderByDesc('id')
            ->limit(20)
            ->get(['id', 'docket_no', 'status', 'appeal_of_case_id']);

        if ($appeals->isEmpty()) {
            return [];
        }

        // The recorded appellate outcome lives on the appeal case's opinion.
        $outcomes = Opinion::query()
            ->whereIn('case_id', $appeals->pluck('id')->map('strval')->all())
            ->whereNotNull('appeal_outcome')
            ->orderByDesc('published_at')
            ->get(['case_id', 'appeal_outcome'])
            ->groupBy('case_id')
            ->map(fn ($rows) => (string) $rows->first()->appeal_outcome);

        return $appeals->map(fn (CourtCase $appeal) => [
            'id' => (string) $appeal->id,
            'docket_number' => $appeal->docket_no,
            'status' => $appeal->status,
            'outcome' => $outcomes[(string) $appeal->id] ?? null,
            'href' => "/cases/{$appeal->id}",
        ])->values()->all();
    }

    /**
     * PanelTable props — the conflict-screened bench. `panelSize`/`isFullCourt`
     * are ENGINE SNAPSHOTS off the `panels` row (size, is_en_banc), never
     * recomputed from severity. Null until the court accepts + panels the case.
     *
     * @return array<string, mixed>|null
     */
    private function panelProps(CourtCase $case): ?array
    {
        $panel = $case->panel;

        if ($panel === null) {
            return null;
        }

        $seats = $panel->judges
            ->sortByDesc(fn (PanelJudge $judge) => $judge->is_presiding)
            ->map(fn (PanelJudge $judge) => $this->panelSeatRow($judge))
            ->values()
            ->all();

        // Ruling 2026-12-19 (panel-odd): a judge who left the court after the panel formed. Read only.
        $standing = in_array($case->status, CaseService::OPEN_STATUSES, true)
            ? app(\App\Services\Judiciary\PanelService::class)->standing($case)
            : ['open' => 0, 'seated' => (int) $panel->size, 'size' => (int) $panel->size];

        return [
            'seats' => $seats,
            'open_seats' => $standing['open'],
            'open_reason' => $standing['open'] > 0
                ? trans_choice('{1} :seated of :size judge of this panel still sits on the court. A panel is odd in number, so it takes no vote now. The open seat is filled from the other judges of the court at the next act of the panel. With no other judge, the panel waits until the court seats one.|[2,*] :seated of :size judges of this panel still sit on the court. A panel is odd in number, so it takes no vote now. The open seat is filled from the other judges of the court at the next act of the panel. With no other judge, the panel waits until the court seats one.', (int) $standing['size'], ['seated' => $standing['seated'], 'size' => $standing['size']])
                : null,
            'severity' => (string) $panel->severity_basis,
            // ENGINE snapshots — the CLK-16 hard constraint, read off the row.
            'panelSize' => (int) $panel->size,
            'isFullCourt' => (bool) $panel->is_en_banc,
            'rule' => $panel->is_en_banc
                ? __('Full court: all judges hear major constitutional questions · Art. IV §4')
                : __('≥3, odd, severity-scaled · Art. IV §4'),
        ];
    }

    /** One PanelTable seat row from a panel_judges row. */
    private function panelSeatRow(PanelJudge $judge): array
    {
        $recused = $judge->status === PanelJudge::STATUS_RECUSED
            || $judge->screening_result === PanelJudge::SCREENING_RECUSED;

        return [
            'judge' => [
                'name' => $judge->user?->display_name
                    ?: ($judge->user?->name ?? __('Judge')),
            ],
            'is_presiding' => (bool) $judge->is_presiding,
            'screening' => $recused ? 'recused' : 'no_conflicts',
            'screening_reason' => $judge->recusal_reason,
            'result' => $recused ? 'recused' : ($judge->status === PanelJudge::STATUS_REPLACED ? 'replaced' : 'seated'),
        ];
    }

    /**
     * Motions / evidence — the append-only docket rows of one kind, with the
     * judge's granted/denied/admitted/excluded ruling and the written reason.
     *
     * @return list<array<string, mixed>>
     */
    private function filingRows(CourtCase $case, string $kind): array
    {
        $ruled = CaseFiling::query()
            ->where('case_id', (string) $case->id)
            ->where('filing_kind', $kind)
            ->whereNotNull('ruling')
            ->pluck('body')
            ->all();

        $filings = CaseFiling::query()
            ->where('case_id', (string) $case->id)
            ->where('filing_kind', $kind)
            ->orderBy('seq')
            ->get();
        // Work row W-0936: the photo or the file an advocate attached to evidence or a brief.
        $files = in_array($kind, [CaseFiling::KIND_EVIDENCE, CaseFiling::KIND_BRIEF], true)
            ? app(\App\Services\Judiciary\FilingAttachments::class)->forFilings((string) $case->id, $filings->map(fn (CaseFiling $f) => (string) $f->id)->all())
            : [];

        return $filings
            ->map(fn (CaseFiling $filing) => [
                'id' => (string) $filing->id,
                'attachments' => $files[(string) $filing->id] ?? [],
                'title' => $filing->title ?? ucfirst($kind),
                'filed_by' => $filing->filed_by_role ?? '—',
                'ruling' => $filing->ruling,
                'ruling_reason' => $filing->ruling_reason,
                // A filing with a ruling on it takes no second ruling control on the page.
                'ruled' => $filing->ruling === null && in_array(\App\Domain\Forms\Handlers\MotionEvidenceRuling::BODY.((string) $filing->id), $ruled, true),
            ])
            ->values()
            ->all();
    }

    /** @return list<array{id: string, title: string, body: ?string}> */
    private function testimonyRows(CourtCase $case): array
    {
        return CaseFiling::query()
            ->where('case_id', (string) $case->id)
            ->where('filing_kind', CaseFiling::KIND_TESTIMONY)
            ->orderByDesc('seq')
            ->limit(50)
            ->get()
            ->reverse()
            ->map(fn (CaseFiling $f) => ['id' => (string) $f->id, 'title' => (string) $f->title, 'body' => $f->body])
            ->values()
            ->all();
    }

    /**
     * The advocates of the case (operator ruling 2026-12-19): who is joined, which requests and
     * invitations wait, and what the viewer may do. The list of advocates a party may invite is
     * the first fifty registered with the court.
     *
     * @return array<string, mixed>
     */
    private function advocateProps(?User $user, CourtCase $case): array
    {
        $joinders = app(\App\Services\Judiciary\AdvocateJoinders::class);
        $rows = \App\Models\CaseAdvocateJoinder::query()->where('case_id', (string) $case->id)->orderBy('created_at')->get();
        $joinedIds = array_values(array_unique(array_filter([
            $case->advocate_id !== null ? (string) $case->advocate_id : null,
            ...CaseParty::query()->where('case_id', (string) $case->id)->where('status', CaseParty::STATUS_ACTIVE)
                ->whereNotNull('represented_by_advocate_id')->pluck('represented_by_advocate_id')->map(fn ($id) => (string) $id)->all(),
            ...$rows->where('status', \App\Models\CaseAdvocateJoinder::STATUS_ACCEPTED)->pluck('advocate_id')->map(fn ($id) => (string) $id)->all(),
        ])));
        $pending = $rows->where('status', \App\Models\CaseAdvocateJoinder::STATUS_PENDING)->values();
        $ended = in_array($case->status, CourtCase::TERMINAL_STATUSES, true);

        $mine = $user === null ? null : \App\Models\Advocate::query()
            ->where('user_id', (string) $user->getKey())
            ->where('judiciary_id', (string) $case->judiciary_id)
            ->where('status', \App\Models\Advocate::STATUS_REGISTERED)
            ->whereNull('deleted_at')
            ->first();
        $isParty = $this->isPartyTo($user, $case);
        $busy = [...$joinedIds, ...$pending->pluck('advocate_id')->map(fn ($id) => (string) $id)->all()];

        // W-0494: a real community offers real people only.
        $options = ! $isParty || $ended ? collect() : \App\Support\CommunityMode::people(\App\Models\Advocate::query())
            ->where('judiciary_id', (string) $case->judiciary_id)
            ->where('status', \App\Models\Advocate::STATUS_REGISTERED)
            ->whereNull('deleted_at')
            ->whereNotIn('id', $busy)
            ->orderBy('registered_at')
            ->limit(50)
            ->get(['id', 'user_id']);

        $advocates = \App\Models\Advocate::query()
            ->whereIn('id', array_values(array_unique([...$busy, ...$options->pluck('id')->map(fn ($id) => (string) $id)->all()])))
            ->get(['id', 'user_id'])
            ->keyBy(fn ($a) => (string) $a->id);
        $names = User::query()->whereIn('id', $advocates->pluck('user_id')->filter()->all())->get(['id', 'name', 'display_name'])
            ->keyBy(fn (User $u) => (string) $u->id);
        $name = function (string $advocateId) use ($advocates, $names): string {
            $u = $names->get((string) ($advocates->get($advocateId)?->user_id ?? ''));

            return $u !== null ? (string) ($u->display_name ?: $u->name) : __('Advocate');
        };

        return [
            'joined' => array_map(fn (string $id) => ['id' => $id, 'name' => $name($id)], $joinedIds),
            'pending' => $pending->map(fn ($j) => [
                'id' => (string) $j->id,
                'origin' => (string) $j->origin,
                'name' => $name((string) $j->advocate_id),
                'can_answer' => $joinders->mayAnswer($j, $case, $user) !== null,
            ])->all(),
            'can_request' => $mine !== null && ! $ended && ! in_array((string) $mine->id, $busy, true),
            'can_invite' => $isParty && ! $ended,
            'options' => $options->map(fn ($a) => ['id' => (string) $a->id, 'name' => $name((string) $a->id)])->values()->all(),
        ];
    }

    /**
     * The votes of the judges of the panel on the judgment (operator ruling 2026-12-19): each
     * seated judge, the outcome the judge voted for, and whether the viewer may vote now. A
     * verdict recorded before the ruling has no vote rows: the rows then show no outcome and the
     * verdict's own counts stand.
     *
     * @return array<string, mixed>
     */
    private function judgmentProps(?User $user, CourtCase $case): array
    {
        $count = app(\App\Services\Judiciary\JudgmentVotes::class)->count($case);
        $names = User::query()
            ->whereIn('id', array_values(array_filter(array_column($count['rows'], 'user_id'))))
            ->get(['id', 'name', 'display_name'])
            ->keyBy(fn (User $u) => (string) $u->id);
        $mine = $user === null ? null : collect($count['rows'])->firstWhere('user_id', (string) $user->getKey());

        return [
            'by_jury' => $case->jury_id !== null,
            'size' => $count['size'],
            'cast' => $count['cast'],
            'votes_for' => $count['for'],
            'votes_against' => $count['against'],
            'votes' => array_map(fn (array $row) => [
                'judge' => $row['user_id'] !== null && $names->has($row['user_id'])
                    ? ($names[$row['user_id']]->display_name ?: $names[$row['user_id']]->name)
                    : __('Judge'),
                'is_presiding' => $row['presiding'],
                'outcome' => $row['outcome'],
                'reason' => $row['reason'],
            ], $count['rows']),
            'on_panel' => $mine !== null,
            'has_voted' => $mine !== null && $mine['outcome'] !== null,
            'can_vote' => $mine !== null && $mine['outcome'] === null
                && $case->status === CourtCase::STATUS_DELIBERATION && $case->jury_id === null,
        ];
    }

    /**
     * The double jeopardy claims on the case (operator ruling 2026-12-19, typed): each claim with
     * its reason, the count of the votes of the panel, and its result; and what the viewer may do.
     * The last twenty claims.
     *
     * @return array<string, mixed>
     */
    private function jeopardyProps(?User $user, CourtCase $case): array
    {
        $service = app(\App\Services\Judiciary\DoubleJeopardyClaims::class);
        $claims = \App\Models\DoubleJeopardyClaim::query()
            ->where('case_id', (string) $case->id)
            ->orderByDesc('created_at')
            ->limit(20)
            ->get();
        $names = $claims->isEmpty() ? collect() : User::query()
            ->whereIn('id', $claims->pluck('filed_by_user_id')->map(fn ($id) => (string) $id)->unique()->all())
            ->get(['id', 'name', 'display_name'])
            ->keyBy(fn (User $u) => (string) $u->id);
        $seat = $user === null ? null : JudicialSeat::query()
            ->where('judiciary_id', (string) $case->judiciary_id)
            ->where('user_id', (string) $user->getKey())
            ->where('status', JudicialSeat::STATUS_SEATED)
            ->first();
        $onPanel = $seat !== null && $case->panel_id !== null && PanelJudge::query()
            ->where('panel_id', (string) $case->panel_id)
            ->where('judicial_seat_id', (string) $seat->id)
            ->where('status', PanelJudge::STATUS_SEATED)
            ->whereNull('deleted_at')
            ->exists();
        $takes = \App\Services\Judiciary\DoubleJeopardyClaims::takesClaim($case);
        $waiting = $claims->contains('status', \App\Models\DoubleJeopardyClaim::STATUS_PENDING);

        return [
            'takes_claim' => $takes,
            'can_file' => $takes && ! $waiting && $service->standing($case, $user) !== null,
            'waiting' => $waiting,
            'claims' => $claims->map(function ($claim) use ($service, $case, $names, $seat, $onPanel) {
                $pending = $claim->status === \App\Models\DoubleJeopardyClaim::STATUS_PENDING;
                $count = $pending ? $service->count($claim, $case) : null;
                $filer = $names->get((string) $claim->filed_by_user_id);

                return [
                    'id' => (string) $claim->id,
                    'status' => (string) $claim->status,
                    'reason' => (string) $claim->reason,
                    'filed_by' => $filer !== null ? (string) ($filer->display_name ?: $filer->name) : __('A party of the case'),
                    'filed_as' => $claim->advocate_id !== null ? 'advocate' : 'party',
                    'filed_at' => $claim->created_at?->toDateString(),
                    'decided_at' => $claim->decided_at?->toDateString(),
                    'votes_for' => $pending ? null : $claim->votes_for,
                    'votes_against' => $pending ? null : $claim->votes_against,
                    'cast' => $count['cast'] ?? null,
                    'size' => $count['size'] ?? null,
                    'has_voted' => $pending && $seat !== null && in_array((string) $seat->id, $count['seats'], true),
                    'can_vote' => $pending && $onPanel && ! in_array((string) $seat->id, $count['seats'], true)
                        && in_array($case->status, CaseService::CLAIM_STATUSES, true),
                ];
            })->all(),
        ];
    }

    /**
     * The jury draw — pool size + seats/alternates and the published seed's
     * audit-chain link (the draw is reproducible; anyone can verify it).
     *
     * @return array<string, mixed>|null
     */
    private function juryProps(CourtCase $case, bool $forCourt = false): ?array
    {
        $jury = $case->jury;

        if ($jury === null) {
            return null;
        }

        // Ruling 2026-12-19: the court sees each juror and the stage of each (first 60 rows).
        $members = ! $forCourt ? collect() : \App\Models\JuryMember::query()
            ->where('jury_id', (string) $jury->id)
            ->whereNull('deleted_at')
            ->with('user:id,name,display_name')
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(60)
            ->get();
        $votes = app(\App\Services\Judiciary\JuryVotes::class)->count($jury);

        return [
            'drawn' => true,
            'jurors' => (int) $jury->seats,
            'alternates' => (int) $jury->alternates,
            'pool_size' => (int) $jury->pool_size,
            'pool_label' => trans_choice('{1} :count eligible jurisdictionally associated resident of :jurisdiction|[2,*] :count eligible jurisdictionally associated residents of :jurisdiction', (int) $jury->pool_size, [
                'count' => \App\Support\ReaderLanguage::number((int) $jury->pool_size),
                'jurisdiction' => $jury->eligibleJurisdiction?->name ?? __('the jurisdiction'),
            ]),
            'seed_audit_href' => '/audit-chain',
            'status' => (string) $jury->status,
            'seated' => $votes['seated'],
            'votes_cast' => $votes['votes_cast'],
            // Ruling 2026-12-19, typed (jury-not-agree): the votes cast differ. No word on how a juror voted.
            'split' => $case->status === CourtCase::STATUS_DELIBERATION && $votes['split'],
            // Row W-1007: the time the judge set for the jury, and the state the three orders are for
            // (votes that differ, or a juror with no vote after the time).
            'vote_due_at' => $votes['due_at']?->toDateString(),
            'time_passed' => $votes['time_passed'],
            'not_agreed' => $case->status === CourtCase::STATUS_DELIBERATION && $votes['not_agreed'],
            'can_set_time' => $case->status === CourtCase::STATUS_DELIBERATION && $votes['due_at'] === null && ! $votes['not_agreed'],
            'members' => $members->map(fn ($m) => [
                'id' => (string) $m->id,
                'name' => (string) ($m->user?->display_name ?: $m->user?->name ?: __('Juror')),
                'seat_kind' => (string) $m->seat_kind,
                'status' => (string) $m->screening_status,
            ])->all(),
        ];
    }

    private function severityLabel(CourtCase $case): string
    {
        if ($case->court_severity !== null) {
            return $this->severityDisplay()[$case->court_severity] ?? ucfirst((string) $case->court_severity);
        }

        if ($case->claimed_severity !== null) {
            $label = $this->severityDisplay()[$case->claimed_severity] ?? ucfirst((string) $case->claimed_severity);

            return __(':label (claimed)', ['label' => $label]);
        }

        return __('Pending classification');
    }

    /**
     * Whether the viewer is a SEATED judge of this case's court (R-19/R-20).
     * Mirrors JudicialActor::seat — the engine re-asserts it on every POST.
     */
    private function isSeatedJudge(?User $user, CourtCase $case): bool
    {
        if ($user === null) {
            return false;
        }

        return JudicialSeat::query()
            ->where('judiciary_id', (string) $case->judiciary_id)
            ->where('user_id', (string) $user->getKey())
            ->where('status', JudicialSeat::STATUS_SEATED)
            ->exists();
    }

    /**
     * Whether the viewer is an active PARTY to the case (IO-2 appeal standing).
     * Mirrors the AppealFiling handler's check — the engine re-asserts it on
     * POST; this only drives the control's enabled state, never a page 403.
     */
    private function isPartyTo(?User $user, CourtCase $case): bool
    {
        if ($user === null) {
            return false;
        }

        return CaseParty::query()
            ->where('case_id', (string) $case->id)
            ->where('party_user_id', (string) $user->getKey())
            ->where('status', CaseParty::STATUS_ACTIVE)
            ->exists();
    }
}
