<?php

namespace App\Services\Media\Worker;

use App\Jobs\Media\RunMediaJobStep;
use App\Support\ReaderLanguage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane media-worker (W-0633). The media worker: the one owner of media_jobs.
 *
 * A job lives through these states:
 *
 *   queued     waiting for a free place. The worker starts at most MediaWorkerSizing::jobs() at once.
 *   running    has a place. Each run of RunMediaJobStep does ONE step and queues the next one.
 *   paused     stopped by a person. A step in progress finishes and is kept. Start puts it back in the queue.
 *   done       every step is done. The files it made are items of its project.
 *   failed     a step could not go on. The error is kept. Start tries again from the same step.
 *   cancelled  stopped for good.
 *
 * While the worker switch is off no step starts, and a program that runs is stopped. Its step
 * is not counted. When the switch goes on, kick() sends a new message for every running job.
 *
 * Each step is committed on its own: steps_done, the resume point and the measured time move
 * together in one transaction. A kill costs the one step in progress.
 *
 * A step holds the job by a lease (lease_until) and is fenced by its claim (attempts), so a step
 * whose lease ran out and was claimed again records nothing.
 *
 * Methods that change something return null when they succeed, or one plain sentence.
 * The caller checks that the person may change the job.
 */
class MediaWorker
{
    public const TABLE = 'media_jobs';

    public const STATES = ['queued', 'running', 'paused', 'done', 'failed', 'cancelled'];

    /** The states in which a job is not finished. */
    public const OPEN = ['queued', 'running', 'paused'];

    /** The most rows one list or one kick reads. */
    private const LIMIT = 200;

    private ?bool $ready = null;

