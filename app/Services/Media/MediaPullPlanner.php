<?php

namespace App\Services\Media;

use App\Jobs\Media\PullMediaItemJob;
use App\Models\MediaPull;
use App\Models\MediaPullItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * MediaPullPlanner (W-0448) — the ONE owner of run creation and dispatch, so
 * the Step-2 controller's `start` and the `media:pull` command produce the same
 * run (single-owner rail). It:
 *
 *   - plans items from the catalog (MediaLibraryService::planItems);
 *   - creates the run row and inserts items in bounded chunks (500), a file
 *     already on disk landing as `skipped` (already counted done);
 *   - dispatches pending items two-ended so a monster (a master) starts at
 *     once AND a light (a caption) starts at once — the smalls never stop;
 *   - returns a stale claim to the pool (reclaimStale): a lane killed
 *     mid-item cannot report, so resume, retry, the wizard and every
 *     finishing lane heal it.
 *
 * A folder run stats each source file (a cheap local stat) so bytes_expected is
 * real and the two-ended order is by true size; a web run leaves bytes_expected
 * null and the transfer fills it from the first response, so the order falls
 * back to master > audio > captions.
 */
class MediaPullPlanner
{
    /** Bounded insert size (ETL paradigm: never one unchunked statement). */
    private const INSERT_CHUNK = 500;

    public function __construct(
        private readonly MediaLibraryService $library,
        private readonly MediaFileLedger $ledger,
    ) {}

    /**
     * HALT (escape-hatch law). The ONE owner of halt for the wizard and the
     * CLI. It seizes: every running run flips to halted in one guarded write,
     * whatever its lanes are doing, and nothing about the run can refuse it.
     * A live lane sees the flag at its next tick, keeps its .part and returns
     * its item to the pool; a queued job exits before it claims. The stop
     * costs at most the file in flight, and that file resumes by Range.
     * Returns the count of runs halted.
     */
    public function halt(): int
    {
        $halted = 0;
        foreach (MediaPull::query()->where('status', 'running')->get() as $pull) {
            $n = DB::table('media_pulls')
                ->where('id', $pull->id)
                ->where('status', 'running')
                ->update([
                    'status'     => 'halted',
                    'options'    => json_encode($this->clockStopped($pull)),
                    'updated_at' => now(),
                ]);
            $halted += $n;
        }

        return $halted;
    }

    /**
     * The seconds a run has spent running, with halted time left out. The run
     * keeps `active_seconds` (closed stretches) and `resumed_at` (the start of
     * the open stretch) in its options.
     */
    public function elapsedSeconds(MediaPull $pull): int
    {
        $options = is_array($pull->options) ? $pull->options : [];
        $closed = (int) ($options['active_seconds'] ?? 0);

        if ($pull->status === 'halted') {
            return $closed;
        }

        $from = isset($options['resumed_at']) ? strtotime((string) $options['resumed_at']) : false;
        if ($from === false) {
            $from = $pull->started_at?->getTimestamp() ?? time();
        }
        $to = $pull->status === 'running'
            ? time()
            : ($pull->finished_at?->getTimestamp() ?? time());

        return $closed + max(0, $to - $from);
    }

