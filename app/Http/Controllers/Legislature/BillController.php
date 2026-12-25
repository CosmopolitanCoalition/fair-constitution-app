<?php

namespace App\Http\Controllers\Legislature;

use App\Services\Legislature\BillReadings;
use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Legislature\Concerns\ResolvesChamber;
use App\Http\Presenters\ChamberVotePresenter;
use App\Models\Bill;
use App\Models\BillVersion;
use App\Models\ChamberVote;
use App\Models\Committee;
use App\Models\ConstitutionalChallenge;
use App\Models\Legislature;
use App\Models\LegislatureSession;
use App\Models\PublicRecord;
use App\Models\SettingChange;
use App\Services\ConstitutionalValidator;
use App\Services\SettingsResolver;
use App\Support\ReaderLanguage;
use App\Support\SurfaceMeta;
use App\Support\BillWorkspace;
use App\Support\JurisdictionContext;
use App\Support\TextDiff;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * FE-C4 — Bills + BillDetail (PHASE_C_DESIGN_frontend.md §B.3/§B.4;
 * surfaces legislature/bills + legislature/bill-detail).
 *
 *   GET  /legislatures/{legislature}/bills           — registry + intro FormCard
 *   POST /legislatures/{legislature}/bills           — F-LEG-003 introduction
 *   POST /legislatures/{legislature}/bills/validate  — PURE bounds pre-flight
 *        (no filing, no audit row — the live inline validator; the real
 *        rejection record is written when an out-of-range INTRODUCTION is
 *        actually filed)
 *   GET  /bills/{bill}                               — full lifecycle detail
 *   POST /bills/{bill}/refer                         — referral / direct-to-floor
 *        motion (F-LEG-007, needs the open session) or the chair's
 *        F-CHR-003 referral-to-floor after a passed committee vote
 *
 * Public read; introduction and referral gate on the engine (R-09/R-12).
 */
class BillController extends Controller
{
    use ResolvesChamber;

    public function __construct(
        private readonly ConstitutionalEngine $engine,
        private readonly ConstitutionalValidator $validator,
        private readonly ChamberVotePresenter $votes,
        private readonly SettingsResolver $settings,
    ) {
    }

    // =========================================================================
    // GET /legislatures/{legislature}/bills
    // =========================================================================

    public function index(Request $request, Legislature $legislature): Response
    {
        $legislature->loadMissing('jurisdiction');

        $viewer = $this->viewerMember($legislature, $request->user());

        $bills = Bill::query()
            ->where('legislature_id', $legislature->id)
            ->with(['sponsor.user:id,name,display_name', 'enactedLaw:id,act_number,enacting_bill_id'])
            ->orderByDesc('introduced_at')
            ->get();

        $committees = Committee::query()
            ->where('legislature_id', $legislature->id)
            ->whereNot('status', Committee::STATUS_DISSOLVED)
            ->get(['id', 'name', 'status'])
            ->keyBy('id');

        $challengesByLaw = $this->challengesByLaw($bills);

        return Inertia::render('Legislature/Bills', [
            'surface'     => SurfaceMeta::for('legislature/bills'),
            'legislature' => $this->legislatureProps($legislature),
            'machine'     => config('cga.state_machines.bill'),
            'bills'       => $bills->map(fn (Bill $bill) => [
                'id'            => (string) $bill->id,
                'href'          => $bill->shortPath(), // lane qr-short-links: the short address of the bill
                'title'         => $bill->title,
                'sponsor'       => ['name' => $this->memberDisplayName($bill->sponsor)],
                'status'        => $bill->status,
                'act_type'      => $bill->act_type,
                'scale_label'   => $this->scaleLabel($bill),
                'scope_label'   => $this->scopeLabel($bill),
                'introduced_at' => $bill->introduced_at?->toIso8601String(),
                'committee'     => $bill->committee_id !== null && $committees->has((string) $bill->committee_id)
                    ? ['id' => (string) $bill->committee_id, 'name' => $committees[(string) $bill->committee_id]->name]
                    : null,
                'enacted_law'   => $bill->enactedLaw !== null
                    ? ['act_number' => $bill->enactedLaw->act_number, 'href' => "/bills/{$bill->id}"]
                    : null,
                'challenge'     => $this->challengeChip($bill, $challengesByLaw),
            ])->values()->all(),
            'filters'     => [
                'status'   => $bills->pluck('status')->unique()->values()->all(),
                'act_type' => $bills->pluck('act_type')->unique()->values()->all(),
            ],
            'introForm'   => $this->introFormOptions($legislature),
            'can'         => ['introduce' => $viewer !== null],
        ]);
    }

