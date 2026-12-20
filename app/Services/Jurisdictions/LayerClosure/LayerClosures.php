<?php

namespace App\Services\Jurisdictions\LayerClosure;

use App\Jobs\RunLayerClosureJob;
use App\Models\DisintermediationProcess;
use App\Models\UnionProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane middle-layer (W-0710): the closing of a dissolved middle layer.
 *
 * A passed disintermediation folds the middle layer's laws into each former child and re-points the
 * children to the level above (DisintermediationService::finalize). begin() then opens the closing:
 * one row for the process and one step per institution and per former child. The steps run later,
 * in bounded batches, through LayerClosureRunner. Nothing heavy happens here.
 *
 * The step order:
 *   1. close the legislature, 2. close the executive, 3. close the court,
 *   4. end the judges' appointments,
 *   4b. recompute the Type B seats of the level above, which now holds the former children,
 *   5. per former child: count the folded laws, copy committee records, copy executive orders
 *      in force, copy court records,
 *   6. list the open cases of the closed court. They wait for the justices' venue order.
 *
 * A passed union (formation or join) does the same record copy in reverse (beginUnion): each
 * member's committee, executive-order and court records copy up to the union, with history. A
 * union closes nothing, so it has only the copy steps.
 */
class LayerClosures
{
    public const STATUS_RUNNING = 'running';

    public const STATUS_WAITING = 'waiting';

    public const STATUS_DONE = 'done';

    public const STATE_PENDING = 'pending';

    public const STATE_RUNNING = 'running';

    public const STATE_WAITING = 'waiting';

    public const STATE_DONE = 'done';

    /** The steps of the closed layer itself, in order. */
    public const LAYER_STEPS = ['close_legislature', 'close_executive', 'close_judiciary', 'end_appointments', 'resize_type_b'];

    /** The copy steps of a union, run once per member, in order. */
    public const UNION_STEPS = ['copy_committees', 'copy_orders', 'copy_cases'];

    /** The steps run once per former child, in order. */
    public const CHILD_STEPS = ['copy_laws', 'copy_committees', 'copy_orders', 'copy_cases'];

    /** The last step. It lists the open cases and then waits for the justices. */
    public const LAST_STEP = 'list_cases';

    /** True when the closing tables exist on this database. */
    public static function ready(): bool
    {
        return Schema::hasTable('layer_closures') && Schema::hasTable('layer_closure_steps');
    }