    /**
     * The live progress of a run: bytes done, an estimate of the bytes left,
     * the measured rate and the time left.
     *
     * The estimate is real. The bytes left of a file whose size is known are
     * exact. A file whose size is not known yet counts as the mean size of the
     * files of its kind (master, audio, captions) that this run has already
     * sized. While a kind with files left has no sized file, there is no
     * estimate and `eta_seconds` is null: the card says so and shows no time.
     * The rate is the run's own bytes over its own running seconds.
     *
     * @return array{elapsed_seconds: int, bytes_done: int, bytes_left: int|null, bytes_total: int|null, rate_bps: int, eta_seconds: int|null, exact: bool}
     */
    public function progress(MediaPull $pull): array
    {
        // Mean known size per kind, over this run's items (bounded by one run).
        $means = [];
        $sized = DB::table('media_pull_items')
            ->where('pull_id', $pull->id)
            ->whereNotNull('bytes_expected')
            ->where('bytes_expected', '>', 0)
            ->groupBy('kind')
            ->selectRaw('kind, sum(bytes_expected) as total, count(*) as n')
            ->get();
        foreach ($sized as $row) {
            $means[(string) $row->kind] = (int) $row->n > 0 ? (float) $row->total / (int) $row->n : 0.0;
        }

        // The files left, summed per kind in the database: the exact bytes left
        // of the sized files, and the count and bytes so far of the unsized.
        $left = 0.0;
        $exact = true;
        $known = true;
        $open = DB::table('media_pull_items')
            ->where('pull_id', $pull->id)
            ->whereIn('status', ['pending', 'running'])
            ->groupBy('kind')
            ->selectRaw(
                'kind, '
                .'sum(case when bytes_expected > 0 then (case when bytes_expected > bytes_done then bytes_expected - bytes_done else 0 end) else 0 end) as sized_left, '
                .'sum(case when bytes_expected > 0 then 0 else 1 end) as unsized_n, '
                .'sum(case when bytes_expected > 0 then 0 else bytes_done end) as unsized_done'
            )
            ->get();
        foreach ($open as $row) {
            $left += (float) $row->sized_left;

            $unsized = (int) $row->unsized_n;
            if ($unsized === 0) {
                continue;
            }
            $exact = false;
            if (! isset($means[(string) $row->kind])) {
                $known = false;

                continue;
            }
            $left += max(0.0, $unsized * $means[(string) $row->kind] - (float) $row->unsized_done);
        }

        $partial = (int) DB::table('media_pull_items')
            ->where('pull_id', $pull->id)
            ->where('status', 'running')
            ->sum('bytes_done');
        $bytesDone = (int) $pull->bytes_done + $partial;

        $elapsed = $this->elapsedSeconds($pull);
        $rate = $elapsed > 0 ? (int) floor($bytesDone / $elapsed) : 0;
        $bytesLeft = $known ? (int) round($left) : null;

        return [
            'elapsed_seconds' => $elapsed,
            'bytes_done'      => $bytesDone,
            'bytes_left'      => $bytesLeft,
            'bytes_total'     => $bytesLeft !== null ? $bytesDone + $bytesLeft : null,
            'rate_bps'        => $rate,
            'eta_seconds'     => $bytesLeft !== null && $rate > 0 && $pull->status === 'running'
                ? (int) ceil($bytesLeft / $rate)
                : null,
            'exact'           => $exact && $known,
        ];
    }

    /**
     * The run's options with the running clock stopped: the open stretch is
     * added to active_seconds and resumed_at is cleared.
     *
     * @return array<string, mixed>
     */
    private function clockStopped(MediaPull $pull): array
    {
        $options = is_array($pull->options) ? $pull->options : [];
        $options['active_seconds'] = $this->elapsedSeconds($pull);
        unset($options['resumed_at']);

        return $options;
    }

    /**
     * The run's options with the running clock started now. A run that
     * finished keeps the time it already ran.
     *
     * @return array<string, mixed>
     */
    private function clockStarted(MediaPull $pull): array
    {
        $options = is_array($pull->options) ? $pull->options : [];
        if ($pull->status !== 'running') {
            $options['active_seconds'] = $this->elapsedSeconds($pull);
            $options['resumed_at'] = now()->toIso8601String();
        }

        return $options;
    }