    /**
     * Art. IV §5 challenge feed for the registry: one grouped lookup keyed on
     * the bills' enacted-law ids, so a bill whose enacted law is under a
     * constitutional challenge can carry a [Challenged] chip. Batched into a
     * single query (over the covering (challenged_law_id, status) index) rather
     * than one per row. Live challenges sort first, so the chip deep-links the
     * most relevant one when a law carries several.
     *
     * @param  \Illuminate\Support\Collection<int, Bill>  $bills
     * @return \Illuminate\Support\Collection<string, \Illuminate\Support\Collection<int, ConstitutionalChallenge>>
     */
    private function challengesByLaw(\Illuminate\Support\Collection $bills): \Illuminate\Support\Collection
    {
        $lawIds = $bills->pluck('enacted_law_id')->filter()->map(fn ($v) => (string) $v)->unique()->values()->all();

        if ($lawIds === []) {
            return collect();
        }

        return ConstitutionalChallenge::query()
            ->whereIn('challenged_law_id', $lawIds)
            ->orderByRaw(
                'CASE WHEN status IN (?, ?, ?, ?, ?) THEN 0 ELSE 1 END',
                self::ACTIVE_CHALLENGE_STATUSES
            )
            ->orderByDesc('filed_at')
            ->get(['id', 'challenged_law_id', 'status'])
            ->groupBy(fn (ConstitutionalChallenge $c) => (string) $c->challenged_law_id);
    }

    /**
     * The chip for one bill: null unless the bill enacted a law that is under
     * challenge. `active` = the lead (live-preferred) challenge is still open.
     *
     * @param  \Illuminate\Support\Collection<string, \Illuminate\Support\Collection<int, ConstitutionalChallenge>>  $challengesByLaw
     */
    private function challengeChip(Bill $bill, \Illuminate\Support\Collection $challengesByLaw): ?array
    {
        if ($bill->enacted_law_id === null) {
            return null;
        }

        $group = $challengesByLaw->get((string) $bill->enacted_law_id);

        if ($group === null || $group->isEmpty()) {
            return null;
        }

        $lead = $group->first();

        return [
            'id'     => (string) $lead->id,
            'status' => $lead->status,
            'count'  => $group->count(),
            'active' => in_array($lead->status, self::ACTIVE_CHALLENGE_STATUSES, true),
            'href'   => "/constitutional-challenges/{$lead->id}",
        ];
    }

    /** Art. IV §5 challenge states that are still live (not terminally resolved). */
    private const ACTIVE_CHALLENGE_STATUSES = [
        ConstitutionalChallenge::STATUS_FILED,
        ConstitutionalChallenge::STATUS_UNDER_REVIEW,
        ConstitutionalChallenge::STATUS_FINDING_ISSUED,
        ConstitutionalChallenge::STATUS_REMEDY_RECOMMENDED,
        ConstitutionalChallenge::STATUS_LEGISLATIVE_WINDOW_OPEN,
    ];

    /** F-LEG-003 — introduction. */
    public function store(Request $request, Legislature $legislature): RedirectResponse
    {
        $proposed = $request->input('proposed_value');

        $this->engine->file('F-LEG-003', $request->user(), [
            'legislature_id'      => (string) $legislature->id,
            'jurisdiction_id'     => (string) $legislature->jurisdiction_id,
            'title'               => (string) $request->input('title', ''),
            'law_text'            => (string) $request->input('law_text', ''),
            'act_type'            => (string) $request->input('act_type', ''),
            'scale'               => array_values(array_filter((array) $request->input('scale', []))),
            'scope_judiciary_id'  => $request->input('scope_judiciary_id') ?: null,
            'targets_setting_key' => $request->input('targets_setting_key') ?: null,
            'proposed_value'      => is_numeric($proposed) ? $proposed + 0 : $proposed,
            // Phase E Path 1 (IO-3): a remedial bill tagged to the challenge it
            // answers, so ConstitutionalChallengeService::onRemedialEnactment
            // closes the challenge when this bill enacts within the CLK-12 window.
            'targets_challenge_id' => $request->input('targets_challenge_id') ?: null,
            // Court chain lane (W-0688): the named law of a several-law finding.
            'targets_finding_law_id' => $request->input('targets_finding_law_id') ?: null,
        ]);

        return back()->with('status', __('Bill introduced. Version 1 recorded; scale & scope are fixed at introduction (Art. V §4).'));
    }

