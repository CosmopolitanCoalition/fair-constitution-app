<?php

namespace App\Services;

use App\Models\Achievement;
use App\Models\JourneyProgress;
use App\Models\User;
use App\Domain\Forms\FormRegistry;
use App\Services\Demo\DemoSessionService;
use App\Services\Flows\FlowActs;
use App\Services\Flows\FlowRegistry;
use App\Support\DemoMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * The journeys engine (mockups-v3-wiring Phase 3c; design contract
 * mockups/v3/journeys/journey.html + config/cga/journeys.php).
 *
 * Two stores, two postures:
 *  - journey_progress — NODE-LOCAL mutable lesson state (steps ticked off).
 *  - achievements    — the append-only earned ledger, sealed to the audit
 *    chain. Completion is a LEDGER EVENT: once a journey completes, its
 *    steps freeze and the medal is permanent.
 *
 * Work row W-0850: each live arc opens its guided flow (config `flow`), and a step is marked from
 * the person's filed record (recordedSteps), never by hand. A real run of the flow that finishes
 * brings the arc up to the record (FlowRuns -> syncForFlow).
 *
 * Soft-gate rule: journeys nudge, they NEVER block — nothing here grants
 * or denies any capability. An achievement never changes a vote, a seat, or
 * what you are allowed to do.
 */
class JourneyService
{
    /** Work row W-0850: the reason a hand mark is refused. */
    public const NOT_ON_RECORD = 'A step is marked from your record when the act is filed. Open the guided flow to do it.';

    /** The module of the entry a public record adds to the chain (PublicRecordService). It is not a filing. */
    private const RECORD_MODULE = 'records';

    public function __construct(
        private readonly AuditService $audit,
        private readonly AchievementService $achievements,
    ) {
    }

    /** The journey_progress row for a user+journey, or null. */
    public function progress(User $user, string $journeyId): ?JourneyProgress
    {
        return JourneyProgress::query()
            ->where('user_id', (string) $user->id)
            ->where('journey_id', $journeyId)
            ->first();
    }

    /**
     * Work row W-0850: the steps the person's own record holds, 0-based, in order. A journey step is
     * marked from the filed record, never by hand:
     *
     *   - a step that names a form is done when the chain holds an accepted filing of that form by
     *     the person (audit_log: actor_user_id, ref = the canonical form id, not rejected);
     *   - every step is done when the person finished the arc's guided flow for real (flow_runs:
     *     mode real, finished, with an accepted act) and the chain holds an accepted filing by the
     *     person of a form that flow files. Steps another office files (a panel order, a count) are
     *     the person's part in that flow.
     *
     * A filing of a demo session that was voided (DemoMode, DemoSessionService::void) is not on the
     * record: its act was removed with the session, so its step is not done.
     *
     * Read only. Bounded by one person and one arc: the forms of one arc and one flow.
     *
     * @return list<int>
     */
    public function recordedSteps(User $user, string $journeyId): array
    {
        $journey = config("cga.journeys.{$journeyId}");
        if (! is_array($journey) || ($journey['status'] ?? null) !== 'live') {
            return [];
        }
        $steps = array_values((array) ($journey['steps'] ?? []));
        $stepForms = array_map(fn ($step) => is_array($step) ? self::canonicalForm($step['form'] ?? null) : null, $steps);
        $flowId = is_string($journey['flow'] ?? null) ? $journey['flow'] : null;
        $flowForms = $flowId !== null ? self::flowForms($flowId) : [];

        $forms = array_values(array_unique(array_filter(array_merge($stepForms, $flowForms))));
        $filed = $forms === [] ? [] : $this->acceptedFilings($user, $forms);

        $flowDone = false;
        if ($flowId !== null && array_intersect($flowForms, array_keys($filed)) !== [] && Schema::hasTable('flow_runs')) {
            $runs = DB::table('flow_runs')
                ->where('user_id', (string) $user->id)
                ->where('flow_id', $flowId)
                ->where('mode', 'real')
                ->whereNotNull('finished_at')
                ->limit(50)
                ->pluck('acts');
            foreach ($runs as $acts) {
                $acts = is_string($acts) ? json_decode($acts, true) : (array) $acts;
                foreach ((array) $acts as $act) {
                    if (is_array($act) && ($act['status'] ?? null) === 'accepted' && empty($act['practice'])) {
                        $flowDone = true;
                        break 2;
                    }
                }
            }
        }

        $done = [];
        foreach ($stepForms as $i => $form) {
            if ($flowDone || ($form !== null && ($filed[$form] ?? []) !== [])) {
                $done[] = $i;
            }
        }

        return $done;
    }