    /**
     * The source's file list, when the source publishes one
     * (MediaLibraryService::manifestPath). Keyed by the source path, each
     * entry holds the size and the SHA-256 the source promises. One bounded
     * request for one small JSON file. Any failure returns an empty list and
     * the run goes on without it.
     *
     * @return array<string, array{bytes: int|null, sha256: string|null}>
     */
    public function manifest(string $base): array
    {
        $path = $this->library->manifestPath();
        if ($path === null || $base === '') {
            return [];
        }

        try {
            $response = Http::timeout(MediaTransfer::CONNECT_TIMEOUT)
                ->acceptJson()
                ->get($this->library->urlFor($path, $base));
            if (! $response->successful()) {
                return [];
            }
            $files = $response->json('files');
        } catch (\Throwable) {
            return [];
        }

        if (! is_array($files)) {
            return [];
        }

        $out = [];
        foreach ($files as $sourcePath => $entry) {
            if (! is_string($sourcePath) || ! is_array($entry)) {
                continue;
            }
            $bytes = isset($entry['bytes']) && is_numeric($entry['bytes']) && (int) $entry['bytes'] > 0
                ? (int) $entry['bytes']
                : null;
            $sha = isset($entry['sha256']) && is_string($entry['sha256']) && preg_match('/^[0-9a-fA-F]{64}$/', $entry['sha256']) === 1
                ? strtolower($entry['sha256'])
                : null;
            if ($bytes === null && $sha === null) {
                continue;
            }
            $out[ltrim($sourcePath, '/')] = ['bytes' => $bytes, 'sha256' => $sha];
        }

        return $out;
    }

    /** True when a run is already running or halted (only one at a time). */
    public function activePull(): ?MediaPull
    {
        return MediaPull::query()
            ->whereIn('status', ['running', 'halted'])
            ->orderByDesc('created_at')
            ->first();
    }

    /** The latest halted run, or null. */
    public function haltedPull(): ?MediaPull
    {
        return MediaPull::query()->where('status', 'halted')->orderByDesc('created_at')->first();
    }

    /** The latest run of any status, or null. */
    public function latestPull(): ?MediaPull
    {
        return MediaPull::query()->orderByDesc('created_at')->first();
    }

    /**
     * THE STALE-CLAIM RECLAIM (operator order 2026-09-18; WoS demo box run
     * c2c584c0: the kernel killed seven lanes mid-master, each item stayed
     * `running` with no worker, the run never closed, resume found nothing
     * pending and a new run was refused). A `running` item whose row has not
     * been touched for MediaTransfer::staleAfterSeconds() has no worker: it
     * returns to `pending`, its bytes_done kept (the .part resumes by Range).
     * $force returns EVERY running item (the operator states the lanes are
     * dead: after a Horizon restart or a kill). The input is one run's running
     * items, at most the lane count, and each row is written under a status
     * guard so an item that finished between the read and the write is kept.
     *
     * @return list<string> the item ids returned to the pool
     */
    public function reclaimStale(MediaPull $pull, bool $force = false): array
    {
        $ids = $this->staleQuery($pull, $force)->pluck('id')->all();

        $reclaimed = [];
        foreach ($ids as $id) {
            // The same guard as the read: a lane that touched its row since is alive.
            $n = $this->staleQuery($pull, $force)
                ->where('id', $id)
                ->update(['status' => 'pending', 'error' => null, 'updated_at' => now()]);
            if ($n === 1) {
                $reclaimed[] = (string) $id;
            }
        }

        return $reclaimed;
    }

    /** Running items with no movement past the stale window (the status surfaces show it). */
    public function staleCount(MediaPull $pull): int
    {
        return $this->staleQuery($pull, false)->count();
    }

    private function staleQuery(MediaPull $pull, bool $force): \Illuminate\Database\Query\Builder
    {
        $q = DB::table('media_pull_items')
            ->where('pull_id', $pull->id)
            ->where('status', 'running');
        if (! $force) {
            $q->where('updated_at', '<', now()->subSeconds(MediaTransfer::staleAfterSeconds()));
        }

        return $q;
    }

    /**
     * Resume a run. The ONE owner of resume for the wizard control and the
     * media:pull --resume flag (WoS 2026-09-17: the CLI refused a halted run
     * because activePull() counts halted as active, and only the wizard could
     * resume). The stale-claim reclaim runs first, so a resume heals a run
     * whose lanes died (escape-hatch law: the control is never blocked by the
     * state it recovers from).
     *
     *   halted run    flip it to running and dispatch every pending item
     *   running run   dispatch ONLY the items the reclaim returned (its other
     *                 pending items already hold a queued job)
     *
     * $dispatch false is the --sync path (the caller runs the items inline).
     * Returns the count dispatched.
     */
    public function resume(MediaPull $pull, bool $dispatch = true, bool $force = false): int
    {
        if (! in_array($pull->status, ['halted', 'running'], true)) {
            return 0;
        }

        $reclaimed = $this->reclaimStale($pull, $force);

        if ($pull->status === 'running') {
            return $dispatch ? $this->dispatchItems($pull, $reclaimed) : 0;
        }

        $pull->forceFill([
            'options'     => $this->clockStarted($pull),
            'status'      => 'running',
            'finished_at' => null,
            'updated_at'  => now(),
        ])->save();

        return $dispatch ? $this->dispatchPending($pull) : 0;
    }