    /**
     * F-LEG-028 — Cultural Institution Recognition Vote (R-09; Art. V §2). The
     * filing door for the already-registered form: it OPENS a supermajority
     * chamber vote to recognise a (powerless) cultural institution; the
     * cultural_institutions row is created only on adoption. The R-09 seat is
     * enforced by the engine/handler (ChamberActor), not route middleware, so a
     * non-member's filing refuses with citation rather than 404-ing at the door.
     * Adds no form — the count stays put.
     */
    public function proposeCulturalInstitution(Request $request, Legislature $legislature): RedirectResponse
    {
        $data = $request->validate([
            'name'        => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string'],
        ]);

        try {
            $this->engine->file('F-LEG-028', $request->user(), [
                'legislature_id'  => (string) $legislature->id,
                'jurisdiction_id' => (string) $legislature->jurisdiction_id,
                'name'            => $data['name'],
                'description'     => $data['description'] ?? null,
            ]);
        } catch (ConstitutionalViolation $violation) {
            return back()->withErrors([
                'constitution' => $violation->getMessage().' ('.$violation->citation.')',
            ]);
        }

        return back()->with(
            'status',
            __('Cultural-institution recognition proposed (:name). It opens a supermajority chamber vote; the institution is recognised only if the chamber adopts it.', ['name' => $data['name']]),
        );
    }

    /**
     * PURE bounds pre-flight (§B.3/§B.11): validate() without filing.
     * In-range → ok; out-of-range → the PROTECTED validator's rejection
     * verbatim. Nothing is recorded — the rejected=true chain row belongs
     * to a real filing.
     */
    public function validateSetting(Request $request, Legislature $legislature): JsonResponse
    {
        $value = $request->input('value');

        // powers-age lane (W-0716): the age of majority has its own bound and its own act (F-LEG-047).
        if ((string) $request->input('setting_key', '') === \App\Services\Powers\AgeOfMajority::KEY) {
            try {
                \App\Services\Powers\AgeOfMajority::assertInBounds($value);
                app(\App\Services\Powers\PowerRegistry::class)->assertMayUse('age_of_majority', (string) $legislature->jurisdiction_id, 'F-LEG-047');
            } catch (ConstitutionalViolation $violation) {
                return response()->json(['ok' => false, 'message' => $violation->getMessage(), 'citation' => $violation->citation]);
            }

            return response()->json(['ok' => true]);
        }

        try {
            $this->validator->checkSettingChange([
                'setting_key' => (string) $request->input('setting_key', ''),
                'value'       => is_numeric($value) ? $value + 0 : $value,
            ]);
        } catch (ConstitutionalViolation $violation) {
            return response()->json([
                'ok'       => false,
                'message'  => $violation->getMessage(),
                'citation' => $violation->citation,
            ]);
        }

        return response()->json(['ok' => true]);
    }

    // =========================================================================
    // GET /bills/{bill}
    // =========================================================================