    public function __construct(
        private readonly MediaWorkerSwitch $switch,
        private readonly MediaWorkerSizing $sizing,
        private readonly MediaRunner $runner,
        private readonly MediaOwnerFolder $folder,
        private readonly MediaPrograms $programs,
    ) {}

    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable(self::TABLE) && $this->switch->ready();
    }

    public function on(): bool
    {
        return $this->switch->on();
    }

    // ── Making a job ─────────────────────────────────────────────────────────────────────────

    /**
     * Queues a new job. The owner is the person or the organization whose folder holds the files.
     * Returns ['id' => ...] or ['error' => one sentence].
     *
     * @param  array<string, mixed>  $input
     * @return array{id?: string, error?: string}
     */
    public function enqueue(string $kind, string $ownerKind, string $ownerId, ?string $projectId, array $input, ?string $byUserId): array
    {
        if (! $this->ready()) {
            return ['error' => __('This box needs a database update before that can be saved.')];
        }
        $made = MediaJobKinds::make($kind);
        if ($made === null) {
            return ['error' => __('That kind of work is not known on this box.')];
        }
        if (! in_array($ownerKind, MediaOwnerFolder::OWNER_KINDS, true) || ! Str::isUuid($ownerId)) {
            return ['error' => __('The owner of the files is not known.')];
        }
        $missing = $this->programs->missingFor($made);
        if ($missing !== []) {
            return ['error' => __('This box does not have the program :missing. The box operator adds it first.', ['missing' => ReaderLanguage::listOr($missing)])];
        }
        if ($this->folder->root($ownerKind, $ownerId) === null) {
            return ['error' => $ownerKind === MediaOwnerFolder::PERSON
                ? __('Connect your media folder first. The files of the work are kept there.')
                : __('The files folder of the organization cannot be used on this box.')];
        }
        $clean = $made->prepare($input, $projectId);
        if (is_string($clean)) {
            return ['error' => $clean];
        }
        $id = (string) Str::uuid();
        $now = now();
        DB::table(self::TABLE)->insert([
            'id' => $id, 'kind' => $kind, 'owner_kind' => $ownerKind, 'owner_id' => $ownerId, 'project_id' => $projectId,
            'input' => json_encode($clean), 'state' => 'queued', 'steps_done' => 0, 'steps_total' => max(1, $made->firstTotal($clean)),
            'step_ms_total' => 0, 'steps_measured' => 0, 'resume' => json_encode([]), 'attempts' => 0,
            'created_by' => $byUserId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->kick();

        return ['id' => $id];
    }

    // ── Starting steps ───────────────────────────────────────────────────────────────────────

    /**
     * Sends the messages the worker owes, when the switch is on:
     *  1. a running job that has no step in progress and no message newer than one step limit
     *     gets a new message. With $all, every running job with no step in progress gets one
     *     (after the switch went on, the old messages ended without a step);
     *  2. queued jobs take the free places, oldest first.
     * Returns the number of messages sent. Two short reads when nothing is owed.
     */
    public function kick(bool $all = false): int
    {
        if (! $this->ready() || ! $this->on()) {
            return 0;
        }
        $now = now();
        $stale = $now->copy()->subSeconds($this->sizing->stepSeconds() + 120);
        $sent = 0;
        $running = DB::table(self::TABLE)->where('state', 'running')->orderBy('created_at')->limit(self::LIMIT)
            ->get(['id', 'lease_until', 'dispatched_at']);
        foreach ($running as $row) {
            $leased = $row->lease_until !== null && Carbon::parse($row->lease_until)->greaterThan($now);
            $fresh = $row->dispatched_at !== null && Carbon::parse($row->dispatched_at)->greaterThan($stale);
            if ($leased || (! $all && $fresh)) {
                continue;
            }
            $sent += $this->send((string) $row->id, 'running') ? 1 : 0;
        }
        $free = $this->sizing->jobs() - $running->count();
        if ($free > 0) {
            $queued = DB::table(self::TABLE)->where('state', 'queued')->orderBy('created_at')->limit(min($free, self::LIMIT))->pluck('id');
            foreach ($queued as $id) {
                $sent += $this->send((string) $id, 'queued') ? 1 : 0;
            }
        }

        return $sent;
    }

    /** Gives the job a new ticket, moves it from $from to running, and sends the message. */
    private function send(string $id, string $from): bool
    {
        $ticket = (string) Str::uuid();
        $now = now();
        $moved = DB::table(self::TABLE)->where('id', $id)->where('state', $from)
            ->update(['state' => 'running', 'ticket' => $ticket, 'dispatched_at' => $now, 'updated_at' => $now]);
        if ($moved !== 1) {
            return false;
        }
        // The first start of a job sets its start time. A job started again keeps the first one.
        DB::table(self::TABLE)->where('id', $id)->whereNull('started_at')->update(['started_at' => $now]);
        RunMediaJobStep::dispatch($id, $ticket);

        return true;
    }

    // ── One step ─────────────────────────────────────────────────────────────────────────────

    /**
     * Runs one step of one job. The queued job calls this. A test calls it too.
     * Returns what happened: off, gone, not-running, superseded, busy, stopped, stepped, done or failed.
     */
    public function step(string $jobId, ?string $ticket = null): string
    {
        if (! $this->ready()) {
            return 'gone';
        }
        if (! $this->on()) {
            return 'off';
        }
        $row = DB::table(self::TABLE)->where('id', $jobId)->first();
        if ($row === null) {
            return 'gone';
        }
        if ($row->state !== 'running') {
            return 'not-running';
        }
        if ($ticket !== null && (string) $row->ticket !== $ticket) {
            return 'superseded';
        }

        // The lease: only a job with no step in progress is taken. attempts is the claim.
        $now = now();
        $claimed = DB::table(self::TABLE)->where('id', $jobId)->where('state', 'running')
            ->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<', $now))
            ->when($ticket !== null, fn ($q) => $q->where('ticket', $ticket))
            ->update([
                'lease_until' => $now->copy()->addSeconds($this->sizing->stepSeconds() + 60),
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => $now,
            ]);
        if ($claimed !== 1) {
            return 'busy';
        }
        $row = DB::table(self::TABLE)->where('id', $jobId)->first();
        $claim = (int) $row->attempts;

        // Lane reader-language: a queue worker runs the step. The words of a failure are in the language of the person who started the job.
        return \App\Support\ReaderLanguage::as($row->created_by, fn () => $this->stepClaimed($row, $claim, $jobId));
    }

    /** The job is claimed: one step runs. */
    private function stepClaimed(object $row, int $claim, string $jobId): string
    {
        $kind = MediaJobKinds::make((string) $row->kind);
        if ($kind === null) {
            return $this->fail($row, $claim, __('This kind of work is not known on this box.'));
        }
        $root = $this->folder->root((string) $row->owner_kind, (string) $row->owner_id);
        if ($root === null) {
            return $this->fail($row, $claim, __('The media folder of the owner cannot be read. Connect it again, then start the job.'));
        }
        $work = $this->folder->workFolder($root, $jobId);
        if ($work === null) {
            return $this->fail($row, $claim, __('The work folder cannot be made inside the media folder.'));
        }

        $input = json_decode((string) $row->input, true) ?: [];
        $resume = json_decode((string) ($row->resume ?? ''), true) ?: [];
        $ctx = new MediaStepContext(
            $row, $input, (int) $row->steps_done, (int) $row->steps_total, $resume, $root, $work,
            $this->sizing->threads(), $this->sizing->segmentSeconds(), $this->sizing->stepSeconds(),
            $this->runner, $this->folder, fn (): bool => $this->on(),
        );

        $began = microtime(true);
        try {
            $result = $kind->step($ctx);
        } catch (MediaStepStopped) {
            // The switch went off. The step is not counted and runs again later.
            DB::table(self::TABLE)->where('id', $jobId)->where('attempts', $claim)->update(['lease_until' => null, 'updated_at' => now()]);

            return 'stopped';
        } catch (MediaStepFailed $e) {
            return $this->fail($row, $claim, $e->getMessage(), $e->tail);
        } catch (\Throwable $e) {
            report($e);

            return $this->fail($row, $claim, __('A step stopped with an error. Start the job again to try the step once more.'), mb_substr($e->getMessage(), 0, 2000));
        }
        $ms = (int) round((microtime(true) - $began) * 1000);

        $finished = $result->finished;
        $done = (int) $row->steps_done + 1;
        $total = $finished ? $done : max($done + 1, (int) ($result->total ?? $row->steps_total));
        $recorded = DB::transaction(function () use ($row, $jobId, $claim, $done, $total, $result, $finished, $ms): bool {
            $now = now();
            $changes = [
                'steps_done' => $done, 'steps_total' => $total, 'resume' => json_encode($result->resume),
                'step_ms_total' => DB::raw('step_ms_total + '.max(0, $ms)), 'steps_measured' => DB::raw('steps_measured + 1'),
                'lease_until' => null, 'error' => null, 'output_tail' => null, 'updated_at' => $now,
            ];
            if ($finished) {
                $changes += ['state' => 'done', 'finished_at' => $now];
            }
            $n = DB::table(self::TABLE)->where('id', $jobId)->where('attempts', $claim)->whereIn('state', ['running', 'paused'])->update($changes);
            if ($n !== 1) {
                return false;
            }
            $this->addOutputs($row, $result->outputs);

            return true;
        });
        if (! $recorded) {
            // A person cancelled the job while this step ran. cancel() left the work folder to the
            // step in progress, so the step removes it now.
            if (DB::table(self::TABLE)->where('id', $jobId)->value('state') === 'cancelled') {
                $this->folder->dropWork($root, $jobId);
            }

            return 'superseded';
        }
        if ($finished) {
            $this->folder->dropWork($root, $jobId);
            // Lane raw-recording (W-0635): a kind with a next job in a plan queues it, now that its files are items of the project.
            if ($kind instanceof MediaJobFollowUp) {
                try {
                    $kind->afterDone($row);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
            $this->kick();

            return 'done';
        }
        // The next step goes in the queue while the job still has its place and the worker is on.
        if ($this->on()) {
            $this->send($jobId, 'running');
        }

        return 'stepped';
    }

    /**
     * Adds the files a step finished to the job's project.
     *
     * @param  list<array<string, mixed>>  $outputs
     */
    private function addOutputs(object $row, array $outputs): void
    {
        if ($row->project_id === null || $outputs === [] || ! Schema::hasTable('media_project_items')) {
            return;
        }
        $now = now();
        foreach ($outputs as $out) {
            $path = trim(str_replace('\\', '/', (string) ($out['path'] ?? '')), '/');
            if ($path === '' || str_contains($path, '..')) {
                continue;
            }
            // A step that ran twice adds its file once.
            DB::table('media_project_items')->where('project_id', $row->project_id)->where('job_id', $row->id)->where('path', $path)->delete();
            DB::table('media_project_items')->insert([
                'id' => (string) Str::uuid(), 'project_id' => $row->project_id, 'kind' => (string) ($out['kind'] ?? 'master'),
                'name' => mb_substr((string) ($out['name'] ?? basename($path)), 0, 200), 'path' => mb_substr($path, 0, 1000),
                'lang' => isset($out['lang']) ? mb_substr((string) $out['lang'], 0, 16) : null,
                'source_item_id' => isset($out['source_item_id']) && Str::isUuid((string) $out['source_item_id']) ? (string) $out['source_item_id'] : null,
                'job_id' => $row->id, 'bytes' => isset($out['bytes']) ? (int) $out['bytes'] : null,
                'facts' => isset($out['facts']) ? json_encode($out['facts']) : null,
                'added_by' => $row->created_by, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /** Marks the job failed when this claim still holds it, and lets the next job take the place. */
    private function fail(object $row, int $claim, string $message, string $tail = ''): string
    {
        // A job a person cancelled while the step ran stays cancelled.
        DB::table(self::TABLE)->where('id', $row->id)->where('attempts', $claim)->whereIn('state', ['running', 'paused'])->update([
            'state' => 'failed', 'error' => mb_substr($message, 0, 500), 'output_tail' => $tail === '' ? null : mb_substr($tail, -4000),
            'lease_until' => null, 'finished_at' => now(), 'updated_at' => now(),
        ]);
        $this->kick();

        return 'failed';
    }

    // ── What a person does ───────────────────────────────────────────────────────────────────

    /** Stops one job. A step in progress finishes and is kept. */
    public function pause(string $jobId): ?string
    {
        $n = $this->ready() ? DB::table(self::TABLE)->where('id', $jobId)->whereIn('state', ['queued', 'running'])
            ->update(['state' => 'paused', 'updated_at' => now()]) : 0;
        if ($n !== 1) {
            return __('Only a job that waits or runs can be stopped.');
        }
        $this->kick();

        return null;
    }

    /** Starts a stopped or failed job again. It goes on from the step where it stopped. */
    public function resume(string $jobId): ?string
    {
        $n = $this->ready() ? DB::table(self::TABLE)->where('id', $jobId)->whereIn('state', ['paused', 'failed'])
            ->update(['state' => 'queued', 'error' => null, 'finished_at' => null, 'updated_at' => now()]) : 0;
        if ($n !== 1) {
            return __('Only a stopped job can be started.');
        }
        $this->kick();

        return null;
    }

    /** Ends a job for good. Its passing files are removed. The files it already finished stay. */
    public function cancel(string $jobId): ?string
    {
        $row = $this->ready() ? DB::table(self::TABLE)->where('id', $jobId)->first() : null;
        if ($row === null || ! in_array($row->state, ['queued', 'running', 'paused', 'failed'], true)) {
            return __('This job is already finished.');
        }
        DB::table(self::TABLE)->where('id', $jobId)->update(['state' => 'cancelled', 'lease_until' => null, 'finished_at' => now(), 'updated_at' => now()]);
        $leased = $row->lease_until !== null && Carbon::parse($row->lease_until)->isFuture();
        $root = $this->folder->root((string) $row->owner_kind, (string) $row->owner_id);
        if ($root !== null && ! $leased) {
            $this->folder->dropWork($root, $jobId);
        }
        $this->kick();

        return null;
    }

    // ── What the pages read ──────────────────────────────────────────────────────────────────

    /**
     * The progress of one job in steps, with the time it has run and the time left. The time left
     * is the mean measured step time times the steps left. It is null until one step is measured.
     *
     * @return array{steps_done: int, steps_total: int, percent: int, elapsed_seconds: ?int, step_seconds: ?float, left_seconds: ?int}
     */
    public static function progress(object $row): array
    {
        $done = (int) $row->steps_done;
        $total = max($done, (int) $row->steps_total, 1);
        $measured = (int) $row->steps_measured;
        $mean = $measured > 0 ? ((int) $row->step_ms_total / $measured) / 1000 : null;
        $elapsed = null;
        if ($row->started_at !== null) {
            $end = $row->finished_at !== null ? Carbon::parse($row->finished_at) : now();
            $elapsed = max(0, (int) Carbon::parse($row->started_at)->diffInSeconds($end, true));
        }
        $left = $mean !== null && in_array($row->state, self::OPEN, true) ? (int) ceil($mean * ($total - $done)) : null;

        return [
            'steps_done' => $done, 'steps_total' => $total, 'percent' => (int) floor($done * 100 / $total),
            'elapsed_seconds' => $elapsed, 'step_seconds' => $mean === null ? null : round($mean, 2), 'left_seconds' => $left,
        ];
    }

    /** @return array<string, mixed> one job as a page shows it */
    public function view(object $row): array
    {
        $kind = MediaJobKinds::make((string) $row->kind);
        // Lane project-files: a reader who is not the node operator gets the texts without server paths.
        $operator = (bool) (auth()->user()?->is_operator ?? false);

        return [
            'id' => (string) $row->id, 'kind' => (string) $row->kind, 'label' => $kind?->label() ?? (string) $row->kind,
            'owner_kind' => (string) $row->owner_kind, 'project_id' => $row->project_id !== null ? (string) $row->project_id : null,
            'state' => (string) $row->state, 'error' => MediaJobText::forReader($row->error, $operator),
            'output_tail' => MediaJobText::forReader($row->output_tail, $operator),
            'progress' => self::progress($row),
            'created_at' => (string) $row->created_at, 'started_at' => $row->started_at !== null ? (string) $row->started_at : null,
            'updated_at' => (string) $row->updated_at, 'finished_at' => $row->finished_at !== null ? (string) $row->finished_at : null,
        ];
    }

    /** @return list<array<string, mixed>> the jobs of one project, newest first */
    public function forProject(string $projectId, int $limit = 50): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table(self::TABLE)->where('project_id', $projectId)->orderByDesc('created_at')->limit(min($limit, self::LIMIT))->get()
            ->map(fn ($r) => $this->view($r))->all();
    }

    /**
     * The worker page: the switch, the sizing, the programs, the count of jobs in each state and
     * the newest jobs. The page does not show who owns a job or the names of its files.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $counts = array_fill_keys(self::STATES, 0);
        $jobs = [];
        if ($this->ready()) {
            foreach (DB::table(self::TABLE)->select('state', DB::raw('COUNT(*) as n'))->groupBy('state')->get() as $c) {
                $counts[(string) $c->state] = (int) $c->n;
            }
            $jobs = DB::table(self::TABLE)->whereIn('state', self::OPEN)->orderBy('created_at')->limit(50)->get()
                ->map(fn ($r) => array_diff_key($this->view($r), ['output_tail' => true, 'project_id' => true]))->all();
        }

        return [
            'ready' => $this->ready(),
            'switch' => $this->switch->state(),
            'sizing' => $this->sizing->summary(),
            'programs' => $this->programs->check(),
            'kinds' => MediaJobKinds::listing(),
            'counts' => $counts,
            'jobs' => $jobs,
        ];
    }
}