    /**
     * Called by a lane after it records its item: return any stale claim to
     * the pool and dispatch it (a finished lane heals its dead sibling), then
     * close the run when nothing is pending or running.
     */
    public function settle(string $pullId): void
    {
        $pull = MediaPull::query()->find($pullId);
        if ($pull !== null && $pull->status === 'running') {
            $this->dispatchItems($pull, $this->reclaimStale($pull));
        }

        $this->closeIfDrained($pullId);
    }

    /**
     * Reset a run's failed items to pending, clear the failed counter, mark
     * the run running and (unless $dispatch is false) dispatch. Returns
     * [reset, dispatched]. The single owner for the wizard and the CLI.
     *
     * @return array{0: int, 1: int}
     */
    public function retryFailed(MediaPull $pull, bool $dispatch = true): array
    {
        // A sibling recovery control heals the same state (escape-hatch law):
        // stale claims return to the pool before the failed items reset.
        $this->reclaimStale($pull);

        $reset = DB::table('media_pull_items')
            ->where('pull_id', $pull->id)
            ->where('status', 'failed')
            ->update(['status' => 'pending', 'error' => null, 'updated_at' => now()]);
        if ($reset > 0) {
            $pull->forceFill([
                'options'      => $this->clockStarted($pull),
                'status'       => 'running',
                'items_failed' => 0,
                'finished_at'  => null,
                'updated_at'   => now(),
            ])->save();
        }

        return [$reset, $dispatch ? $this->dispatchPending($pull) : 0];
    }

    /**
     * Create a run and its items. Does NOT dispatch — the caller decides sync
     * or queued.
     *
     * @param  list<string>|null  $subjects
     * @param  list<string>  $kinds
     * @param  array<string, mixed>  $options
     */
    public function create(
        string $source,
        ?array $subjects,
        array $kinds,
        ?string $sourceRef,
        ?string $initiatorUserId = null,
        array $options = [],
    ): MediaPull {
        $plan = $this->library->planItems($subjects, $kinds);

        // A web source may publish a file list (sizes and SHA-256). Its
        // promises go into the integrity record, then the plan is read again:
        // a file on disk that does not match the list is planned as a fetch.
        $manifest = $source === 'web' ? $this->manifest((string) ($sourceRef ?? '')) : [];
        if ($manifest !== []) {
            $promised = [];
            foreach ($plan as $p) {
                $entry = $manifest[ltrim($p['source_path'], '/')] ?? null;
                if ($entry !== null) {
                    $promised[] = ['dest' => $p['dest'], 'bytes' => $entry['bytes'], 'sha256' => $entry['sha256']];
                }
            }
            $this->ledger->expectMany($promised);
            $plan = $this->library->planItems($subjects, $kinds);
        }
        $options['manifest'] = $manifest !== [];
        $options['active_seconds'] = 0;
        $options['resumed_at'] = now()->toIso8601String();

        $folderBase = $source === 'folder' ? (string) ($sourceRef ?? '') : null;

        $pull = new MediaPull;
        $pull->id = (string) Str::uuid();
        $pull->source = $source;
        $pull->source_ref = $sourceRef;
        $pull->status = 'running';
        $pull->options = $options;
        $pull->items_total = count($plan);
        $pull->items_done = 0;
        $pull->items_failed = 0;
        $pull->bytes_total = 0;
        $pull->bytes_done = 0;
        $pull->initiator_user_id = $initiatorUserId;
        $pull->started_at = now();
        $pull->save();

        $skipped = 0;
        $bytesTotal = 0;
        $rows = [];
        $now = now();

        foreach ($plan as $p) {
            $expected = null;
            if ($folderBase !== null && $folderBase !== '') {
                $rel = ltrim($p['source_path'], '/');
                $abs = rtrim(str_replace('\\', '/', $folderBase), '/').'/'.$rel;
                if (! is_file($abs) && stripos($rel, 'Subjects/') === 0) {
                    // A base that points AT the Subjects folder (MEDIA_SOURCE_DIR=E:/Subjects).
                    $abs = rtrim(str_replace('\\', '/', $folderBase), '/').'/'.substr($rel, strlen('Subjects/'));
                }
                if (is_file($abs)) {
                    $expected = (int) filesize($abs);
                    $bytesTotal += $expected;
                }
            }
            $listed = $manifest[ltrim($p['source_path'], '/')]['bytes'] ?? null;
            if ($expected === null && $listed !== null) {
                $expected = (int) $listed;
                $bytesTotal += $expected;
            }

            $rows[] = [
                'id'             => (string) Str::uuid(),
                'pull_id'        => $pull->id,
                'subject'        => $p['subject'],
                'kind'           => $p['kind'],
                'track_name'     => $p['track_name'],
                'source'         => $p['source_path'],
                'dest'           => $p['dest'],
                'bytes_expected' => $expected,
                'bytes_done'     => 0,
                'status'         => $p['status'],
                'attempts'       => 0,
                'error'          => null,
                'created_at'     => $now,
                'updated_at'     => $now,
            ];

            if ($p['status'] === 'skipped') {
                $skipped++;
            }

            if (count($rows) >= self::INSERT_CHUNK) {
                DB::table('media_pull_items')->insert($rows);
                $rows = [];
            }
        }
        if ($rows !== []) {
            DB::table('media_pull_items')->insert($rows);
        }

        // A run that had nothing to do (every file present) is done at birth.
        $pending = $pull->items_total - $skipped;
        $pull->items_done = $skipped;
        $pull->bytes_total = $bytesTotal;
        if ($pending === 0) {
            $pull->status = 'done';
            $pull->finished_at = now();
        }
        $pull->save();

        return $pull;
    }