    public function show(Request $request, Bill $bill): Response
    {
        $bill->loadMissing(['legislature.jurisdiction:id,name,slug,parent_id,adm_level', 'sponsor.user:id,display_name', 'enactedLaw']);

        $legislature = $bill->legislature;
        $viewer      = $this->viewerMember($legislature, $request->user());

        $versions = BillVersion::query()
            ->where('bill_id', $bill->id)
            ->with('changedBy.user:id,display_name')
            ->orderBy('version_no')
            ->get();

        $current = $versions->firstWhere('version_no', $bill->current_version_no) ?? $versions->last();

        // Latest amendment diff — SERVER-computed (TextDiff), rendered verbatim.
        $diff = null;
        if ($versions->count() >= 2) {
            $previous = $versions->firstWhere('version_no', $bill->current_version_no - 1);

            if ($previous !== null && $current !== null) {
                $diff = [
                    'from_version' => (int) $previous->version_no,
                    'to_version'   => (int) $current->version_no,
                    'segments'     => TextDiff::segments($previous->law_text, $current->law_text),
                ];
            }
        }

        $committeeVote = $this->stageVote($bill, ChamberVote::STAGE_COMMITTEE);
        $floorVote     = $this->stageVote($bill, ChamberVote::STAGE_FLOOR);

        $committee = $bill->committee_id !== null
            ? Committee::query()->find($bill->committee_id, ['id', 'name', 'chair_member_id'])
            : null;

        $openSession = LegislatureSession::query()
            ->where('legislature_id', $legislature->id)
            ->where('status', LegislatureSession::STATUS_OPEN)
            ->orderByDesc('session_no')
            ->first(['id', 'session_no']);

        $isChair = $viewer !== null && $committee !== null
            && (string) ($committee->chair_member_id ?? '') === (string) $viewer->id;

        // Ruling 2026-12-19 (bill-readings): the readings of the bill and what the viewer may do
        // with the next one. BillReadings owns every rule; the buttons only mirror it.
        $readingService = app(BillReadings::class);
        $readings       = $readingService->of($bill);
        $nextReading    = in_array($bill->status, BillReadings::OPEN_STATES, true) ? $readingService->next($bill) : null;
        $speakerId      = $legislature->speaker_id !== null ? (string) $legislature->speaker_id : null;
        $isSpeaker      = $viewer !== null && $speakerId !== null && (string) $viewer->id === $speakerId;
        $mayRead        = $viewer !== null && ($speakerId !== null ? $isSpeaker : (string) $viewer->id === (string) $bill->sponsor_member_id);

        return Inertia::render('Legislature/BillDetail', [
            'surface' => SurfaceMeta::for('legislature/bill-detail'),
            'workspace' => BillWorkspace::for($bill),
            'jurisdictionContext' => $legislature->jurisdiction ? JurisdictionContext::for($legislature->jurisdiction) : null,
            'legislature' => $this->legislatureProps($legislature),
            'bill' => [
                'id'              => (string) $bill->id,
                'title'           => $bill->title,
                'sponsor'         => ['name' => $bill->sponsor?->user?->display_name ?: __('Member')],
                'status'          => $bill->status,
                'act_type'        => $bill->act_type,
                'introduced_at'   => $bill->introduced_at?->toIso8601String(),
                'current_version_no' => (int) ($current?->version_no ?? $bill->current_version_no ?? 1),
                'scale'           => $this->scaleEntries($bill),
                'scope'           => ['label' => $this->scopeLabel($bill)],
                'committee'       => $committee !== null
                    ? ['id' => (string) $committee->id, 'name' => $committee->name, 'href' => "/committees/{$committee->id}"]
                    : null,
                'targets_setting' => $this->targetsSetting($bill),
            ],
            'machine'  => config('cga.state_machines.bill'),
            'readings' => array_map(fn (array $r) => [
                'no' => $r['no'], 'status' => $r['status'], 'recorded_at' => $r['recorded_at'], 'objections' => $r['objections'],
            ], $readings),
            'nextReading' => $nextReading,
            'versions' => $versions->map(fn (BillVersion $version) => [
                'version_no'  => (int) $version->version_no,
                'change_kind' => $version->change_kind,
                'changed_by'  => $version->changedBy?->user?->display_name ?: __('Member'),
                'created_at'  => $version->created_at?->toIso8601String(),
            ])->values()->all(),
            'diff'    => $diff,
            'lawText' => $current?->law_text ?? '',
            'committeeVote' => $committeeVote !== null ? [
                'tally' => $this->votes->tallyProps($committeeVote),
                'casts' => $this->votes->casts($committeeVote),
            ] : null,
            'floorVote' => $floorVote !== null ? [
                'tally' => $this->votes->tallyProps($floorVote),
                'casts' => $this->votes->casts($floorVote),
            ] : null,
            'constituentProcess' => $this->constituentProcess($bill),
            'enactment'          => $this->enactment($bill),
            'openSession'        => $openSession !== null
                ? ['id' => (string) $openSession->id, 'session_no' => (int) $openSession->session_no]
                : null,
            'committees' => Committee::query()
                ->where('legislature_id', $legislature->id)
                ->whereNot('status', Committee::STATUS_DISSOLVED)
                ->get(['id', 'name'])
                ->map(fn (Committee $c) => ['id' => (string) $c->id, 'name' => $c->name])
                ->values()
                ->all(),
            'can' => [
                'castCommittee' => $viewer !== null
                    && $committeeVote !== null
                    && $committeeVote->status === ChamberVote::STATUS_OPEN,
                'castFloor'     => $viewer !== null
                    && $floorVote !== null
                    && $floorVote->status === ChamberVote::STATUS_OPEN,
                'refer'         => $viewer !== null
                    && in_array($bill->status, [Bill::STATUS_INTRODUCED, Bill::STATUS_REFERRED], true),
                'referToFloor'  => $isChair && $bill->status === Bill::STATUS_REPORTED,
                'readingRead'   => $nextReading !== null && $mayRead,
                'readingPass'   => $nextReading !== null && $isSpeaker,
                'readingObject' => $nextReading !== null && $viewer !== null,
                'readingWaive'  => $nextReading !== null && $viewer !== null && $openSession !== null,
            ],
        ]);
    }