    /**
     * Work row W-0850: writes the steps the record holds into journey_progress. When every step is
     * on the record, the journey completes and the medal is appended (once). A completed journey is
     * frozen: nothing changes. A step that left the record (a voided demo act) leaves the progress.
     *
     * On a demo box the writes belong to the person's demo session (the engine's own posture), so the
     * progress and the medal are removed with the session.
     */
    public function syncFromRecord(User $user, string $journeyId): ?JourneyProgress
    {
        $journey = $this->liveJourneyOrFail($journeyId);
        $recorded = $this->recordedSteps($user, $journeyId);

        return DB::transaction(function () use ($user, $journeyId, $journey, $recorded) {
            // A failure rolls the savepoint back, and the setting with it. On success it is cleared here.
            $demo = $this->joinDemoSession($user);
            $progress = $this->lockedProgress($user, $journeyId);
            if ($progress->completed_at === null && ($progress->exists || $recorded !== [])) {
                $progress->steps_done = $recorded;
                if (count($recorded) === count($journey['steps'])) {
                    $progress->completed_at = now();
                    $this->recordAchievement($user, $journeyId, $journey['title']);
                }
                $progress->save();
            }
            if ($demo) {
                DB::statement("SELECT set_config(?, '', true)", [DemoMode::GUC]);
            }

            return $progress->exists ? $progress : null;
        });
    }