    /**
     * Dispatch every pending item of a run as a queued job, two-ended. Returns
     * the count dispatched.
     */
    public function dispatchPending(MediaPull $pull): int
    {
        if ($pull->status === 'halted') {
            return 0;
        }

        $items = MediaPullItem::query()
            ->where('pull_id', $pull->id)
            ->where('status', 'pending')
            ->get();

        $ordered = $this->twoEnded($items->all());

        foreach ($ordered as $item) {
            PullMediaItemJob::dispatch($pull->id, $item->id);
        }

        return count($ordered);
    }

    /**
     * Dispatch the named pending items of a run, two-ended (the reclaim's
     * return). A halted run dispatches nothing. Returns the count dispatched.
     *
     * @param  list<string>  $itemIds
     */
    public function dispatchItems(MediaPull $pull, array $itemIds): int
    {
        if ($itemIds === [] || $pull->status === 'halted') {
            return 0;
        }

        $items = MediaPullItem::query()
            ->where('pull_id', $pull->id)
            ->where('status', 'pending')
            ->whereIn('id', $itemIds)
            ->get();

        $ordered = $this->twoEnded($items->all());

        foreach ($ordered as $item) {
            PullMediaItemJob::dispatch($pull->id, $item->id);
        }

        return count($ordered);
    }