    /**
     * Opens the closing for a merged process. Safe to call twice: a process has one closing.
     * Returns the closure id, or null when the closing tables are absent.
     *
     * @param  list<string>|null  $constituentIds  the former children; read from the consent process when null
     */
    public function begin(DisintermediationProcess $process, ?array $constituentIds = null, bool $dispatch = true): ?string
    {
        if (! self::ready()) {
            return null;
        }

        $existing = DB::table('layer_closures')->where('process_id', (string) $process->id)->value('id');
        if ($existing !== null) {
            return (string) $existing;
        }

        $children = array_values(array_unique(array_map('strval', $constituentIds ?? $this->constituentsOf($process))));
        $id = (string) Str::uuid();
        $now = now();

        DB::table('layer_closures')->insert([
            'id' => $id,
            'process_id' => (string) $process->id,
            'intermediary_jurisdiction_id' => (string) $process->intermediary_jurisdiction_id,
            'encompassing_jurisdiction_id' => $process->encompassing_jurisdiction_id !== null ? (string) $process->encompassing_jurisdiction_id : null,
            'constituent_ids' => json_encode($children),
            'status' => self::STATUS_RUNNING,
            'closed_on' => $now->toDateString(),
            'started_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $rows = [];
        $position = 0;
        foreach (self::LAYER_STEPS as $kind) {
            $rows[] = $this->stepRow($id, ++$position, $kind, $kind, null, $now);
        }
        foreach ($children as $child) {
            foreach (self::CHILD_STEPS as $kind) {
                $rows[] = $this->stepRow($id, ++$position, $kind.':'.$child, $kind, $child, $now);
            }
        }
        $rows[] = $this->stepRow($id, ++$position, self::LAST_STEP, self::LAST_STEP, null, $now);
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('layer_closure_steps')->insert($chunk);
        }

        if ($dispatch && (bool) config('cga.layer_closure.dispatch', true)) {
            // After the commit of the passing transaction, so the job never runs inside it.
            RunLayerClosureJob::dispatch($id)->afterCommit();
        }

        return $id;
    }

    /**
     * Opens the reverse copy for a passed union: each member's records copy up to the union. Safe
     * to call twice. Returns the closure id, or null when the union has no union place (an exit),
     * or when the tables are absent.
     */
    public function beginUnion(UnionProcess $process, bool $dispatch = true): ?string
    {
        if (! self::ready() || ! Schema::hasColumn('layer_closure_steps', 'source_jurisdiction_id')
            || $process->union_jurisdiction_id === null || $process->kind === UnionProcess::KIND_EXIT) {
            return null;
        }

        $existing = DB::table('layer_closures')->where('process_id', (string) $process->id)->value('id');
        if ($existing !== null) {
            return (string) $existing;
        }

        $union = (string) $process->union_jurisdiction_id;
        $members = array_values(array_filter(array_unique(array_map('strval', (array) ($process->applicant_jurisdiction_ids ?? []))), fn ($m) => $m !== $union));
        $id = (string) Str::uuid();
        $now = now();

        DB::table('layer_closures')->insert([
            'id' => $id,
            'process_id' => (string) $process->id,
            // For a union this names the layer that receives the copies.
            'intermediary_jurisdiction_id' => $union,
            'encompassing_jurisdiction_id' => null,
            'constituent_ids' => json_encode($members),
            'status' => self::STATUS_RUNNING,
            'closed_on' => $now->toDateString(),
            'started_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $rows = [];
        $position = 0;
        foreach ($members as $member) {
            foreach (self::UNION_STEPS as $kind) {
                $rows[] = $this->stepRow($id, ++$position, $kind.':'.$member, $kind, $union, $now) + ['source_jurisdiction_id' => $member];
            }
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('layer_closure_steps')->insert($chunk);
        }
        if ($rows === []) {
            $this->settle($id);
        }

        if ($dispatch && (bool) config('cga.layer_closure.dispatch', true)) {
            RunLayerClosureJob::dispatch($id)->afterCommit();
        }

        return $id;
    }

    /** @return list<string> the former children, as the law fold reads them */
    public function constituentsOf(DisintermediationProcess $process): array
    {
        $mjv = $process->constituentProcess;
        if ($mjv === null) {
            return [];
        }

        return $mjv->consents()->pluck('jurisdiction_id')->map(fn ($v) => (string) $v)->values()->all();
    }

    /** The closure row, or null. */
    public function find(string $closureId): ?object
    {
        return self::ready() ? DB::table('layer_closures')->where('id', $closureId)->first() : null;
    }

    /** The closure row of a process, or null. */
    public function forProcess(string $processId): ?object
    {
        return self::ready() ? DB::table('layer_closures')->where('process_id', $processId)->first() : null;
    }

    /** @return list<string> */
    public static function children(object $closure): array
    {
        $ids = json_decode((string) $closure->constituent_ids, true);

        return is_array($ids) ? array_values(array_map('strval', $ids)) : [];
    }

    /** The steps of a closure, in order. */
    public function steps(string $closureId): array
    {
        return DB::table('layer_closure_steps')->where('closure_id', $closureId)->orderBy('position')->get()->all();
    }

    /**
     * Sets the closure state from its steps: done when every step is done, waiting when the only
     * steps left wait for a person, running otherwise.
     */
    public function settle(string $closureId): string
    {
        $states = DB::table('layer_closure_steps')->where('closure_id', $closureId)->pluck('state')->all();
        $open = array_filter($states, fn ($s) => $s === self::STATE_PENDING || $s === self::STATE_RUNNING);
        $waiting = in_array(self::STATE_WAITING, $states, true);
        $status = $open !== [] ? self::STATUS_RUNNING : ($waiting ? self::STATUS_WAITING : self::STATUS_DONE);

        DB::table('layer_closures')->where('id', $closureId)->update([
            'status' => $status,
            'finished_at' => $status === self::STATUS_DONE ? now() : null,
            'updated_at' => now(),
        ]);

        return $status;
    }

    private function stepRow(string $closureId, int $position, string $key, string $kind, ?string $target, $now): array
    {
        return [
            'id' => (string) Str::uuid(),
            'closure_id' => $closureId,
            'position' => $position,
            'step_key' => $key,
            'kind' => $kind,
            'target_jurisdiction_id' => $target,
            'state' => self::STATE_PENDING,
            'done_count' => 0,
            'total_count' => 0,
            'batches' => 0,
            'cursor' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
}