    /**
     * Work row W-0850: the journeys whose guided flow is $flowId are brought up to the record. Called
     * when a real run of that flow finishes (FlowRuns). Never throws: a journey is a nudge, and a
     * failure here must not undo the flow's own finish.
     */
    public function syncForFlow(User $user, string $flowId): void
    {
        foreach ((array) config('cga.journeys', []) as $id => $journey) {
            if (! is_array($journey) || ($journey['flow'] ?? null) !== $flowId || ($journey['status'] ?? null) !== 'live') {
                continue;
            }
            if (! Schema::hasTable('journey_progress')) {
                return;
            }
            try {
                $this->syncFromRecord($user, (string) $id);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Mark one 0-based step done. Work row W-0850: only a step the person's record holds is marked;
     * the call brings the whole arc up to the record (syncFromRecord). A step the record does not
     * hold is refused with the reason. Completion appends the medal, as before.
     */
    public function markStep(User $user, string $journeyId, int $step): JourneyProgress
    {
        $journey = $this->liveJourneyOrFail($journeyId);

        if ($step < 0 || $step >= count($journey['steps'])) {
            throw ValidationException::withMessages([
                'step' => __('Journey [:journey_id] has no step :step.', ['journey_id' => $journeyId, 'step' => $step]),
            ]);
        }
        if (! in_array($step, $this->recordedSteps($user, $journeyId), true)) {
            throw ValidationException::withMessages([
                'step' => __(self::NOT_ON_RECORD),
            ]);
        }

        return $this->syncFromRecord($user, $journeyId);
    }

    /**
     * Work row W-0850: a step is never un-marked by hand. The progress follows the record
     * (syncFromRecord); a completed journey is frozen on the ledger.
     */
    public function unmarkStep(User $user, string $journeyId, int $step): ?JourneyProgress
    {
        $this->liveJourneyOrFail($journeyId);
        $progress = $this->progress($user, $journeyId);

        throw ValidationException::withMessages([
            'step' => $progress?->completed_at !== null
                ? __('This journey is complete: its steps are frozen on your record.')
                : __(self::NOT_ON_RECORD),
        ]);
    }

    /** Every medal the user has earned, newest first (plain arrays). */
    public function achievementsFor(User $user): array
    {
        return Achievement::query()
            ->where('user_id', (string) $user->id)
            ->orderByDesc('earned_at')
            ->get()
            ->map(fn (Achievement $achievement) => [
                'id'         => (string) $achievement->id,
                'award_key'  => $achievement->award_key,
                'title'      => $achievement->title,
                'earned_at'  => $achievement->earned_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    // ─────────────────────────────────────────────────────────── internals

    /** The canonical id of a step's form, or null (no form, or an id the registry does not know). */
    private static function canonicalForm(mixed $form): ?string
    {
        return is_string($form) && FormRegistry::exists($form) ? FormRegistry::canonical($form) : null;
    }

    /**
     * The engine forms a guided flow files: each act step's form, and the forms its service names
     * (FlowActs::SERVICES `forms`).
     *
     * @return list<string>
     */
    public static function flowForms(string $flowId): array
    {
        $def = app(FlowRegistry::class)->get($flowId);
        if ($def === null) {
            return [];
        }
        $out = [];
        foreach ((array) ($def['steps'] ?? []) as $step) {
            $act = is_array($step) ? ($step['act'] ?? null) : null;
            if (! is_array($act)) {
                continue;
            }
            if (is_string($act['form'] ?? null)) {
                $out[] = self::canonicalForm($act['form']);
            }
            if (is_string($act['service'] ?? null)) {
                foreach ((array) (FlowActs::SERVICES[$act['service']]['forms'] ?? []) as $form) {
                    $out[] = self::canonicalForm($form);
                }
            }
        }

        return array_values(array_unique(array_filter($out)));
    }

    /**
     * The person's accepted filings of the given forms: form => list of filing times. A filing of a
     * voided (or voiding) demo session is left out.
     *
     * Only the engine's own entry of a filing counts. A handler that publishes a public record adds a
     * second entry with the same form and person (PublicRecordService: module `records`). That entry
     * names no demo session, so it would keep a voided demo act on the record.
     *
     * @param  list<string>  $forms
     * @return array<string, list<Carbon>>
     */
    private function acceptedFilings(User $user, array $forms): array
    {
        if (! Schema::hasTable('audit_log')) {
            return [];
        }
        $rows = DB::table('audit_log')
            ->where('actor_user_id', (string) $user->id)
            ->where('rejected', false)
            ->whereIn('ref', $forms)
            ->get(['ref', 'module', 'occurred_at', 'payload'])
            ->reject(fn ($row) => (string) $row->module === self::RECORD_MODULE)
            ->values();

        $sessions = [];
        foreach ($rows as $row) {
            $payload = is_string($row->payload) ? json_decode($row->payload, true) : (array) $row->payload;
            $session = is_array($payload) ? ($payload['_demo']['session'] ?? null) : null;
            $row->demo = is_string($session) ? $session : null;
            if ($row->demo !== null) {
                $sessions[$row->demo] = true;
            }
        }
        $voided = [];
        if ($sessions !== [] && Schema::hasTable('demo_sessions')) {
            $voided = DB::table('demo_sessions')
                ->whereIn('id', array_keys($sessions))
                ->where(fn ($q) => $q->whereNotNull('voided_at')->orWhereNotNull('void_started_at'))
                ->pluck('id')->map(fn ($id) => (string) $id)->flip()->all();
        }

        $out = [];
        foreach ($rows as $row) {
            if ($row->demo !== null && isset($voided[$row->demo])) {
                continue;
            }
            $out[(string) $row->ref][] = Carbon::parse($row->occurred_at);
        }

        return $out;
    }

    /**
     * On a demo box the journey writes belong to the person's demo session, as an engine filing's
     * do (ConstitutionalEngine): the capture trigger records them and the void removes them.
     */
    private function joinDemoSession(User $user): bool
    {
        if (! DemoMode::active() || DB::getDriverName() !== 'pgsql') {
            return false;
        }
        $id = app(DemoSessionService::class)->currentId((string) $user->id);
        if ($id === null) {
            return false;
        }
        DB::statement('SELECT set_config(?, ?, true)', [DemoMode::GUC, $id]);

        return true;
    }

    /** @return array{title: string, steps: list<string>, status: string, cls: string} */
    private function liveJourneyOrFail(string $journeyId): array
    {
        $journey = config("cga.journeys.{$journeyId}");

        if (! is_array($journey)) {
            throw ValidationException::withMessages([
                'journey' => __('Unknown journey [:journey_id].', ['journey_id' => $journeyId]),
            ]);
        }

        if (($journey['status'] ?? null) !== 'live') {
            throw ValidationException::withMessages([
                'journey' => __('Journey [:journey_id] is not live yet. Planned journeys cannot be marked.', ['journey_id' => $journeyId]),
            ]);
        }

        return $journey;
    }

    /** The progress row, created if missing, locked for the transaction. */
    private function lockedProgress(User $user, string $journeyId): JourneyProgress
    {
        $progress = JourneyProgress::query()
            ->where('user_id', (string) $user->id)
            ->where('journey_id', $journeyId)
            ->lockForUpdate()
            ->first();

        return $progress ?? new JourneyProgress([
            'user_id'    => (string) $user->id,
            'journey_id' => $journeyId,
            'steps_done' => [],
        ]);
    }

    /**
     * Append the achievement to the earned ledger, idempotently, sealed to
     * the audit chain. `insertOrIgnore` (ON CONFLICT DO NOTHING) is the
     * unique-violation catch: the partial-unique (user_id, award_key)
     * index guarantees at most one row per person per award, and a
     * concurrent duplicate simply inserts nothing — the transaction is
     * never aborted mid-flight.
     */
    private function recordAchievement(User $user, string $journeyId, string $title): void
    {
        // DELEGATED (K-2, 2026-07-26). The insert used to live here; it now
        // lives in AchievementService, which is the single writer of the
        // ledger. An append-only table with two writers is two places to get
        // idempotency and chain-sealing right, and only one of them would have
        // been kept in step as the catalogue grew past the 13 arcs.
        //
        // A completed arc is EARNER_SELF by definition — the person who ticked
        // the steps is the person who earns it — so this is the self path, and
        // AchievementService refuses the call if the catalogue ever disagrees.
        //
        // $title is intentionally unused: the ledger stores the catalogue's
        // i18n KEY, not the English arc title, because the row is write-once
        // and federates. Kept in the signature so the call site still reads as
        // "record this arc's achievement".
        $this->achievements->awardSelf($user, $journeyId);
    }
}