    /**
     * Run every pending item inline, in the two-ended order, calling
     * $progress(item, result, index, total) after each. For a box with no
     * Horizon (the --sync path).
     */
    public function runSync(MediaPull $pull, MediaTransfer $transfer, callable $progress): void
    {
        $items = MediaPullItem::query()
            ->where('pull_id', $pull->id)
            ->where('status', 'pending')
            ->get();

        $ordered = $this->twoEnded($items->all());
        $total = count($ordered);

        foreach ($ordered as $i => $item) {
            $fresh = MediaPull::query()->find($pull->id);
            if ($fresh === null || $fresh->status === 'halted') {
                break;
            }

            $claimed = DB::table('media_pull_items')->where('id', $item->id)
                ->where('status', 'pending')
                ->update(['status' => 'running', 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);
            if ($claimed === 0) {
                continue;                        // a queued lane took it first
            }
            $item->refresh();
            $claim = (int) $item->attempts;      // the claim fence (see PullMediaItemJob)

            [$kind, $base] = $pull->source === 'folder'
                ? ['folder', (string) ($pull->source_ref ?? '')]
                : ['web', (string) ($pull->source_ref ?: $this->library->websiteBase())];

            $result = $transfer->pull($item, $kind, $base);
            $status = $result['status'];
            $bytes = (int) ($result['bytes'] ?? 0);

            if ($status === 'superseded') {
                $progress($item, $result, $i + 1, $total);
                continue;
            }

            if ($status === 'pending') {
                DB::table('media_pull_items')->where('id', $item->id)->where('attempts', $claim)
                    ->update(['status' => 'pending', 'bytes_done' => $bytes, 'updated_at' => now()]);
                $progress($item, $result, $i + 1, $total);
                break;
            }

            $recorded = DB::table('media_pull_items')->where('id', $item->id)->where('attempts', $claim)->update([
                'status' => $status, 'bytes_done' => $bytes,
                'error' => $result['error'] ?? null, 'updated_at' => now(),
            ]);
            if ($recorded === 0) {
                $progress($item, $result, $i + 1, $total);
                continue;                        // superseded at the last step
            }

            if ($status === 'done' || $status === 'skipped') {
                DB::table('media_pulls')->where('id', $pull->id)->update([
                    'items_done' => DB::raw('items_done + 1'),
                    'bytes_done' => DB::raw('bytes_done + '.($status === 'done' ? max(0, $bytes) : 0)),
                    'updated_at' => now(),
                ]);
            } elseif ($status === 'failed') {
                DB::table('media_pulls')->where('id', $pull->id)->increment('items_failed', 1, ['updated_at' => now()]);
            }

            $progress($item, $result, $i + 1, $total);
        }

        $this->closeIfDrained($pull->id);
    }

    /**
     * Two-ended order over a sorted pile: largest, smallest, next-largest,
     * next-smallest, ... Sorted by bytes_expected when known, else by kind
     * rank (master > audio > captions), then subject, then track for a stable
     * deterministic order.
     *
     * @param  list<MediaPullItem>  $items
     * @return list<MediaPullItem>
     */
    private function twoEnded(array $items): array
    {
        usort($items, function (MediaPullItem $a, MediaPullItem $b): int {
            $ae = $a->bytes_expected;
            $be = $b->bytes_expected;
            if ($ae !== null && $be !== null && $ae !== $be) {
                return $be <=> $ae; // largest first
            }
            $rank = ['master' => 0, 'audio' => 1, 'captions' => 2];
            $ar = $rank[$a->kind] ?? 3;
            $br = $rank[$b->kind] ?? 3;
            if ($ar !== $br) {
                return $ar <=> $br;
            }
            if ($a->subject !== $b->subject) {
                return strcmp((string) $a->subject, (string) $b->subject);
            }

            return strcmp((string) $a->track_name, (string) $b->track_name);
        });

        $out = [];
        $lo = 0;
        $hi = count($items) - 1;
        $takeLow = true;
        while ($lo <= $hi) {
            $out[] = $takeLow ? $items[$lo++] : $items[$hi--];
            $takeLow = ! $takeLow;
        }

        return $out;
    }

    /** Close the run once no item is pending or running (done, or failed if any failed). Never overrides a halt. */
    public function closeIfDrained(string $pullId): void
    {
        $remaining = DB::table('media_pull_items')
            ->where('pull_id', $pullId)
            ->whereIn('status', ['pending', 'running'])
            ->count();
        if ($remaining > 0) {
            return;
        }
        $failed = DB::table('media_pull_items')
            ->where('pull_id', $pullId)
            ->where('status', 'failed')
            ->count();

        DB::table('media_pulls')
            ->where('id', $pullId)
            ->where('status', 'running')
            ->update([
                'status'      => $failed > 0 ? 'failed' : 'done',
                'finished_at' => now(),
                'updated_at'  => now(),
            ]);
    }
}
