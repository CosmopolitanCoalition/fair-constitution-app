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
        return $this->ready ??= Schema::hasTable(self::RUNS) && Schema::hasTable(self::ITEMS);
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

    /** Starts a run row and returns its id. */
    public function start(string $userId, string $kind, string $source, bool $dry): string
    {
        $id = (string) Str::uuid();
        $now = now();
        DB::table(self::RUNS)->insert([
            'id' => $id, 'user_id' => $userId, 'kind' => $kind, 'source' => mb_substr($source, 0, 1000), 'dry_run' => $dry,
            'state' => 'running', 'started_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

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

        return DB::table(self::RUNS)->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->orderByDesc('created_at')->limit(max(1, min($limit, 100)))->get()
            ->map(fn ($r) => [
                'id' => (string) $r->id, 'user_id' => (string) $r->user_id, 'kind' => (string) $r->kind, 'source' => (string) $r->source,
                'dry_run' => (bool) $r->dry_run, 'state' => (string) $r->state, 'files_seen' => (int) $r->files_seen,
                'written' => (int) $r->written, 'skipped' => (int) $r->skipped, 'refused' => (int) $r->refused,
                'message' => $r->message, 'started_at' => $r->started_at, 'finished_at' => $r->finished_at,
            ])->all();
    }
}