    /**
     * POST /bills/{bill}/readings — F-LEG-052: the next reading is read, moved past by the
     * Speaker, or objected to by a member (ruling 2026-12-19, bill-readings).
     */
    public function reading(Request $request, Bill $bill): RedirectResponse
    {
        $action = (string) $request->input('action', 'read');
        $this->engine->file('F-LEG-052', $request->user(), [
            'bill_id'         => (string) $bill->id,
            'jurisdiction_id' => (string) $bill->jurisdiction_id,
            'action'          => $action,
        ]);

        return back()->with('status', match ($action) {
            'pass'   => __('The reading was moved past. It is on the record of the bill.'),
            'object' => __('Your objection is on the record. The reading is read, or the body waives it by a motion.'),
            default  => __('The reading was given. It is on the record of the bill.'),
        });
    }

    /**
     * POST /bills/{bill}/refer — four engine doors:
     *   mode=waive     → F-LEG-007 motion to waive the next reading (ordinary majority)
     *   mode=committee → F-LEG-007 referral motion (names the committee)
     *   mode=floor     → F-LEG-007 direct_to_floor motion
     *   mode=chair     → F-CHR-003 (after a passed committee vote — the
     *                    engine enforces `reported`)
     */
    public function refer(Request $request, Bill $bill): RedirectResponse
    {
        $mode = (string) $request->input('mode', 'floor');

        if ($mode === 'chair') {
            $this->engine->file('F-CHR-003', $request->user(), [
                'bill_id'         => (string) $bill->id,
                'jurisdiction_id' => (string) $bill->jurisdiction_id,
            ]);

            return back()->with('status', __('Referred to the floor. The floor vote is open.'));
        }

        $session = LegislatureSession::query()
            ->where('legislature_id', $bill->legislature_id)
            ->where('status', LegislatureSession::STATUS_OPEN)
            ->orderByDesc('session_no')
            ->first();

        if ($session === null) {
            throw new ConstitutionalViolation(
                __('Referral moves in an open session. Call a session first.'),
                'Art. II §2'
            );
        }

        $this->engine->file('F-LEG-007', $request->user(), [
            'session_id'      => (string) $session->id,
            'jurisdiction_id' => (string) $bill->jurisdiction_id,
            'kind'            => match ($mode) {
                'committee' => 'referral',
                'waive'     => \App\Models\Motion::KIND_WAIVE_READING,
                default     => 'direct_to_floor',
            },
            'text'            => match ($mode) {
                'committee' => __('Refer “:title” to committee', ['title' => $bill->title]),
                'waive'     => __('Waive the next reading of “:title”', ['title' => $bill->title]),
                default     => __('Move “:title” directly to the floor', ['title' => $bill->title]),
            },
            'bill_id'         => (string) $bill->id,
            'committee_id'    => $request->input('committee_id'),
        ]);

        return back()->with('status', $mode === 'waive'
            ? __('Motion submitted. If the body adopts it, the next reading is waived.')
            : __('Motion submitted. Adoption applies the referral in the same transaction as the closing vote.'));
    }

