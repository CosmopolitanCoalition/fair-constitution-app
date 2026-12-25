<?php

use App\Jobs\ApprovalStandingsRollupJob;
use App\Jobs\EvaluateClocksJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Skip filters for a box that serves pages and cannot afford game-world work (operator order
// 2026-11-01). $worldFrozen: the world's time is stopped, so a daily sweep over its elections,
// employers or jurisdictions finds nothing new and only holds the disk. $enginesOff: the
// run engines (autoscale, provision, sim, geodata) have no run to advance on a serving box.
// Both default to running; CGA_CLOCKS_FROZEN and CGA_ENGINE_PUMPS=false turn them off.
// Lane satellite-node (travel-box-shape): a satellite node keeps the community engine dormant, so both skip there too.
$worldFrozen = fn () => (bool) config('cga.clocks_frozen') || \App\Services\Satellite\NodeKind::isSatellite();
$enginesOff = fn () => ! config('cga.engine_pumps') || \App\Services\Satellite\NodeKind::isSatellite();
// W-0575: with no simulation run in flight the two simulation entries do not start at all: no
// PHP process for sim:pump and no job on the queue. One small indexed read in the tick decides.
// A queued, running or halted run makes both start again at the next minute. A table that cannot
// be read does not stop them: the pump then gives its own answer.
$simIdle = function (): bool {
    try {
        return ! \App\Support\RunsInFlight::active('sim');
    } catch (\Throwable) {
        return false;
    }
};

// ── THE CLOCK (2026-12-16, the Voyager stack of 332 processes) ────────────
// The scheduler container runs `php artisan clock:work`. It starts ONE `clock:tick` each minute
// and never a second one while the first lives. The rules below hold for every entry of this
// file, with no extra text on the entry (App\Support\Clock\ClockGuard, applied at the end):
//   - No second copy of an entry starts while its first copy is alive. The test is the process
//     itself, never a timer. So the number in withoutOverlapping(N) is no longer the guard on
//     this box: a copy that lives longer than N minutes still blocks the next, and a copy that
//     was killed blocks nothing. N only ends a guard held by ANOTHER box (HA).
//   - An entry runs in the small lane of the tick: a branch of the one tick process, no new PHP
//     start. A slow or failed entry does not stop the entries after it. runInBackground() has
//     no effect in the tick; it still counts under a plain `schedule:run`.
//   - ->ownProcess() gives an entry its own background PHP process, started FIRST in the tick
//     and never waited for. The six engine pumps carry it (the lane law of CLAUDE.md).
//   - ->noWait() is for an entry that lives for most of the minute by design.
// A new entry needs none of these marks: write it like its neighbours.
\App\Support\Clock\ClockGuard::register();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ── WI-6: constitutional clock scheduler ─────────────────────────────────
// Run by the `scheduler` container (`php artisan clock:work`, see THE CLOCK above). The
// every-minute sweep fires due clock_timers and evaluates the threshold
// clocks (CLK-05 residency, CLK-06 critical population); the job lands on
// the default Horizon queue. withoutOverlapping guards against a slow
// sweep stacking onto the next minute.
//
// HA (Phase G, Patroni): onOneServer() is the "exactly-one-scheduler-leader"
// guard — a Redis cache lock (CACHE_STORE=redis) so that when the scheduler
// runs on EVERY HA app node, only ONE dispatches each tick. No PHP consensus;
// the lock simply elects a tick-leader. Belt-and-suspenders with the job's
// own LeaderProbe::isPrimary() write-leader gate. On a single node it is a
// no-op (one node always wins the lock).
// CGA_CLOCKS_FROZEN=true freezes the game world's time: the sweep is not
// dispatched, so no timer fires and no threshold clock is evaluated until the
// flag is cleared (due timers then fire in the next sweeps). Explicit demo
// commands that run the sweep themselves are unaffected.
Schedule::job(new EvaluateClocksJob)->everyMinute()->withoutOverlapping()->onOneServer()
    ->skip($worldFrozen);
// powers-age lane (W-0715, W-0716): military resource allocations end on their last day, the way
// emergency powers end at their limit. Household minor marks follow birthdays and the age of
// majority once a day. Nothing due means one small indexed query. Frozen world time stops the
// allocation sweep only; households are real people and keep their real dates.
Schedule::command('powers:end-allocations')->everyMinute()->withoutOverlapping(2)->runInBackground()->onOneServer()
    ->skip($worldFrozen);
Schedule::command('household:age-marks')->dailyAt('00:20')->withoutOverlapping(30)->runInBackground()->onOneServer();
Schedule::command('app:notifications')->everyMinute()->withoutOverlapping(2)->runInBackground()->onOneServer();
// Connected Microsoft and Google accounts: calendar and contacts, copied every half hour. No account connected means one small query.
// The backups run on the plan of the owner (W-0511, W-0513, BackupPlans): people and messages each hour,
// files each night and the whole database not at all, until the owner changes that on the Backups page.
// startsNow() is one small query and one look at the backup folder. It says yes when the newest backup is
// older than the last planned time, or when the owner pressed Back up now. The clock asks it more than
// once for each start, so it changes nothing. tried() runs when the command really starts.
$backupPlans = fn () => app(\App\Services\Backup\BackupPlans::class);
Schedule::command('backup:people')->everyMinute()->when(fn () => $backupPlans()->startsNow('people'))->before(fn () => $backupPlans()->tried('people'))
    ->withoutOverlapping(50)->runInBackground()->onOneServer();
Schedule::command('backup:matrix')->everyMinute()->when(fn () => $backupPlans()->startsNow('matrix'))->before(fn () => $backupPlans()->tried('matrix'))
    ->withoutOverlapping(600)->runInBackground()->onOneServer();
Schedule::command('backup:files')->everyMinute()->when(fn () => $backupPlans()->startsNow('files'))->before(fn () => $backupPlans()->tried('files'))
    ->withoutOverlapping(600)->runInBackground()->onOneServer();
Schedule::command('backup:database')->everyMinute()->when(fn () => $backupPlans()->startsNow('database'))->before(fn () => $backupPlans()->tried('database'))
    ->withoutOverlapping(1440)->runInBackground()->onOneServer();
// The newest checked and sealed backups go to the backup target, each hour at half past. With no target
// set, the delivery ends in one small query.
Schedule::command('backup:deliver')->hourlyAt(30)->withoutOverlapping(600)->runInBackground()->onOneServer();
// Once a month, at night, the newest copy of each kind goes into a scratch place and every row count is
// compared (RestoreDrill). It also starts within a minute when the owner asks for it.
Schedule::command('backup:restore-test')->everyMinute()->when(fn () => app(\App\Services\Backup\RestoreDrill::class)->due() !== [])->withoutOverlapping(1440)->runInBackground()->onOneServer();
// Work row W-0920: a backup that did not run tells the owner, once for each backup. A few file reads.
Schedule::call(fn () => app(\App\Services\Backup\BackupAlerts::class)->missed())->hourlyAt(45)->name('backup-missed')->withoutOverlapping(30)->onOneServer();

Schedule::command('accounts:sync')->everyThirtyMinutes()->withoutOverlapping(20)->runInBackground()->onOneServer();
// W-0514: what each service of this node uses, once an hour. The run is a few small reads. It also measures the scheduler's own container.
Schedule::command('node:measure')->hourlyAt(20)->withoutOverlapping(30)->onOneServer();
// Routines with a time of day start within the minute. Each is claimed for the day first, so it runs once. No routine with a time means one small query.
Schedule::command('routines:run-due')->everyMinute()->withoutOverlapping(5)->runInBackground()->onOneServer();
// Lane timers (W-0623): the backstop for timers and alarms. It sleeps until the next one is due, at most 5 seconds at a time, for most of the minute. No timer means one small query each pass.
Schedule::command('timers:fire')->everyMinute()->withoutOverlapping(2)->runInBackground()->noWait()->onOneServer();
// Join requests, decisions and link endings that another node has not received yet are sent again. Nothing owed means two small queries.
Schedule::command('links:resend')->everyFiveMinutes()->withoutOverlapping(5)->runInBackground()->onOneServer();
// Work rows W-0996 to W-0998: the community rows that wait are copied to the linked nodes, the handover and mesh-setting messages that wait are sent again, and a link whose return the other node did not confirm for the wait of the mesh ends. No linked node means a few small queries.
Schedule::command('federation:copy:push')->everyMinute()->withoutOverlapping(10)->runInBackground()->onOneServer();
// Lane satellite-node (W-0723): an own box catches up with its main node by itself; each link waits its own time, longer after each failed try.
Schedule::command('own-sync:catch-up')->everyMinute()->withoutOverlapping(5)->runInBackground()->onOneServer();
// Work row W-1116: map entries go to the linked nodes, a hidden one is taken back there, and a passed one goes. A node that was away is tried again after five minutes.
Schedule::command('atlas:map-entries')->everyMinute()->withoutOverlapping(10)->runInBackground()->onOneServer();
// Work row W-1116: ask each linked node if it is there, so the mesh status page shows one that stopped. A node that answered in the last five minutes is not asked.
Schedule::command('mesh:check-nodes')->everyMinute()->withoutOverlapping(5)->runInBackground()->onOneServer();
// Consent ledger entries that another node has not received yet are sent again. Nothing owed means one small query.
Schedule::command('consent:resend')->everyFiveMinutes()->withoutOverlapping(5)->runInBackground()->onOneServer();
// resource-offers lane (W-0506): offers, answers and endings that a linked node has not received yet are sent again. Nothing owed means one small query.
Schedule::command('offers:resend')->everyFiveMinutes()->withoutOverlapping(5)->runInBackground()->onOneServer();
// W-1111: offers of a code change, and answers to one, that a linked node has not received yet are sent again. Nothing owed means two small queries.
Schedule::command('code:resend-offers')->everyFiveMinutes()->withoutOverlapping(5)->runInBackground()->onOneServer();
// Work row W-0967: pieces of meeting audio whose queue message was lost are queued again, and the transcripts of ended meetings close. Nothing waiting means two small queries.
Schedule::command('transcripts:pump')->everyMinute()->withoutOverlapping(5)->runInBackground()->onOneServer();
// Row W-1115: the documents that are out at a signing program. No document out means one small query.
Schedule::command('signing:check')->everyFiveMinutes()->withoutOverlapping(30)->runInBackground()->onOneServer();
// Work row W-1119: a recording ends when its meeting closed or its device is silent, and the work on the files of an ended one is queued again when its message was lost. Nothing waiting means two small queries.
Schedule::command('recordings:pump')->everyMinute()->withoutOverlapping(5)->runInBackground()->onOneServer();
// Work row W-0936: the files of docket attachments that left with a demo session are removed from the disk. Nothing to remove means one small query.
Schedule::command('cases:purge-attachments')->hourly()->withoutOverlapping(10)->runInBackground()->onOneServer();
// Lane GF8: one notice for each role a person gained, naming the guide for it. Only people with a notice device; bounded chunks.
Schedule::command('flows:role-notices')->everyTenMinutes()->withoutOverlapping(10)->runInBackground()->onOneServer();
// Lane posts-reach (W-0541): ask each linked node for the posts it offers now, so withdrawn and narrowed posts leave this node. No link means one small query.
Schedule::command('posts:reach-pull')->everyTenMinutes()->withoutOverlapping(10)->runInBackground()->onOneServer();
// Lane media-copies (W-0754): the copy store of post media keeps its size and time, and linked nodes are told to remove copies of deleted or narrowed posts. Nothing kept and nothing held means a few small queries.
Schedule::command('posts:media-copies')->everyFifteenMinutes()->withoutOverlapping(15)->runInBackground()->onOneServer();
// Lane messages-across: messages, read marks and reports that another node has not taken yet are sent again. Nothing waiting means three small indexed reads.
Schedule::command('messages:deliver')->everyMinute()->withoutOverlapping(2)->runInBackground()->onOneServer();
// Copies on other boxes (W-0505): send what is missing, ask holders for proofs, repair bad parts, finish revokes. No copy and nothing held means a few small queries.
Schedule::command('replication:run')->hourlyAt(45)->withoutOverlapping(240)->runInBackground()->onOneServer();
// Domains and certificates: once a day, mark what ends soon and look up the record of verified domains again. No domains means one empty read.
Schedule::command('domains:check')->dailyAt('03:40')->withoutOverlapping(30)->runInBackground()->onOneServer();
// W-0824: each box renews its own certificate. Once a day the box asks again for each certificate that ends within 30 days. No certificate means one read of an empty folder.
Schedule::command('mesh:renew-certs')->dailyAt('04:10')->withoutOverlapping(30)->runInBackground()->onOneServer();
// W-0824: an authority box sends a new grant for each recorded name whose grant ends soon. No recorded grant means one read of a small file.
Schedule::command('mesh:cert-grant refresh')->dailyAt('03:55')->withoutOverlapping(30)->runInBackground()->onOneServer();
// W-0824, W-0673, W-0498: the list of names and certificates for port 443 is kept in step with the certificate folder. No certificate means one read of an empty folder.
Schedule::command('node:tls-sites')->everyTenMinutes()->withoutOverlapping(5)->runInBackground()->onOneServer();
// Relays of ended links end, owed "relay ended" messages are sent again, and a tunnel settings file that exists is kept in step. No relay means one small query.
Schedule::command('node:relay-config --refresh')->everyFiveMinutes()->withoutOverlapping(5)->runInBackground()->onOneServer();
// W-1112: the private network. The boxes ask each other, the rules follow the links, and the files of the two programs are kept in step. No choice made means one small read.
Schedule::command('node:private-network')->everyMinute()->withoutOverlapping(10)->runInBackground()->onOneServer();
// Lane record-translation (W-0705): pending segments of public records are translated in bounded batches. Nothing waiting means two small queries.
Schedule::command('records:translate')->everyFiveMinutes()->withoutOverlapping(10)->runInBackground()->onOneServer();
// Lane node-update (W-0650): the daily release check reads the newest version only when the owner switched it on. It never installs.
Schedule::command('node:update-check')->dailyAt('04:10')->withoutOverlapping(30)->runInBackground()->onOneServer();
// Lane account-close-export (W-0651): old export archives are deleted, stopped exports start again, and closed accounts past their waiting period lose their private rows in batches. Nothing due means three small queries.
Schedule::command('account:upkeep --seconds=60')->everyFifteenMinutes()->withoutOverlapping(5)->runInBackground()->onOneServer();
// Setup flow 17 (W-0782, step G7): guest seats whose page stopped checking, or whose link was cancelled or ran out, become 'left'.
// Bounded: batches of 500 rows, at most 20 batches and 60 seconds a run. A call server that does not answer stops the run
// at once; the next run goes on. Nothing due means one small query.
Artisan::command('guest-calls:sweep {--batch=500} {--batches=20} {--seconds=60}', function () {
    $left = app(\App\Services\Rooms\GuestCalls::class)->sweep(max(1, (int) $this->option('batch')), max(1, (int) $this->option('batches')), max(1, (int) $this->option('seconds')));
    $this->info("Guest seats that left: {$left}");
})->purpose('End guest call seats that are no longer in their call');
Schedule::command('guest-calls:sweep')->everyFiveMinutes()->withoutOverlapping(5)->runInBackground()->onOneServer();

// ── Autoscale pump (pull engine, 2026-07-19) ─────────────────────────────
// THE run's only liveness root. The old self-rescheduling orchestrator tick
// chain died ≥5 times across four runs (horizon crash kills the worker AND
// its successor payload; tries=1 turns any exception into a dead chain) —
// and its watchdog lived in this same file but couldn't be trusted to
// revive a chain whose whole design was the problem. The pump replaces
// both: every minute it advances phases, reclaims stale item/scope claims,
// tops the fixed worker pool back up, and refreshes counters — each duty
// idempotent and seconds-long. If everything else crashes, the next minute
// heals it. runInBackground so a slow pump never delays EvaluateClocksJob;
// withoutOverlapping(2) bounds a killed pump's stale lock: a background pump
// OOM-killed mid-run never releases it, and phase advance lives ONLY here, so
// the run freezes for the whole expiry. The sim:pump lesson (2 min, not 10):
// each duty is idempotent so a double tick is a no-op, and a stale lock clears
// in 2 minutes instead of 10.
Schedule::command('autoscale:pump')
    ->everyMinute()->withoutOverlapping(2)->ownProcess()->onOneServer()
    ->skip($enginesOff);

// ── Step 4 pump (Wave 6): the institution run's liveness root ─────────────
// The same posture applied to institutions: halt/resume, chunked ledger
// seeding, dead-lane reclaims on backend absence, lane seeding to the
// derived pool, counters, the done flip. No-ops in one query when no run is
// live. withoutOverlapping(2): the sim:pump lesson applied to the Step 4 pump
// too — a mid-run OOM kill would otherwise wedge phase advance for 10 minutes;
// each duty is idempotent and seconds-long, so a stale lock clears in 2.
Schedule::command('provision:pump')
    ->everyMinute()->withoutOverlapping(2)->ownProcess()->onOneServer()
    ->skip($enginesOff);

// ── Simulated-world pump (Phase O populate engine, 2026-07-25) ───────────
// The same pattern, third instance (autoscale → geodata plan → simworld).
// A populate run's ONLY liveness root: phase advance, stale-claim reclaim,
// pg-crash breaker, lease cull, counters. Every duty idempotent and
// seconds-long, so a missed tick costs a minute and a double tick costs
// nothing. Phase advance lives HERE and nowhere else — a worker that can
// advance a phase can advance it twice. No-ops in ~1 query when no run is
// live, so it is free to leave scheduled on every instance.
Schedule::command('sim:pump')
    // withoutOverlapping expiry TRIMMED 10 -> 2 min (2026-09-07). A background
    // pump killed mid-run (an operator restart) never releases its lock, and
    // for the whole expiry EVERY scheduled tick is skipped — the run sits frozen
    // between phases. The pump finishes in seconds and a double tick is a no-op
    // (phase advance is idempotent), so a short 2-minute lock is ample and a
    // stale one clears fast.
    ->everyMinute()->withoutOverlapping(2)->ownProcess()->onOneServer()
    ->skip($enginesOff)->skip($simIdle);

// D007: cheap eligibility check on the existing long-running queue. Execution
// ownership and cooldown are rechecked in PostgreSQL, including queued duplicates.
Schedule::job(new \App\Jobs\MaintainSimulationStatisticsJob)
    ->everyMinute()->withoutOverlapping()->onOneServer()->skip($enginesOff)->skip($simIdle);

// ── THE MULTITHREADED CHAIN (operator ruling 2026-08-29) ─────────────────
// A completed official-source download hands off to the MULTITHREADED pull
// engine via control/chain_pull.json — the legacy single-threaded seeder is
// unreachable from the download flow. This tick consumes the marker and
// starts the pull run; guarded, idempotent, ~1 stat call when idle.
// withoutOverlapping expiry TRIMMED 10 -> 2 min (2026-09-08): the sim:pump
// lesson (see above), applied to its geodata sibling. A background tick
// OOM-killed mid-run never releases its lock, so for the whole expiry EVERY
// scheduled tick is skipped and the run sits frozen. The command is
// seconds-long and idempotent, so a 2-minute lock is ample and a stale one
// clears fast.
Schedule::command('geodata:chain-download')
    ->everyMinute()->withoutOverlapping(2)->ownProcess()->onOneServer()
    ->skip($enginesOff);

// ── Geodata pull-engine pump (GEODATA_PULL_ENGINE_PLAN.md, 2026-07-20) ────
// The same pattern, applied to the ETL: a geodata run's DB-side liveness
// root — stale-claim reclaim, pg-crash breaker, phase advance (never in
// workers), lease cull, counters, acceptance-scan dispatch, completion. The
// Python supervisor owns the worker pool; this owns the run state. No-ops in
// ~1 query when no run is live, so it is free to leave scheduled everywhere.
//
// withoutOverlapping expiry TRIMMED 10 -> 2 min (2026-09-08, the WoS D2
// enumerate stall): a geodata:pump OOM-killed mid-run never releases its lock,
// and phase advance lives ONLY here — so for the whole 10-min expiry the run
// sat at `enumerating` with 465 items waiting and 4 idle workers, because no
// tick could advance enumerating -> boundaries. The sim:pump fix above, applied
// to its geodata twin: each duty is seconds-long and idempotent (phase advance
// is a no-op on a double tick), so a 2-minute lock is ample and a stale one
// clears fast.
Schedule::command('geodata:pump')
    ->everyMinute()->withoutOverlapping(2)->ownProcess()->onOneServer()
    ->skip($enginesOff);

// ── Step 3 dashboard snapshot (2026-09-03, the post-reboot disk storm) ────
// Keeps the heavy district-progress aggregates warm off the poll path so a
// page poll never runs the 12-to-18 s ledger scan itself and never trips the
// page's 15 s abort. Viewer-gated: SetupController::refreshProgressSnapshot
// no-ops in one cache read when nobody has the dashboard open, so a closed
// page adds nothing to the run. runInBackground so the scan never delays the
// clock job; withoutOverlapping so a slow scan can't stack.
Schedule::command('autoscale:progress-snapshot')
    ->everyMinute()->withoutOverlapping(5)->ownProcess()->onOneServer()
    ->skip($enginesOff);

// ── Setup progress rollups (G3, 2026-09-13) ─────────────────────────────
// The Step 4 / Step 2 wizard polls read whole-world figures (the provision
// ledger counters, the legislatures count, the ADM-level jurisdictions count,
// the Step 4 summary counts) from a snapshot instead of scanning on every
// poll. This keeps each rollup warm WHILE A VIEWER IS PRESENT — the refresher
// no-ops in one cache read per kind when nobody has the page open, so a closed
// wizard adds nothing. Same viewer-gated pattern as the Step 3 snapshot above.
Schedule::call(fn () => app(\App\Services\Setup\SetupProgressRollup::class)->refreshWatched())
    ->name('setup-progress-rollups')->everyMinute()->withoutOverlapping()->onOneServer();

// ── WI-B3: daily approval standings rollup (ESM-04) ─────────────────────
// Public approval standings aggregate ONCE A DAY per race (Earth-scale
// rule — never per request, never per approval; identities never leave
// the approvals table). One chain entry per race per rollup.
Schedule::job(new ApprovalStandingsRollupJob)->dailyAt('00:10')->withoutOverlapping()->onOneServer()->skip($worldFrozen);
// W-0757: the ballot mixer. Apart from every cast; a vote with few ballots waits for the close.
Schedule::command('ballots:mix')->everyMinute()->withoutOverlapping()->onOneServer()->skip($worldFrozen);
// W4 ⑥ — daily ranked-standings rollup (out-of-band decrypt; the ballot page reads its cache).
Schedule::job(new \App\Jobs\Elections\RankedStandingsRollupJob)->dailyAt('00:15')->withoutOverlapping()->onOneServer()->skip($worldFrozen);

// ── Phase D (D-5): nightly department-report cadence sweep ──────────────
// Reporting cadence is CHARTER data, not a constitutional clock — plain
// due_on + sweep (due → overdue); justified deferral from clock_timers.
Schedule::job(new \App\Jobs\Executive\DepartmentReportSweepJob)->dailyAt('00:20')->withoutOverlapping()->onOneServer()->skip($worldFrozen);

// ── Phase D (D-O4): nightly co-determination sweep (Art. III §6) ────────
// The CLK-05/06 pattern: the event-driven RecomputeWorkerHeadcountJob is
// the cheap path; this sweep re-evaluates every employer with an armed
// CLK-13/14 watcher (covers threshold LOWERING by act) and runs the 48h
// org-board election auto-certify backstop.
Schedule::job(new \App\Jobs\Organizations\EvaluateCoDeterminationJob)->dailyAt('00:25')->withoutOverlapping()->onOneServer()->skip($worldFrozen);

// ── Phase G (G-ID): prune lapsed standing attestations ──────────────────
// They already fail closed on expiry; this keeps the table bounded (minted per
// device, per hour). onOneServer + the write-leader posture as elsewhere.
Schedule::job(new \App\Jobs\Identity\ExpireStandingAttestationsJob)->hourly()->withoutOverlapping()->onOneServer();

// ── Phase K-1 (closeout): daily civic-structure sweep ───────────────────
// Provisions each civically-active jurisdiction's public_square + halls and
// (best-effort) the Matrix topology, and reconciles object subforums to the
// currently-live governance objects. CHARTER cadence, not a constitutional
// clock (the DepartmentReportSweepJob pattern). The on-seating dispatch in
// CertificationService is the event-driven fast path; this is the backstop
// sweep (null ctor arg = ALL STATUS_ACTIVE jurisdictions). A down homeserver
// never fails the sweep — the job is best-effort per jurisdiction.
Schedule::job(new \App\Jobs\EvaluateSocialStructureJob)->dailyAt('00:30')->withoutOverlapping()->onOneServer()->skip($worldFrozen);

// ── Phase I: the nightly REACH snapshot ─────────────────────────────────
// reach = verified residents ÷ population estimate, per place per day. An
// ordinary scheduled job, deliberately OUTSIDE the CLK registry — a gauge, not
// a constitutional clock; a missed night just leaves it a day stale.
//
// onOneServer() elects one tick-leader per cluster and the job's own
// LeaderProbe refuses to write from a demoted replica. Those are the HA axis.
// CI-6 ("only the authoritative instance writes a snapshot") is a SEPARATE,
// per-jurisdiction filter inside the service — a mirror runs its own scheduler
// and wins its own probe, so the scheduler gate alone would let it write for
// places it does not own. Authority is not leadership.
Schedule::job(new \App\Jobs\SnapshotLegitimacyJob)->dailyAt('00:40')->withoutOverlapping()->onOneServer()->skip($worldFrozen);

// ── The nightly world rollup that feeds the Atlas (lane 4, W4①) ─────────
// 00:50 keeps the nightly stagger clear (00:10 approval standings, 00:20
// department reports, 00:25 co-determination, 00:30 social structure, 00:40
// reach) and lands AFTER the reach snapshot on purpose: the Atlas's planet
// reach total is a sum over that night's snapshot rows, so running first would
// publish yesterday's figure. Both gates apply here for the same reason spelled
// out above — onOneServer() + LeaderProbe for HA, and the per-jurisdiction
// authoritative_server_id filter inside WorldStatsService for CI-6.
Schedule::job(new \App\Jobs\SnapshotWorldStatsJob)->dailyAt('00:50')->withoutOverlapping()->onOneServer()->skip($worldFrozen);

// After a PostgreSQL restart, load the hot indexes into the file cache once (operator order
// 2026-11-01: restarts are frequent in development). One query per tick when nothing restarted.
Schedule::command('db:warm-hot --if-restarted --unless-busy')->everyMinute()->withoutOverlapping(30)->runInBackground()->onOneServer();

// Keep Horizon's dashboard metrics fresh.
Schedule::command('horizon:snapshot')->everyFiveMinutes()->onOneServer();

// Resume only requested reports with stalled checkpoints; never start a world report on a timer.
Schedule::call(fn () => app(\App\Services\Economy\CurrencyReportService::class)->resumeStalled())
    ->name('resume-currency-reports')->everyMinute()->withoutOverlapping()->onOneServer();

// Demo sessions whose Laravel session expired are voided like a logout
// (DemoMode ruling C). The command is inert off a scale_demo box.
Schedule::command('demo:void-expired')->everyFiveMinutes()->withoutOverlapping()->onOneServer();

// AC-1: nightly backfill/repair of EARNER_STATE achievements from the fact
// tables. Idempotent, keyset-chunked and resumable, so a nightly pass never
// double-awards and only writes newly-eligible holders. Write-site calls at
// the seat services give immediate awards; this is the backfill door for
// seats minted by other paths and for holders swept before wiring landed.
Schedule::command('achievements:sweep')->dailyAt('01:10')->withoutOverlapping()->onOneServer()->skip($worldFrozen);

// W-0592: drafts that were not changed for 30 days are removed. Small groups, one short pass a day.
Schedule::call(fn () => app(\App\Services\Drafts\Drafts::class)->removeOld())
    ->name('remove-old-drafts')->dailyAt('03:20')->withoutOverlapping()->onOneServer();

// W-0602: a ballot card of the assistant waits ten minutes. Past that time its sealed choices are destroyed.
Schedule::command('assistant:ballot-cards-sweep')->everyMinute()->withoutOverlapping(5)->onOneServer();
// W-1113: a throwaway assistant with no use for seven days is deleted with its conversations. A kept one never is.
Schedule::command('assistant:throwaway-sweep')->dailyAt('03:50')->withoutOverlapping(30)->runInBackground()->onOneServer();
// household-two-box lane (W-0618): household proposals, answers and results that another node has not received yet are sent again. Nothing owed means two small queries.
Schedule::command('household:across-resend')->everyFiveMinutes()->withoutOverlapping(5)->runInBackground()->onOneServer();
// room-behaviour lane (W-0562): a room turn that stayed open past its time is closed and the room's speakers and TV return to their level. Nothing open means two small queries.
Schedule::call(fn () => \Illuminate\Support\Facades\Schema::hasTable('home_room_turns') ? app(\App\Services\HomeRooms\RoomTurns::class)->restoreStale() : 0)
    ->name('room-sound-return')->everyMinute()->withoutOverlapping(5)->onOneServer();
// Lane media-worker (W-0633): sends a step message a media job is owed, for example after a queue worker was killed. With the worker switched off this is one short read.
Schedule::call(fn () => \Illuminate\Support\Facades\Schema::hasTable('media_jobs') ? app(\App\Services\Media\Worker\MediaWorker::class)->kick() : 0)
    ->name('media-worker-kick')->everyMinute()->withoutOverlapping(5)->onOneServer();
// W-0779: sends the next step of a community data download whose worker is gone, for example after a restart of the box. No download means one small read.
Schedule::call(fn () => app(\App\Services\Node\BaselineFetch::class)->wake())
    ->name('baseline-fetch-wake')->everyMinute()->withoutOverlapping(5)->onOneServer();
// W-0793: brings the map data and communities files this box lacks, from any box that has them. A few small reads; the asking and the download run on the queue. A box that lacks nothing does nothing.
Schedule::call(fn () => app(\App\Services\Node\MapFilesKeeper::class)->tick())
    ->name('map-files-keeper')->everyFiveMinutes()->withoutOverlapping(5)->onOneServer();
// Lane post-queue (W-0642): hands each approved outside post whose time has come to its own queued job. The sender checks the approval again. Nothing due means two small indexed queries.
Schedule::call(fn () => \Illuminate\Support\Facades\Schema::hasTable('outside_posts') ? app(\App\Services\Publishing\PostSender::class)->due() : 0)
    ->name('outside-posts-due')->everyMinute()->withoutOverlapping(5)->onOneServer();
// Lane scheduled-stream (W-0645): starts each scheduled room broadcast at its start time and stops it at its end time, through the same methods the room page uses. Nothing due means two short reads.
Schedule::call(fn () => \Illuminate\Support\Facades\Schema::hasTable('broadcast_schedules') ? app(\App\Services\Broadcast\BroadcastSchedules::class)->tick() : 0)
    ->name('broadcast-schedules')->everyMinute()->withoutOverlapping(5)->onOneServer();
// Lane brain-voices (W-0744): a person's local model is kept loaded while a voice display of their household runs. Each person's interval decides; only a server on their own network is called.
Schedule::command('assistant:keep-local-loaded')->everyMinute()->withoutOverlapping(5)->runInBackground()->onOneServer();
// Lane notifier (W-0736): held signals, flood summaries and digests that are due are sent. Nothing held means one small indexed read.
Schedule::command('notifier:release')->everyMinute()->withoutOverlapping(2)->runInBackground()->onOneServer();
// Lane watches (W-0737): the due watches are read, a bounded batch, each at the interval of its kind of source. Nothing due means one small indexed read.
Schedule::call(fn () => \App\Services\Watches\Watches::ready() ? app(\App\Services\Watches\Watches::class)->pollDue() : 0)
    ->name('watches-poll')->everyMinute()->withoutOverlapping(5)->onOneServer();
// Work row W-0544: a stream that goes through a repeater box keeps its place there, and a box hears a permission it missed. Nothing running means two short reads.
Schedule::call(fn () => app(\App\Services\Broadcast\Repeaters::class)->tick())->name('stream-repeaters')->everyMinute()->withoutOverlapping(5)->onOneServer();
// Work row W-0545: the decision of a host reaches a box that missed it, and a broadcast of a room on another box keeps its place in the live list there. Nothing to do means two short reads.
Schedule::call(fn () => app(\App\Services\Broadcast\Cohosts::class)->tick())->name('room-cohosts')->everyMinute()->withoutOverlapping(5)->onOneServer();
// Work row W-1119: a stream that stopped sending leaves the call, and an old send address ends. Nothing to do means one short read.
Schedule::call(fn () => app(\App\Services\Rooms\StreamsIn::class)->tick())->name('streams-in-calls')->everyMinute()->withoutOverlapping(5)->onOneServer();

// Lane monitoring (W-0724, W-0739): reads open Zabbix problems and UniFi device state from the connections people made. Each connection is read once per poll_seconds, in bounded pages.
Schedule::command('monitor:poll')->everyMinute()->withoutOverlapping(10)->runInBackground()->onOneServer();
// Lane node-watch-copies (W-0742, W-0668): check the nodes this node watches, send owed watch messages, send copies to their copy homes. No watch and no copy home means a few small queries.
Schedule::command('node:care-run')->everyMinute()->withoutOverlapping(10)->runInBackground()->onOneServer();
// Lane milestones (W-0706): nightly repair of place milestones and personal economy achievements from the small institutional tables and the economy records. Bounded batches, a saved cursor, idempotent awards.
Schedule::command('milestones:sweep')->dailyAt('01:40')->withoutOverlapping()->onOneServer()->skip($worldFrozen);
// Lane node-mail (W-0501): sends the approved mail of the node's mail account, and keeps the mail server's domain list current. With the server off and nothing approved, each is one small read.
Schedule::command('node:mail-send')->everyMinute()->withoutOverlapping(5)->runInBackground()->onOneServer();
// W-0568, W-0547: copies the inbox of each connected mailbox, and sends their approved mail. No mailbox means one small read.
Schedule::command('mailboxes:run copy')->everyThirtyMinutes()->withoutOverlapping(20)->runInBackground()->onOneServer();
Schedule::command('mailboxes:run send')->everyMinute()->withoutOverlapping(10)->runInBackground()->onOneServer();
// W-0501, W-0683: old rows of the mail log, the password requests and the ended confirmation links are removed in small steps.
Schedule::command('node:mail-upkeep')->dailyAt('03:35')->withoutOverlapping(60)->runInBackground()->onOneServer();
// W-0508: reads the offers of the boxes above, collects the mail of hosted inboxes, and removes mail nobody collected. With no offer and no inbox, a few small reads.
Schedule::command('node:hosted-mail')->everyMinute()->withoutOverlapping(10)->runInBackground()->onOneServer();
Schedule::command('node:mail-config')->everyFiveMinutes()->withoutOverlapping(5)->runInBackground()->onOneServer()
    ->when(fn () => \Illuminate\Support\Facades\Schema::hasTable('node_mail_settings') && app(\App\Services\NodeMail\NodeMailSettings::class)->enabled());
// Lane profile-card (W-0679): proven profile links are checked again on a slow schedule (each read is a queued job), and owed contact exchange messages are sent.
Schedule::command('profile-card:upkeep')->hourly()->withoutOverlapping(30)->runInBackground()->onOneServer();
// Lane credential-homes (W-0681): changed credentials go to the homes the owner chose, removals are sent again, homes whose link ended are removed, and uses of held copies are reported to the origin.
Schedule::command('credential-homes:sync')->everyFiveMinutes()->withoutOverlapping(5)->runInBackground()->onOneServer();
// Lane node-block-receipts (W-0695): answers to filings carried here from another node that the other node has not taken yet are sent again. Nothing owed means one small indexed read.
Schedule::call(fn () => \App\Services\Mesh\FilingAnswers::ready() ? app(\App\Services\Mesh\FilingAnswers::class)->deliverOwed() : 0)
    ->name('filing-answers-resend')->everyFiveMinutes()->withoutOverlapping(5)->onOneServer();
// Lane shared-economy (W-0704): payments to a linked node that wait for its answer are sent again. Nothing held means one small indexed read.
Schedule::command('economy:linked-resend')->everyFiveMinutes()->withoutOverlapping(5)->runInBackground()->onOneServer();
// Lane home-shares (W-0729): writes the home file share settings from the people and households of the node and scans the shared folders. No share sign-in means two small reads.
Schedule::command('folders:generate')->everyMinute()->withoutOverlapping(5)->runInBackground()->onOneServer();

// W-1037: the files of moved sites leave the box after sites.move_keep_days. Nothing due means one small query.
Schedule::command('sites:move clean')->dailyAt('04:35')->withoutOverlapping(30)->runInBackground()->onOneServer();
// W-1107: the search figures of the sites that have a search data connection. No connection means one small indexed read.
Schedule::command('sites:search-figures')->dailyAt('04:20')->withoutOverlapping(60)->runInBackground()->onOneServer();

// W-1114: the export files of other platforms that people sent. The run starts only while a file waits, so nothing due means one small indexed read. A read works for most of the minute and copies films, so the clock does not wait for it.
Schedule::command('archive:read')->everyMinute()->withoutOverlapping(10)->runInBackground()->noWait()->onOneServer()
    ->when(fn () => \App\Services\OutsideArchive\ArchiveFiles::waits());
// W-1114: the own new posts of the connected accounts whose owner switched that on. The run starts only while an account is due, so nothing due means one small indexed read. It waits for outside services, so the clock does not wait for it.
Schedule::command('archive:accounts')->everyMinute()->withoutOverlapping(15)->runInBackground()->noWait()->onOneServer()
    ->when(fn () => \App\Services\OutsideArchive\Connected\ConnectedPosts::waits());
// W-1114: public posts on their way to outside followers. The run starts only while something is due, so nothing due means three small indexed reads. It waits for outside servers, so the clock does not wait for it.
Schedule::command('open-social:send')->everyMinute()->withoutOverlapping(10)->runInBackground()->noWait()->onOneServer()
    ->when(fn () => \App\Services\OpenSocial\SocialSender::waits());
Schedule::command('open-social:send --sweep')->dailyAt('04:55')->withoutOverlapping(30)->runInBackground()->onOneServer();
Schedule::command('archive:read --sweep')->dailyAt('04:50')->withoutOverlapping(30)->runInBackground()->onOneServer();

// W-1050: the state of the open toolkit orders at the print service. No open order means one small indexed read.
Schedule::command('sites:toolkit-orders')->hourly()->withoutOverlapping(30)->runInBackground()->onOneServer();

// W-1120: the costs of the connected paid services for the open accounts. No such account means one small read.
Schedule::command('organizations:read-costs')->dailyAt('05:10')->withoutOverlapping(60)->runInBackground()->onOneServer();

// W-1106: the Discord roles of membership levels that a change missed. No member with a Discord ID means one small read.
Schedule::command('discord:roles-sweep')->hourly()->withoutOverlapping(30)->runInBackground()->onOneServer();

// W-1114: paid ads of own posts: making them paused, starting confirmed ones, stopping, and their results. The run starts only while one is due, so nothing due means one small indexed read. It waits for outside services, so the clock does not wait for it.
Schedule::command('ads:work')->everyMinute()->withoutOverlapping(10)->runInBackground()->noWait()->onOneServer()
    ->when(fn () => \App\Services\Ads\AdCampaigns::waits());
// W-1114: the groups that follow a Discord role, and the rooms of organizations. No linked member and no room means two small reads. It waits for Discord, so the clock does not wait for it.
Schedule::command('org:rooms-sweep')->hourlyAt(20)->withoutOverlapping(30)->runInBackground()->noWait()->onOneServer();

// W-1104: the repeat payments of ended memberships a provider has not ended yet. None open means one small indexed read.
Schedule::command('payments:subscriptions-sweep')->hourly()->withoutOverlapping(30)->runInBackground()->onOneServer();

// W-1117: the balances and transactions of the connected banks and exchanges, a few times a day for each. Nothing due means one small read.
Schedule::command('outside-money:read')->everyTenMinutes()->withoutOverlapping(30)->runInBackground()->onOneServer();

// Lane follower-counts: each connected account one time a day, a bounded number per run. Nothing due means three small reads.
Schedule::command('followers:read')->hourlyAt(35)->withoutOverlapping(50)->runInBackground()->onOneServer();

// The translations board reads every language catalogue for its matrix. On a slow disk the first read takes
// minutes, so the scheduler keeps the kept rows warm: a row is read again only when its files changed.
Schedule::call(function (): void {
    $registry = config('locales.locales', []);
    $dirs = glob(base_path('resources/js/i18n/locales').'/*', GLOB_ONLYDIR) ?: [];
    $codes = array_values(array_intersect(array_keys($registry), array_map('basename', $dirs)));
    foreach (array_chunk($codes, 8) as $some) {
        app(\App\Services\TranslationReviewService::class)->matrix($some);
    }
})->name('translations-matrix-warm')->everyThirtyMinutes()->withoutOverlapping(30)->onOneServer();

// A folder of a person or an organization that a worker made as root goes back to the account of the website.
Schedule::call(fn () => \App\Support\PrivateFilesOwner::giveBack())->name('private-files-owner')->everyFiveMinutes()->withoutOverlapping(5);

// W-1118: how the links to outside chats stand, and whether the bridges run. No linked account means one small query.
Schedule::command('matrix:check-bridges')->everyFifteenMinutes()->withoutOverlapping(30)->runInBackground()->onOneServer();

// THE CLOCK: every entry above gets the presence guard. Keep this the last line of the file.
\App\Support\Clock\ClockGuard::apply(app(\Illuminate\Console\Scheduling\Schedule::class));
