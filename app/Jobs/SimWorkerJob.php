<?php

namespace App\Jobs;

use App\Models\SimItem;
use App\Models\SimRun;
use App\Services\Demo\Stages\CohortStage;
use App\Services\Demo\Stages\CountingStage;
use App\Services\Demo\Stages\ElectionStage;
use App\Services\Demo\Stages\GovernanceStage;
use App\Services\Demo\Stages\SeatingStage;
use App\Services\Demo\Stages\TrainingStage;
use App\Services\Demo\Stages\IdentityStage;
use App\Services\AuditService;
use App\Services\Demo\SimStipendBatch;
use App\Support\SimClaims;
use App\Support\SimTimer;
use App\Support\SimWorldCounters;
use App\Support\HostCapacity;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A simulated-world PULL WORKER.
 *
 * Claims one ordinary unit or up to four stipend scopes and executes it until the run stops
 * handing out work or its budget expires. Process count IS concurrency — there
 * is no second width dial, exactly as `HostCapacity`'s docblock says of the
 * autoscale pool.
 *
 * Everything about the shape is inherited from the autoscale worker, because
 * each piece of it was learned from a failure:
 *   · a LEASE row so the live UI can show who is doing what, culled by the pump
 *   · OVER-DISPATCH SELF-CORRECTION — a worker that finds the pool over target
 *     deletes its own lease and leaves, so a double-dispatch cannot compound
 *   · HALT AND BREAKER checked EVERY loop iteration, not once at boot
 *   · a MEMORY CEILING with exit at a claim boundary, because a long-lived PHP
 *     process at planet scale fragments
 *   · SIGTERM stops at the next claim boundary, never mid-item
 *   · `tries = 1`: a failed item becomes a REVIEW row, not a silent retry that
 *     duplicates work the pump would have reclaimed anyway
 *
 * An item that throws is settled as `review` WITH ITS REASON rather than
 * killing the run. Failures never sink a run — the pump's barrier opens on
 * settled, and the acceptance scan reports what refused.
 */
class SimWorkerJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 0;

    /** Stop claiming after this long so a worker recycles rather than ages. */
    private const CLAIM_BUDGET_SECONDS = 3000;

    private const MEMORY_RECYCLE_BYTES = 480 * 1048576;

    private const MAX_CONSECUTIVE_FAILURES = 3;

    private bool $stopping = false;

    private bool $reportsActivity = false;

    private bool $batchesCounters = false;

    /** Last committed lease timestamp, in the database binding's precision. */
    private ?array $lastHeartbeat = null;

    public function __construct(public readonly string $runId)
    {
        $this->onQueue('sim');
    }

    public function handle(): void
    {
        $run = SimRun::find($this->runId);

        if ($run === null || ! $run->isClaimable()) {
            return;
        }

        // Probe once per worker, never per claim. Older installations can
        // keep working until the additive lease migration is applied.
        $this->reportsActivity = \Illuminate\Support\Facades\Schema::hasColumns('sim_worker_leases', ['activity', 'activity_started_at']);
        $this->batchesCounters = SimWorldCounters::available();

        $token = (string) Str::uuid();
        $startedAt = microtime(true);
        $memoryRecycleBytes = self::memoryRecycleBytes();
        $failures = 0;
        $prevEnd = null;          // hrtime mark at the end of the last claim
        $claimsSinceFlush = 0;    // flush the timer every ~25 claims

        DB::table('sim_worker_leases')->insert([
            'id' => $token,
            'run_id' => $run->id,
            'started_at' => now(),
            'last_seen_at' => now(),
            ...$this->activityFields('acquiring'),
        ]);

        if (function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, function () {
                $this->stopping = true;
            });
        }

        try {
            while (true) {
                if ($this->stopping) {
                    break;
                }

                if (microtime(true) - $startedAt > self::CLAIM_BUDGET_SECONDS) {
                    break;
                }

                if (memory_get_usage(true) > $memoryRecycleBytes) {
                    break;
                }

                $itemStarted = hrtime(true);
                // Re-read the run EVERY iteration: halt, pause and phase are all
                // live state, and a worker that caches them keeps working after
                // an operator has told the world to stop.
                $run->refresh();

                if (! $run->isClaimable()) {
                    break;
                }

                // Move the existing clear-claim write to BEFORE acquisition.
                // This adds no per-item lease write and makes a blocked claim
                // visible as acquiring, rather than falsely reporting idle.
                $this->updateLease($token, [
                    'claim_type' => null,
                    'claim_label' => null,
                    'claim_started_at' => null,
                    ...$this->activityFields('acquiring'),
                ]);

                // Housekeeping between items (run refresh, reporting, timer
                // flush). Acquisition is timed SEPARATELY below.
                $batchItems = [];
                $batchPhase = $run->phase === 'stipends';
                if ($prevEnd !== null) {
                    SimTimer::record($batchPhase ? 'stipend_batch.between_claims' : 'lane.between_claims', (int) round((hrtime(true) - $prevEnd) / 1000));
                }
                $claimPart = $batchPhase ? 'stipend_batch.claim' : 'lane.claim_next';
                SimTimer::open($claimPart);
                try {
                    if ($batchPhase) {
                        $batchItems = SimClaims::stipendBatch($run, $token, SimStipendBatch::capacity());
                        $item = $batchItems[0] ?? null;
                    } else {
                        $item = SimClaims::next($run, $token);
                    }
                } finally { SimTimer::close($claimPart); }

                if ($item === null) {
                    $this->updateLease($token, [
                        ...$this->activityFields('waiting'),
                    ]);
                    if ($this->batchesCounters) { SimWorldCounters::flush($this->runId, $token); }
                    // Nothing to claim in the current phase — it has drained,
                    // or every remaining item is running under a sibling worker.
                    // Kick the pump NOW so the phase advances the instant its
                    // work finishes, instead of idling up to a scheduled minute
                    // (that inter-phase wait was ~12 min of a 13-min tiny run).
                    // The Step 3/4 "last lane free signals the stack" pattern:
                    // the pump self-serializes, so concurrent kicks collapse to
                    // one advance, and a premature kick (items still running)
                    // simply no-ops in advancePhase's own drain check.
                    $this->kickPump();
                    break;
                }

                $this->updateLease($token, [
                    'claim_type' => $item->kind,
                    'claim_label' => $batchPhase ? 'stipend batch · '.count($batchItems).' scopes' : $this->label($item),
                    'claim_started_at' => now(),
                    ...$this->activityFields('executing'),
                ]);

                if ($batchPhase) {
                    // The batch owns both money and DONE; never run the generic
                    // settlement/error path afterward or it could overwrite a
                    // committed/fenced item following a lost acknowledgement.
                    $result = app(SimStipendBatch::class)->run($run, $batchItems, $token,
                        fn () => $this->touch($token), fn () => ! $this->stopping);
                    $failures = $result['review'] > 0 ? $failures + 1 : 0;
                    $claimsSinceFlush += $result['done'] + $result['review'];
                    if ($claimsSinceFlush >= 25) {
                        SimTimer::flush((string) $run->id);
                        $claimsSinceFlush = 0;
                    }
                    SimTimer::record('lane.stipend_batch_total', (int) ((hrtime(true) - $itemStarted) / 1000));
                    $prevEnd = hrtime(true);
                    if (($result['released'] > 0 && $result['review'] === 0) || $failures >= self::MAX_CONSECUTIVE_FAILURES) {
                        break; // halt, ownership loss or bounded retry; never spin on a failing batch
                    }
                    continue;
                }

                // Per-stage timing: `stage.<kind>` is the whole execute for that
                // stage, so the page shows which stage owns the run's time.
                $part = 'stage.'.$item->kind;
                SimTimer::open($part);
                try {
                    $metrics = $this->execute($run, $item, $token);
                    SimTimer::close($part);
                    // A stage may return a REVIEW verdict without throwing — a
                    // scan that finds a gap is a settled review outcome, not an
                    // error. `_verdict`/`_reason` steer the settle; absent, the
                    // return is a plain done (every existing stage). The internal
                    // keys never reach the stored metrics.
                    $verdict = ($metrics['_verdict'] ?? null) === SimItem::STATUS_REVIEW
                        ? SimItem::STATUS_REVIEW
                        : SimItem::STATUS_DONE;
                    $reason = $metrics['_reason'] ?? null;
                    unset($metrics['_verdict'], $metrics['_reason']);
                    $this->settleWithCounters($run, $item, $verdict, $metrics, $reason, $token);
                    $failures = 0;
                } catch (\App\Services\Demo\SimRepairPaused $e) {
                    SimTimer::close($part);
                    SimClaims::release($item->id, $token, $e->getMessage());
                    $this->stopping = true;
                } catch (\Throwable $e) {
                    SimTimer::close($part); // no-op if already closed
                    $failures++;

                    $this->settle(
                        $item->id,
                        SimItem::STATUS_REVIEW,
                        ['error' => class_basename($e)],
                        Str::limit($e->getMessage(), 500),
                        in_array($item->kind, ['repair_plan_scope', 'repair_scope'], true) ? $token : null
                    );

                    Log::warning('sim worker item refused', [
                        'run' => $run->id, 'item' => $item->id, 'kind' => $item->kind,
                        'error' => $e->getMessage(),
                    ]);

                    if ($failures >= self::MAX_CONSECUTIVE_FAILURES) {
                        $this->stopping = true; // exit after timing/flush; pump reseeds
                    }
                }

                if (++$claimsSinceFlush >= 25) {
                    if ($this->batchesCounters) { SimWorldCounters::flush($this->runId, $token); }
                    SimTimer::flush((string) $run->id);
                    $claimsSinceFlush = 0;
                }
                SimTimer::record('lane.item_total', (int) ((hrtime(true) - $itemStarted) / 1000));
                $prevEnd = hrtime(true);
            }
        } finally {
            try {
                if ($this->batchesCounters) { SimWorldCounters::flush($this->runId, $token); }
            } finally {
                SimTimer::flush($this->runId); // survive the lane's exit
                // Counter deltas outlive the lease if the worker or merge dies.
                try {
                    DB::table('sim_worker_leases')->where('id', $token)->delete();
                } catch (\Throwable) {
                }
            }
        }
    }

    private function activityFields(string $activity): array
    {
        return $this->reportsActivity
            ? ['activity' => $activity, 'activity_started_at' => now()]
            : [];
    }

    private static function memoryRecycleBytes(): int
    {
        // Horizon checks its limit only when this long-lived job returns.
        return min(self::MEMORY_RECYCLE_BYTES, HostCapacity::workerRecycleHeavyMb() * 1048576);
    }

    /** Dispatch one claimed unit to its stage. */
    private function execute(SimRun $run, object $item, string $token): array
    {
        if (in_array($item->kind, ['repair_plan_scope', 'repair_scope'], true)) {
            // Repair actions own their atomic audit/receipt boundaries. Do not
            // leave their audit evidence in an outer volatile worker buffer.
            return app(\App\Services\Demo\SimRepairService::class)->run($run, $item,
                fn () => $this->touchRepair($token), $item->kind === 'repair_plan_scope');
        }
        $options = $run->options ?? [];
        $version = (int) ($options['version'] ?? 1);

        // HEARTBEAT (W7 item 1): a closure the stage calls at each chunk
        // boundary so a long item keeps its lease fresh. Without it a worker
        // busy longer than the pump's 2-minute live horizon looks dead and is
        // double-dispatched. Mirrors ProvisionWorkerJob's $beat.
        $beat = fn () => $this->touch($token);

        // AUDIT BATCH (perf, operator 2026-09-06 — "one stamp for a bunch of
        // transactions"). Every constitutional act this item files buffers into
        // ONE hash-chained entry, taking the global append lock once instead of
        // once per act. This is the proven Step 4 LegislatureUnitProcessor
        // pattern; the heavy stages (governance, judiciary, civics with its CGC
        // charters and board seatings and co-determination) file many acts per
        // item, so batching them directly cuts the serial audit-chain
        // bottleneck. A stage that throws discards its buffered acts — the item
        // settles review and re-runs, re-auditing idempotently — so a partial
        // filing never leaves a half-batched entry.
        $audit = app(AuditService::class);
        $audit->beginBatch();

        try {
            $result = match ($item->kind) {
            'cohort_scope' => CohortStage::run(
                (string) $item->jurisdiction_id,
                (string) $run->id,
                $version,
                (int) ($options['turnout_pct'] ?? CohortStage::DEFAULT_TURNOUT_PCT),
                $beat,
            ),
            'identity_batch' => IdentityStage::run(
                (string) $item->jurisdiction_id,
                (string) $run->id,
                $version,
                $beat,
                (float) ($options['sample_pct'] ?? 1.0),
            ),
            'election_scope' => ElectionStage::run(
                (string) $item->jurisdiction_id,
                (string) $run->id,
                $version,
                $beat,
                (bool) ($options['no_floor'] ?? false),
            ),
            // Counting and seating carry an ELECTION, not a jurisdiction — the
            // election is the unit both the count batches over and
            // certification acts on. The id rides in `race_id`, which is the
            // item's spare reference column.
            'count_election' => CountingStage::run(
                (string) $item->race_id,
                (string) $run->id,
                $version,
                $beat,
            ),
            'seat_scope' => SeatingStage::run(
                (string) $item->race_id,
                (string) $run->id,
                $version,
                $beat,
            ),
            // The growth dial matures the PLACE (committees → K, departments →
            // D), so it is jurisdiction-scoped like cohort/seating, not
            // election-scoped like counting. It files the real F-LEG-009/014/016
            // acts and defers-with-reason where a chamber cannot yet grow.
            'governance_scope' => GovernanceStage::run(
                (string) $item->jurisdiction_id,
                (string) $run->id,
                $version,
                $beat,
            ),
            // The bench (2026-08-08): F-LEG-017 creation + per-seat F-LEG-021
            // constituent nominations through the real forms — the sim's
            // courtrooms stop being empty shells. Jurisdiction-scoped like
            // governance; defers-with-reason where formation cannot pass yet.
            'judiciary_scope' => \App\Services\Demo\Stages\JudiciaryStage::run(
                (string) $item->jurisdiction_id,
                (string) $run->id,
                $version,
                $beat,
            ),
            // Census-flavored orgs + bills (2026-08-08, rubric B): real
            // per-capita rates, sampled rows, true counts in metrics.
            'civics_scope' => \App\Services\Demo\Stages\CivicsStage::run(
                (string) $item->jurisdiction_id,
                (string) $run->id,
                $version,
                $beat,
            ),
            // Pre-train the jurisdiction's seated holders so the walk shows a
            // trained fleet (W7 item 7). The catalog was armed at the phase
            // transition; this files F-EDU-001 per holder, idempotent.
            'training_scope' => TrainingStage::run(
                (string) $item->jurisdiction_id,
                (string) $run->id,
                $version,
                $beat,
            ),
            // The money plane (W7 item 8): the civic stipend for this
            // jurisdiction's residents, through the real F-TRE-004.
            'stipend_scope' => \App\Services\Demo\Stages\StipendStage::run(
                (string) $item->jurisdiction_id,
                (string) $run->id,
                $version,
                $beat,
            ),
            // The acceptance scan (G1): read this jurisdiction's OWN artifacts
            // and return done, or review-with-gaps via `_verdict`/`_reason` in
            // the result. It files no constitutional act (the audit batch
            // commits nothing) — a pure read that settles the item.
            'verify_scope' => \App\Services\Demo\Stages\VerifyStage::run(
                (string) $item->jurisdiction_id,
                (string) $run->id,
                $version,
                $beat,
            ),
            // Stages land here as they are built; an unknown kind is a REVIEW
            // row naming itself rather than a crash.
            default => throw new \RuntimeException("No stage is wired for item kind '{$item->kind}'."),
            };
        } catch (\Throwable $e) {
            // Drop the buffered acts and end the batch cleanly; the item settles
            // review and its re-run re-audits.
            $audit->batchTruncate(0);
            $audit->commitBatch('simworld', 'sim.'.$item->kind.'.aborted');
            throw $e;
        }

        // Training completions MUST stay individually queryable: the gate reads
        // per-user F-EDU-001 rows, and the collapsing commitBatch buried them in
        // one entry's JSON, so every official read as untrained and the sim's
        // committee/court acts were refused (San Marino, 2026-09-07). Flush this
        // item's acts as individual chained rows in one bulk insert instead —
        // same lock-once discipline, same rows append() would have written.
        // Every other kind keeps the collapsed one-entry-per-item form.
        SimTimer::open('audit.commit');
        try {
            if ($item->kind === 'training_scope') {
                $audit->commitBatchIndividual();
            } else {
                // One hash-chained entry for the whole item, the global lock taken once.
                $audit->commitBatch(
                    'simworld',
                    'sim.'.$item->kind,
                    'WF-SYS-04',
                    ! empty($item->jurisdiction_id) ? (string) $item->jurisdiction_id : null,
                );
            }
        } finally {
            SimTimer::close('audit.commit');
        }

        return $result;
    }

    /**
     * Advance the phase NOW instead of waiting for the scheduled minute tick.
     * Best-effort: a short non-blocking lock dedups the sibling workers that
     * drain together, so one runs the pump and the rest fall through; the
     * pump's own lock is the real serializer. If Redis or the pump is briefly
     * unavailable the scheduled tick is still the backstop, so a failed kick is
     * swallowed — it only ever costs a minute, never correctness.
     */
    private function kickPump(): void
    {
        $kick = Cache::lock('sim:pump:kick', 30);

        if (! $kick->get()) {
            return;
        }

        try {
            Artisan::call('sim:pump');
        } catch (\Throwable $e) {
            // The scheduled pump remains the backstop.
        } finally {
            $kick->release();
        }
    }

    /** Keep long claims alive; repeated callbacks need not write identical timestamps. */
    private function touch(string $token): void
    {
        $this->updateLease($token, [], heartbeatOnly: true);
    }

    private function touchRepair(string $token): void
    {
        // Domain actions own transactions. Their lease must remain visible to
        // the pump while those transactions run, rather than commit afterward.
        $name = 'sim_repair_heartbeat';
        if (! config('database.connections.'.$name)) {
            config(['database.connections.'.$name => array_replace(DB::connection()->getConfig(), ['name' => $name, 'url' => null])]);
        }
        $connection = DB::connection($name);
        $stamp = $connection->prepareBindings([now()])[0];
        if ($this->lastHeartbeat === [$token, $stamp]) { return; }
        if ($connection->table('sim_worker_leases')->where('id', $token)->update(['last_seen_at' => $stamp]) === 0) {
            throw new \App\Services\Demo\SimRepairPaused('Repair worker no longer owns its lease.');
        }
        $this->lastHeartbeat = [$token, $stamp];
    }

    private function updateLease(string $token, array $patch, bool $heartbeatOnly = false): void
    {
        $connection = DB::connection();
        // Compare the exact value Laravel would send, not a new heartbeat
        // interval. Its normal date binding has second precision. Activity
        // changes always write; only an identical heartbeat-only write skips.
        $stamp = $connection->prepareBindings([now()])[0];
        if ($heartbeatOnly && $this->lastHeartbeat === [$token, $stamp]) {
            return;
        }

        $affected = $connection->table('sim_worker_leases')->where('id', $token)
            ->update([...$patch, 'last_seen_at' => $stamp]);

        // A transaction may roll back. Never use an uncommitted heartbeat
        // (or a missing lease) to suppress a later durable write.
        $this->lastHeartbeat = $affected > 0 && $connection->transactionLevel() === 0
            ? [$token, $stamp]
            : null;
    }

    private function settleWithCounters(SimRun $run, object $item, string $verdict, array $metrics, ?string $reason, string $token): void
    {
        if (in_array($item->kind, ['repair_plan_scope', 'repair_scope'], true)) {
            DB::table('sim_items')->where('id', $item->id)->where('claim_token', $token)->where('status', 'running')
                ->update(['status' => $verdict, 'claim_token' => null, 'metrics' => json_encode($metrics),
                    'reason' => $reason, 'finished_at' => now(), 'updated_at' => now()]);
            return;
        }
        $persist = function () use ($run, $item, $verdict, $metrics, $reason, $token): void {
            $this->settle($item->id, $verdict, $metrics, $reason);
            if ($verdict === SimItem::STATUS_DONE) {
                // Counting must remain bound to the election this scope produced.
                if ($item->kind === 'election_scope' && ! empty($metrics['election_id'])) {
                    DB::table('sim_items')->where('id', $item->id)
                        ->update(['race_id' => (string) $metrics['election_id']]);
                }
                $this->maintainWorldCounters($run, $item->kind, $metrics, $token);
            }
        };
        SimTimer::open('lane.settle');
        try {
            // DONE and its durable counter delta commit or roll back together.
            $hasCounters = $this->batchesCounters && in_array($item->kind,
                ['identity_batch', 'election_scope', 'cohort_scope', 'seat_scope'], true);
            $hasCounters ? DB::transaction($persist) : $persist();
        } finally {
            SimTimer::close('lane.settle');
        }
    }

    private function settle(string $itemId, string $status, array $metrics = [], ?string $reason = null, ?string $token = null): void
    {
        DB::table('sim_items')->where('id', $itemId)->when($token, fn ($q) => $q->where('claim_token', $token)->where('status', 'running'))->update([
            'status' => $status,
            'claim_token' => null,
            'metrics' => json_encode($metrics),
            'reason' => $reason,
            'finished_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function label(object $item): string
    {
        return Str::limit($item->kind.' · '.($item->jurisdiction_id ?? $item->race_id ?? '—'), 155, '');
    }

    /**
     * Maintain the O(1) world counters on the run row (G3). Called once per
     * item that settles DONE. The counts come from the stage's own returned
     * metrics — IdentityStage separates minted from reused, so people_founded
     * grows only by NEW rows. With the delta migration, settlement and the
     * counter delta are atomic, and merging is retry-safe after a worker crash.
     * Older installations retain the previous immediate-increment fallback.
     *
     * @param array<string,mixed> $metrics
     */
    private function maintainWorldCounters(SimRun $run, string $kind, array $metrics, ?string $token = null): void
    {
        if (! self::countersPresent()) {
            return; // additive migration not applied on this box — poll reads zeros
        }

        $inc = [];
        switch ($kind) {
            case 'identity_batch':
                $people = (int) ($metrics['users'] ?? 0);
                $confs  = (int) ($metrics['confirmations'] ?? 0);
                if ($people > 0) {
                    $inc['people_founded'] = $people;
                }
                if ($confs > 0) {
                    $inc['residencies_founded'] = $confs;
                }
                // LAWFUL INACTIVE (ruling 2026-09-19): zero is zero.
                if (($metrics['inactive'] ?? null) === IdentityStage::INACTIVE_ZERO_POPULATION && self::inactiveCountersPresent()) {
                    $inc['places_zero_population'] = 1;
                }
                break;
            case 'election_scope':
                // LAWFUL INACTIVE (same ruling): fewer real residents than the
                // election needs, so the ceiling closed it.
                if (($metrics['inactive'] ?? null) === IdentityStage::INACTIVE_TOO_FEW_RESIDENTS && self::inactiveCountersPresent()) {
                    $inc['places_too_few_residents'] = 1;
                }
                break;
            case 'cohort_scope':
                // One cohort per settled scope.
                $inc['cohorts'] = 1;
                break;
            case 'seat_scope':
                if (($metrics['certified'] ?? false) === true) {
                    $inc['chambers_governed'] = 1;
                }
                break;
        }

        if ($inc === []) {
            return;
        }

        if ($this->batchesCounters && $token !== null) {
            SimWorldCounters::record((string) $run->id, $token, $inc);
        } else {
            DB::table('sim_runs')->where('id', $run->id)->incrementEach($inc, ['updated_at' => now()]);
        }
    }

    /** @var array<string,bool> keyed by connection name */
    private static array $countersPresent = [];

    /** @var array<string,bool> keyed by connection name */
    private static array $inactiveCountersPresent = [];

    /** The 2026-09-19 lawful-inactive counters; a box that did not migrate counts nothing, never throws. */
    private static function inactiveCountersPresent(): bool
    {
        $conn = DB::connection()->getName();

        return (self::$inactiveCountersPresent[$conn] ?? false) ?: (self::$inactiveCountersPresent[$conn] = \Illuminate\Support\Facades\Schema::hasColumn('sim_runs', 'places_too_few_residents'));
    }

    private static function countersPresent(): bool
    {
        $conn = DB::connection()->getName();

        return (self::$countersPresent[$conn] ?? false) ?: (self::$countersPresent[$conn] = \Illuminate\Support\Facades\Schema::hasColumn('sim_runs', 'people_founded'));
    }
}