    // =========================================================================
    // Props assembly
    // =========================================================================

    private function stageVote(Bill $bill, string $stage): ?ChamberVote
    {
        return ChamberVote::query()
            ->where('votable_type', 'bill')
            ->where('votable_id', $bill->id)
            ->where('stage', $stage)
            ->orderByDesc('opened_at')
            ->with('tallies')
            ->first();
    }

    private function introFormOptions(Legislature $legislature): array
    {
        $jid = (string) $legislature->jurisdiction_id;

        // Scale: the legislature's own jurisdiction + its direct children
        // (the engine validates the full subtree on filing; the picker
        // stays shallow for legibility — deeper ids may be typed by API).
        $scaleOptions = collect([[
            'id'   => $jid,
            'name' => __(':name (whole jurisdiction)', ['name' => $legislature->jurisdiction?->name ?? __('Own jurisdiction')]),
        ]])->concat(
            DB::table('jurisdictions')
                ->where('parent_id', $jid)
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->limit(200)
                ->get(['id', 'name'])
                ->map(fn ($row) => ['id' => (string) $row->id, 'name' => $row->name])
        )->values()->all();

        // The jurisdiction and its ancestors: an encompassing court may hear. The chain is
        // at most a dozen rows, read first by primary key. Folding it into the judiciaries
        // query as an OR over a subselect made the planner scan the whole judiciaries table
        // (minutes on a slow disk); a plain IN-list uses the jurisdiction index.
        $chainIds = array_map(
            static fn ($row) => (string) $row->id,
            DB::select(
                'WITH RECURSIVE chain AS (
                    SELECT id, parent_id FROM jurisdictions WHERE id = ?
                    UNION ALL
                    SELECT p.id, p.parent_id FROM chain c
                    JOIN jurisdictions p ON p.id = c.parent_id
                ) SELECT id FROM chain',
                [$jid]
            )
        );

        $scopeOptions = DB::table('judiciaries as jd')
            ->join('jurisdictions as j', 'j.id', '=', 'jd.jurisdiction_id')
            ->whereNull('jd.deleted_at')
            ->whereIn('jd.jurisdiction_id', $chainIds === [] ? [$jid] : $chainIds)
            ->orderBy('j.adm_level', 'desc')
            ->limit(20)
            ->get(['jd.id', 'jd.status', 'j.name', 'jd.court_name', ...(\App\Models\Judiciary::hasSubjects() ? ['jd.subject'] : [])])
            ->map(fn ($row) => [
                'id'    => (string) $row->id,
                // W-0711: a court for one subject shows by its own name, so two courts of a place are told apart.
                'label' => ($row->subject ?? null) !== null ? __(':court (:subject), :name', ['court' => $row->court_name, 'subject' => $row->subject, 'name' => $row->name])
                    : ($row->status === 'forming' ? __(':name judiciary (not yet seated)', ['name' => $row->name]) : __(':name judiciary', ['name' => $row->name])),
                'phase' => $row->status === 'forming' ? 'E' : null,
            ])
            ->values()
            ->all();

        $bounds = ConstitutionalValidator::SETTING_BOUNDS;

        $settingKeys = collect(SettingsController::REGISTER_KEYS)
            ->reject(fn (string $key) => $key === \App\Services\Powers\AgeOfMajority::KEY) // powers-age lane: amended by F-LEG-047, not by a setting bill
            ->map(fn (string $key) => [
                'key'     => $key,
                'label'   => \App\Support\SettingLabels::name($key),
                'current' => $this->settings->resolve($jid, $key),
                'bounds'  => isset($bounds[$key])
                    ? array_intersect_key($bounds[$key], array_flip(['min', 'max', 'allowed', 'citation']))
                    : null,
            ])
            ->values()
            ->all();

