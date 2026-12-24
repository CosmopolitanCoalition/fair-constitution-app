<?php

namespace App\Services\Import;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane import-tools (W-0665). The record of the import commands: the runs and the source keys.
 *
 * A source key is a hash of an item's path and content. When a key is already here for the person
 * and the kind, the item was brought in before and is skipped. The tables hold no content.
 */
class ImportLedger
{
    public const RUNS = 'import_runs';

    public const ITEMS = 'import_items';

    /** The most runs the import page lists. */
    public const PAGE = 30;

    private ?bool $ready = null;

    public function ready(): bool
    {
        // Only a true answer is kept: a table made later in the life of the process is found.
        return $this->ready ?: ($this->ready = Schema::hasTable(self::RUNS) && Schema::hasTable(self::ITEMS));
    }

    /** True when this item was brought in before for the person. */
    public function has(string $userId, string $kind, string $key): bool
    {
        return DB::table(self::ITEMS)->where('user_id', $userId)->where('kind', $kind)->where('source_key', $key)->exists();
    }

    /** Notes that this item was brought in. A second note of the same key changes nothing. */
    public function remember(string $userId, string $kind, string $key, ?string $itemId, ?string $itemRef, ?string $runId): void
    {
        DB::table(self::ITEMS)->insertOrIgnore([
            'id' => (string) Str::uuid(), 'user_id' => $userId, 'kind' => $kind, 'source_key' => $key,
            'item_id' => $itemId !== null && Str::isUuid($itemId) ? $itemId : null,
            'item_ref' => $itemRef !== null ? mb_substr($itemRef, 0, 1000) : null,
            'run_id' => $runId, 'created_at' => now(),
        ]);
    }

    /** The id of the row an earlier item of this key wrote, or null. */
    public function itemOf(string $userId, string $kind, string $key): ?string
    {
        $id = DB::table(self::ITEMS)->where('user_id', $userId)->where('kind', $kind)->where('source_key', $key)->value('item_id');

        return $id !== null ? (string) $id : null;
    }

    /**
     * Starts a run row and returns its id. $owner is the holder of the files when it is not the person.
     *
     * @param  array{0: string, 1: string}|null  $owner  the kind and the id
     */
    public function start(string $userId, string $kind, string $source, bool $dry, ?array $owner = null): string
    {
        $id = (string) Str::uuid();
        $now = now();
        DB::table(self::RUNS)->insert([
            'id' => $id, 'user_id' => $userId, 'kind' => $kind, 'source' => mb_substr($source, 0, 1000), 'dry_run' => $dry,
            'state' => 'running', 'started_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ] + ($owner !== null && Schema::hasColumn(self::RUNS, 'owner_kind') ? ['owner_kind' => $owner[0], 'owner_id' => $owner[1]] : []));

        return $id;
    }

    /** One run row, or null. */
    public function run(?string $runId): ?object
    {
        return $runId !== null && Str::isUuid($runId) ? DB::table(self::RUNS)->where('id', $runId)->first() : null;
    }

    /** Takes a stopped run up again. */
    public function reopen(string $runId): void
    {
        DB::table(self::RUNS)->where('id', $runId)->update(['state' => 'running', 'finished_at' => null, 'message' => null, 'updated_at' => now()]);
    }

    /**
     * Adds to the counts of a run.
     *
     * @param  array{files_seen?: int, written?: int, skipped?: int, refused?: int}  $add
     */
    public function count(string $runId, array $add): void
    {
        $changes = ['updated_at' => now()];
        foreach (['files_seen', 'written', 'skipped', 'refused'] as $k) {
            $n = (int) ($add[$k] ?? 0);
            if ($n > 0) {
                $changes[$k] = DB::raw($k.' + '.$n);
            }
        }
        DB::table(self::RUNS)->where('id', $runId)->update($changes);
    }

    /** Ends a run: done, stopped (to go on later) or failed. */
    public function finish(string $runId, string $state, ?string $message = null): void
    {
        DB::table(self::RUNS)->where('id', $runId)->update([
            'state' => in_array($state, ['done', 'stopped', 'failed'], true) ? $state : 'failed',
            'message' => $message !== null ? mb_substr($message, 0, 500) : null,
            'finished_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * The newest runs: of one person, or of every person when $userId is null.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(?string $userId, int $limit = self::PAGE): array
    {
        if (! $this->ready()) {
            return [];
        }

        $rows = DB::table(self::RUNS)->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->orderByDesc('created_at')->limit(max(1, min($limit, 100)))->get();
        $ended = $this->endedCopies($rows);

        return $rows->map(fn ($r) => [
            'id' => (string) $r->id, 'user_id' => (string) $r->user_id, 'kind' => (string) $r->kind, 'source' => (string) $r->source,
            'dry_run' => (bool) $r->dry_run, 'state' => isset($ended[(string) $r->id]) ? 'stopped' : (string) $r->state, 'files_seen' => (int) $r->files_seen,
            'written' => (int) $r->written, 'skipped' => (int) $r->skipped, 'refused' => (int) $r->refused,
            'message' => $ended[(string) $r->id] ?? $r->message, 'started_at' => $r->started_at, 'finished_at' => $r->finished_at,
            'organization_id' => ($r->owner_kind ?? null) === 'organization' ? (string) $r->owner_id : null,
        ])->all();
    }

    /**
     * The media runs of the page that still say "running" while their copy job has ended (it failed
     * or a person cancelled it in the media worker), each with the sentence to show. The copy job
     * marks its run when a step fails; this covers a job that ended with no step, for example a
     * cancel. Reads at most the jobs of the people of the listed runs.
     *
     * @param  iterable<object>  $rows
     * @return array<string, string>  run id => sentence
     */
    private function endedCopies(iterable $rows): array
    {
        $open = [];
        foreach ($rows as $r) {
            if ((string) $r->kind === 'media' && (string) $r->state === 'running') {
                $open[(string) $r->id] = (string) ($r->owner_id ?? $r->user_id);
            }
        }
        if ($open === [] || ! Schema::hasTable('media_jobs')) {
            return [];
        }
        $out = [];
        $jobs = DB::table('media_jobs')->where('kind', 'import_copy')->whereIn('owner_kind', ['person', 'organization'])->whereIn('owner_id', array_values(array_unique($open)))
            ->whereIn('state', ['failed', 'cancelled'])->orderByDesc('updated_at')->limit(200)->get(['input', 'state', 'error']);
        foreach ($jobs as $job) {
            $runId = (string) ((json_decode((string) $job->input, true) ?: [])['run_id'] ?? '');
            if (isset($open[$runId]) && ! isset($out[$runId])) {
                $out[$runId] = $job->state === 'cancelled' ? __('The copy was cancelled in the media worker.')
                    : (trim((string) ($job->error ?? '')) !== '' ? (string) $job->error : __('The copy stopped.'));
            }
        }

        return $out;
    }
}