        return [
            'scaleOptions' => $scaleOptions,
            'scopeOptions' => $scopeOptions,
            'actTypes'     => [
                ['value' => Bill::TYPE_ORDINARY, 'label' => __('Ordinary act'), 'threshold_gloss' => __('majority of all serving · Art. II §2')],
                ['value' => Bill::TYPE_SETTING_CHANGE, 'label' => __('Amendable setting change'), 'threshold_gloss' => __('majority + pre-vote bounds validation · Art. VII')],
                ['value' => Bill::TYPE_SUPERMAJORITY, 'label' => __('Supermajority act'), 'threshold_gloss' => __('ceil(serving × 2/3) of all serving · Art. VII')],
                ['value' => Bill::TYPE_DUAL_SUPERMAJORITY, 'label' => __('Dual-supermajority act'), 'threshold_gloss' => __('chamber supermajority + 2/3 of constituent jurisdictions · Art. V §6')],
            ],
            'settingKeys'  => $settingKeys,
        ];
    }

    private function targetsSetting(Bill $bill): ?array
    {
        if ($bill->targets_setting_key === null) {
            return null;
        }

        $bounds = ConstitutionalValidator::SETTING_BOUNDS[$bill->targets_setting_key] ?? null;

        return [
            'key'      => $bill->targets_setting_key,
            'current'  => $this->settings->resolve((string) $bill->jurisdiction_id, $bill->targets_setting_key),
            'proposed' => $bill->proposed_value,
            'bounds'   => $bounds !== null
                ? array_intersect_key($bounds, array_flip(['min', 'max', 'allowed', 'citation']))
                : null,
        ];
    }

    private function constituentProcess(Bill $bill): ?array
    {
        $process = DB::table('multi_jurisdiction_votes')
            ->where('subject_type', 'bill')
            ->where('subject_id', (string) $bill->id)
            ->whereNull('deleted_at')
            ->first();

        if ($process === null) {
            return null;
        }

        $consents = DB::table('constituent_consents as cc')
            ->join('jurisdictions as j', 'j.id', '=', 'cc.jurisdiction_id')
            ->where('cc.process_id', $process->id)
            ->get(['j.name', 'cc.result']);

        return [
            'total'    => (int) $process->constituent_total,
            'required' => (int) $process->required,
            'yes'      => (int) $process->yes_count,
            'status'   => $process->status,
            'consents' => $consents->map(fn ($row) => [
                'jurisdiction' => $row->name,
                'result'       => $row->result,
                'act_href'     => null,
            ])->values()->all(),
        ];
    }

    private function enactment(Bill $bill): ?array
    {
        $law = $bill->enactedLaw;

        if ($law === null) {
            return null;
        }

        $change = SettingChange::query()
            ->where('law_id', $law->id)
            ->orderByDesc('applied_at')
            ->first();

        $recordSeq = PublicRecord::query()
            ->where('subject_type', 'law')
            ->where('subject_id', (string) $law->id)
            ->value('audit_seq');

        return [
            'law' => [
                'act_number' => $law->act_number,
                'href'       => '/laws/'.$law->id,
            ],
            'effective_at'   => $law->effective_at?->toIso8601String(),
            'setting_change' => $change !== null ? [
                'key' => $change->setting_key,
                'old' => $change->old_value,
                'new' => $change->new_value,
            ] : null,
            'record_href' => $recordSeq !== null ? "/system/audit-chain?seq={$recordSeq}" : '/system/public-records',
        ];
    }

    private function scaleLabel(Bill $bill): string
    {
        $entries = $this->scaleEntries($bill);

        return $entries === []
            ? __('own jurisdiction')
            : ReaderLanguage::list(array_column($entries, 'name'));
    }

    /** @return list<array{id: string, name: string}> */
    private function scaleEntries(Bill $bill): array
    {
        $ids = array_values(array_map('strval', $bill->scale ?? []));

        if ($ids === []) {
            return [];
        }

        return DB::table('jurisdictions')
            ->whereIn('id', $ids)
            ->get(['id', 'name'])
            ->map(fn ($row) => ['id' => (string) $row->id, 'name' => $row->name])
            ->values()
            ->all();
    }

    private function scopeLabel(Bill $bill): string
    {
        if ($bill->scope_judiciary_id === null) {
            return __('default judiciary (not yet seated)');
        }

        $name = DB::table('judiciaries as jd')
            ->join('jurisdictions as j', 'j.id', '=', 'jd.jurisdiction_id')
            ->where('jd.id', (string) $bill->scope_judiciary_id)
            ->value('j.name');

        return $name !== null ? __(':name judiciary', ['name' => $name]) : __('named judiciary');
    }
}
