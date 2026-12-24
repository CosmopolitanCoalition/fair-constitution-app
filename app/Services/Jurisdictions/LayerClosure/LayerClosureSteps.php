<?php

namespace App\Services\Jurisdictions\LayerClosure;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\CourtCase;
use App\Services\RoleService;
use App\Support\HostCapacity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane middle-layer (W-0710): one bounded batch of one closing step.
 *
 * The F-LEG-048 handler calls runBatch() inside the engine transaction, so a batch and its audit
 * entry commit together. A stop mid-batch loses that batch only. The step row keeps a cursor (the
 * last source id done) and every write is checked against what already exists, so a resumed step
 * never closes, ends or copies the same thing twice.
 *
 * What each kind does:
 * - close_legislature, close_executive, close_judiciary: marks each institution of the closed layer
 *   with the date, sets its status to dissolved, and keeps the status it had before.
 * - end_appointments: each judge's seat on a closed court ends on the closing date, with its
 *   appointment and its term.
 * - copy_laws: the law fold already gave the former child its own copy of every law with its full
 *   history (law_merge_resolutions). This step counts those copies. It copies nothing.
 * - copy_committees, copy_orders, copy_cases: one copy per record for the former child, with the
 *   record's history and the source. The original is not changed.
 * - list_cases: each open case of the closed court is listed to wait for its justices' order.
 * - resize_type_b: the level above now holds the former children as its own constituents. Its
 *   Type B seats are computed again with the one Type B ladder (TypeBSeatLadder::apportion),
 *   over its direct children as they stand now. The seat law itself is not changed here.
 *
 * A copy step with a source place (a union, LayerClosures::beginUnion) reads the records of that
 * place and writes the copies to its target: the same copy in reverse.
 */
class LayerClosureSteps
{
    /** Seat states that still hold an appointment. */
    public const LIVE_SEAT_STATES = ['seated', 'nominated', 'removal_requested'];

    /** Appointment states that are not finished. */
    public const LIVE_APPOINTMENT_STATES = ['nominated', 'consented', 'seated'];

    /** Executive order states that are in force. */
    public const ORDERS_IN_FORCE = ['issued', 'under_review'];

    /** The status a closed legislature, executive or court carries. Each of the three tables has it. */
    public const CLOSED_STATUS = 'dissolved';

    /** What the last batch changed, for its audit entry (the Type B resize). */
    private ?array $detail = null;

    public function __construct(private readonly LayerClosures $closures) {}

    /**
     * How many rows one batch takes. A test or the operator sets cga.layer_closure.batch or
     * CGA_LAYER_CLOSE_BATCH. Otherwise it follows the host's sweep chunk, so a small box takes
     * small batches.
     */
    public static function batchSize(): int
    {
        // config/cga.php reads CGA_LAYER_CLOSE_BATCH, so the value also holds under a cached config.
        $set = (int) config('cga.layer_closure.batch', 0);
        if ($set > 0) {
            return $set;
        }

        return max(10, intdiv(HostCapacity::sweepChunk(), 20));
    }

    /**
     * Runs one batch of one step and records the progress on the step row.
     *
     * @return array{closure_id: string, step: string, kind: string, batch: int, done: int, total: int, state: string, closure: string}
     */
    public function runBatch(string $closureId, string $stepKey): array
    {
        $this->detail = null;
        $closure = $this->closures->find($closureId);
        $step = $closure === null ? null : DB::table('layer_closure_steps')
            ->where('closure_id', $closureId)->where('step_key', $stepKey)->lockForUpdate()->first();

        if ($closure === null || $step === null) {
            throw new ConstitutionalViolation(__('This closing step does not exist.'), 'Art. V §8');
        }

        if ($step->state === LayerClosures::STATE_DONE || $step->state === LayerClosures::STATE_WAITING) {
            return $this->result($closure, $step, 0, (int) $step->done_count, (int) $step->total_count, (string) $step->state);
        }

        // Steps run in order. A later step never starts while an earlier one is still open.
        $earlier = DB::table('layer_closure_steps')->where('closure_id', $closureId)
            ->where('position', '<', (int) $step->position)
            ->whereIn('state', [LayerClosures::STATE_PENDING, LayerClosures::STATE_RUNNING])->exists();
        if ($earlier) {
            throw new ConstitutionalViolation(__('An earlier closing step is not finished yet.'), 'Art. V §8');
        }

        $n = self::batchSize();
        [$batch, $done, $total, $finished, $cursor, $state] = match ((string) $step->kind) {
            'close_legislature' => $this->closeInstitutions($closure, $step, 'legislature', 'legislatures', $n),
            'close_executive' => $this->closeInstitutions($closure, $step, 'executive', 'executives', $n),
            'close_judiciary' => $this->closeInstitutions($closure, $step, 'judiciary', 'judiciaries', $n),
            'end_appointments' => $this->endAppointments($closure, $step, $n),
            'resize_type_b' => $this->resizeTypeB($closure, $step),
            'copy_laws' => $this->countLaws($closure, $step),
            'copy_committees' => $this->copyBatch($closure, $step, 'committee', $n),
            'copy_orders' => $this->copyBatch($closure, $step, 'executive_order', $n),
            'copy_cases' => $this->copyBatch($closure, $step, 'court_case', $n),
            'list_cases' => $this->listCases($closure, $step, $n),
            default => throw new ConstitutionalViolation(__('This closing step has an unknown kind.'), 'Art. V §8'),
        };

        $state ??= $finished ? LayerClosures::STATE_DONE : LayerClosures::STATE_RUNNING;
        $now = now();
        DB::table('layer_closure_steps')->where('id', $step->id)->update([
            'state' => $state,
            'done_count' => $done,
            'total_count' => $total,
            'batches' => (int) $step->batches + 1,
            'cursor' => $cursor,
            'started_at' => $step->started_at ?? $now,
            'finished_at' => $state === LayerClosures::STATE_DONE ? $now : null,
            'updated_at' => $now,
        ]);
        $this->closures->settle($closureId);

        return $this->result($closure, $step, $batch, $done, $total, $state);
    }

    // ------------------------------------------------------------------ the closed layer

    /** @return array{0:int,1:int,2:int,3:bool,4:?string,5:?string} */
    private function closeInstitutions(object $closure, object $step, string $type, string $table, int $n): array
    {
        if (! Schema::hasTable($table)) {
            return [0, 0, 0, true, $step->cursor, null];
        }

        $base = fn () => DB::table($table)->where('jurisdiction_id', (string) $closure->intermediary_jurisdiction_id)->whereNull('deleted_at');
        $rows = $base()->when($step->cursor !== null, fn ($q) => $q->where('id', '>', (string) $step->cursor))
            ->orderBy('id')->limit($n)->get(['id', 'status']);

        foreach ($rows as $row) {
            if ($this->mark($closure, $type, (string) $row->id, null, (string) $closure->intermediary_jurisdiction_id, null, (string) $row->status)) {
                DB::table($table)->where('id', $row->id)->update(['status' => self::CLOSED_STATUS, 'updated_at' => now()]);
            }
        }

        $done = DB::table('layer_closure_marks')->where('closure_id', $closure->id)->where('subject_type', $type)->count();
        $cursor = $rows->isEmpty() ? $step->cursor : (string) $rows->last()->id;

        return [$rows->count(), $done, $base()->count(), $rows->count() < $n, $cursor, null];
    }

    /** @return array{0:int,1:int,2:int,3:bool,4:?string,5:?string} */
    private function endAppointments(object $closure, object $step, int $n): array
    {
        $courts = $this->markedIds($closure, 'judiciary');
        if ($courts === [] || ! Schema::hasTable('judicial_seats')) {
            return [0, 0, 0, true, $step->cursor, null];
        }

        $live = fn () => DB::table('judicial_seats')->whereIn('judiciary_id', $courts)->whereNull('deleted_at')
            ->whereIn('status', self::LIVE_SEAT_STATES);
        $rows = $live()->orderBy('id')->limit($n)->get(['id', 'judiciary_id', 'user_id', 'status', 'appointment_id', 'term_id']);
        $on = (string) $closure->closed_on;
        $hasAppointments = Schema::hasTable('appointments');
        $hasTerms = Schema::hasTable('terms');

        foreach ($rows as $seat) {
            $user = $seat->user_id !== null ? (string) $seat->user_id : null;
            $this->mark($closure, 'judicial_seat', (string) $seat->id, (string) $seat->judiciary_id, (string) $closure->intermediary_jurisdiction_id, $user, (string) $seat->status);
            DB::table('judicial_seats')->where('id', $seat->id)->update(['status' => 'term_ended', 'term_ends_on' => $on, 'updated_at' => now()]);

            if ($hasAppointments) {
                DB::table('appointments')
                    ->where(function ($q) use ($seat) {
                        $q->where(fn ($w) => $w->where('appointable_type', 'judicial_seats')->where('appointable_id', (string) $seat->id));
                        if ($seat->appointment_id !== null) {
                            $q->orWhere('id', (string) $seat->appointment_id);
                        }
                    })
                    ->whereIn('status', self::LIVE_APPOINTMENT_STATES)
                    ->update(['status' => 'ended', 'updated_at' => now()]);
            }
            if ($hasTerms && $seat->term_id !== null) {
                // CLK-10: a term's expiry is written once, at creation. The early end is the
                // status here and the date on the seat (judicial_seats.term_ends_on, above).
                DB::table('terms')->where('id', (string) $seat->term_id)->where('status', 'active')
                    ->update(['status' => 'completed', 'updated_at' => now()]);
            }
            if ($user !== null) {
                app(RoleService::class)->flushUser($user);
            }
        }

        $done = DB::table('layer_closure_marks')->where('closure_id', $closure->id)->where('subject_type', 'judicial_seat')->count();
        $left = $live()->count();
        $cursor = $rows->isEmpty() ? $step->cursor : (string) $rows->last()->id;

        return [$rows->count(), $done, $done + $left, $left === 0, $cursor, null];
    }

    // ------------------------------------------------------------------ copies for the former children

    /** @return array{0:int,1:int,2:int,3:bool,4:?string,5:?string} */
    private function countLaws(object $closure, object $step): array
    {
        if (! Schema::hasTable('law_merge_resolutions')) {
            return [0, 0, 0, true, null, null];
        }
        $count = DB::table('law_merge_resolutions')->where('process_id', (string) $closure->process_id)
            ->where('target_jurisdiction_id', (string) $step->target_jurisdiction_id)->count();

        return [0, $count, $count, true, null, null];
    }

    /** @return array{0:int,1:int,2:int,3:bool,4:?string,5:?string} */
    private function copyBatch(object $closure, object $step, string $type, int $n): array
    {
        $target = (string) $step->target_jurisdiction_id;
        $from = self::sourceOf($closure, $step);
        $source = $this->sourceQuery($from, $type);
        if ($source === null) {
            return [0, 0, 0, true, $step->cursor, null];
        }

        $rows = $source()->when($step->cursor !== null, fn ($q) => $q->where('id', '>', (string) $step->cursor))
            ->orderBy('id')->limit($n)->get();

        $have = $rows->isEmpty() ? [] : DB::table('layer_record_copies')->where('target_jurisdiction_id', $target)
            ->where('source_type', $type)->whereIn('source_id', $rows->pluck('id')->map(fn ($v) => (string) $v)->all())
            ->pluck('source_id')->map(fn ($v) => (string) $v)->all();

        $now = now();
        $insert = [];
        foreach ($rows as $row) {
            if (in_array((string) $row->id, $have, true)) {
                continue;
            }
            $insert[] = [
                'id' => (string) Str::uuid(),
                'closure_id' => (string) $closure->id,
                'process_id' => (string) $closure->process_id,
                'source_type' => $type,
                'source_id' => (string) $row->id,
                'source_jurisdiction_id' => $from,
                'target_jurisdiction_id' => $target,
                'title' => Str::limit($this->titleOf($type, $row), 250, ''),
                'source_status' => isset($row->status) ? Str::limit((string) $row->status, 24, '') : null,
                'snapshot' => json_encode($this->snapshot($closure, $from, $type, $row), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR),
                'copied_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($insert !== []) {
            DB::table('layer_record_copies')->insert($insert);
        }

        $done = DB::table('layer_record_copies')->where('closure_id', (string) $closure->id)
            ->where('source_type', $type)->where('target_jurisdiction_id', $target)->where('source_jurisdiction_id', $from)->count();
        $cursor = $rows->isEmpty() ? $step->cursor : (string) $rows->last()->id;

        return [count($insert), $done, $source()->count(), $rows->count() < $n, $cursor, null];
    }

    /** The place a copy step reads from: its own source (a union member), else the closed layer. */
    public static function sourceOf(object $closure, object $step): string
    {
        $own = $step->source_jurisdiction_id ?? null;

        return $own !== null && $own !== '' ? (string) $own : (string) $closure->intermediary_jurisdiction_id;
    }

    /** The source rows of one copy kind, as a fresh query each call, or null when the table is absent. */
    private function sourceQuery(string $place, string $type): ?\Closure
    {
        [$table, $parentTable, $parentKey] = match ($type) {
            'committee' => ['committees', 'legislatures', 'legislature_id'],
            'executive_order' => ['executive_orders', 'executives', 'executive_id'],
            default => ['cases', 'judiciaries', 'judiciary_id'],
        };
        if (! Schema::hasTable($table) || ! Schema::hasTable($parentTable)) {
            return null;
        }
        $parents = DB::table($parentTable)->where('jurisdiction_id', $place)->pluck('id')->map(fn ($v) => (string) $v)->all();

        return function () use ($table, $parentKey, $parents, $type) {
            $q = DB::table($table)->whereIn($parentKey, $parents)->whereNull('deleted_at');
            if ($type === 'executive_order') {
                $q->whereIn('status', self::ORDERS_IN_FORCE);
            }
            if ($type === 'court_case') {
                // Cases the justices already moved stay part of the closed court's record.
                $moved = Schema::hasTable('layer_closure_cases')
                    ? DB::table('layer_closure_cases')->whereIn('from_judiciary_id', $parents)->pluck('case_id')->map(fn ($v) => (string) $v)->all()
                    : [];
                if ($moved !== []) {
                    $q = DB::table($table)->whereNull('deleted_at')
                        ->where(fn ($w) => $w->whereIn($parentKey, $parents)->orWhereIn('id', $moved));
                }
            }

            return $q;
        };
    }

    private function titleOf(string $type, object $row): string
    {
        return match ($type) {
            'committee' => (string) ($row->name ?? __('Committee')),
            'executive_order' => trim(((string) ($row->order_no ?? '')).' '.((string) ($row->title ?? __('Executive order')))),
            default => trim(((string) ($row->docket_no ?? '')).' '.((string) ($row->title ?? __('Case')))),
        };
    }

    /** The record and its history, as it stands now. */
    private function snapshot(object $closure, string $from, string $type, object $row): array
    {
        $record = (array) $row;
        $history = match ($type) {
            'committee' => $this->committeeHistory((string) $row->id),
            'executive_order' => $this->orderHistory($row),
            default => $this->caseHistory($row),
        };

        return [
            'source' => [
                'type' => $type,
                'id' => (string) $row->id,
                'jurisdiction_id' => $from,
                'process_id' => (string) $closure->process_id,
                'closed_on' => (string) $closure->closed_on,
                'mirrored' => true,
            ],
            'record' => $record,
            'history' => $history,
        ];
    }

    private function committeeHistory(string $committeeId): array
    {
        $out = [];
        if (Schema::hasTable('committee_meetings')) {
            foreach (DB::table('committee_meetings')->where('committee_id', $committeeId)->orderBy('scheduled_for')->get() as $m) {
                $out[] = ['event' => 'meeting', 'at' => $m->scheduled_for, 'status' => $m->status, 'opened_at' => $m->opened_at,
                    'adjourned_at' => $m->adjourned_at, 'agenda' => $m->agenda, 'minutes_record_id' => $m->minutes_record_id];
            }
        }
        if (Schema::hasTable('committee_reports')) {
            foreach (DB::table('committee_reports')->where('committee_id', $committeeId)->orderBy('created_at')->get() as $r) {
                $out[] = ['event' => 'report', 'at' => $r->created_at, 'bill_id' => $r->bill_id, 'report_record_id' => $r->report_record_id];
            }
        }

        return $out;
    }

    private function orderHistory(object $row): array
    {
        $out = [['event' => 'drafted', 'at' => $row->created_at ?? null]];
        if (($row->issued_at ?? null) !== null) {
            $out[] = ['event' => 'issued', 'at' => $row->issued_at];
        }
        $out[] = ['event' => 'status', 'at' => $row->updated_at ?? null, 'status' => $row->status ?? null];

        return $out;
    }

    private function caseHistory(object $row): array
    {
        $out = [];
        if (Schema::hasTable('case_filings')) {
            foreach (DB::table('case_filings')->where('case_id', (string) $row->id)->orderBy('created_at')->orderBy('id')->get() as $f) {
                $out[] = ['event' => 'filing', 'at' => $f->created_at, 'form' => $f->filing_form, 'kind' => $f->filing_kind,
                    'title' => $f->title, 'body' => $f->body, 'ruling' => $f->ruling, 'ruling_reason' => $f->ruling_reason];
            }
        }
        foreach (['accepted_at' => 'accepted', 'decided_at' => 'decided', 'closed_at' => 'closed'] as $col => $event) {
            if (($row->{$col} ?? null) !== null) {
                $out[] = ['event' => $event, 'at' => $row->{$col}];
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ the level above

    /**
     * The level above holds the former children now. Its Type B seats are computed again from its
     * direct children with the one ladder. The closed layer is no longer a constituent. Reads one
     * parent's children only.
     *
     * @return array{0:int,1:int,2:int,3:bool,4:?string,5:?string}
     */
    private function resizeTypeB(object $closure, object $step): array
    {
        $parent = $closure->encompassing_jurisdiction_id !== null ? (string) $closure->encompassing_jurisdiction_id : null;
        if ($parent === null || ! Schema::hasTable('legislatures') || ! Schema::hasColumn('legislatures', 'type_b_seats')) {
            return [0, 0, 0, true, null, null];
        }
        $leg = DB::table('legislatures')->where('jurisdiction_id', $parent)->whereNull('deleted_at')
            ->orderBy('created_at')->first();
        if ($leg === null) {
            return [0, 0, 0, true, null, null];
        }

        $children = DB::table('jurisdictions')->where('parent_id', $parent)->whereNull('deleted_at')
            ->where('id', '!=', (string) $closure->intermediary_jurisdiction_id)
            ->when(Schema::hasColumn('jurisdictions', 'lifecycle_status'), fn ($q) => $q->where(fn ($w) => $w->whereNull('lifecycle_status')->orWhere('lifecycle_status', '!=', 'disintermediated')))
            ->pluck(Schema::hasColumn('jurisdictions', 'population') ? 'population' : 'id');
        $populations = Schema::hasColumn('jurisdictions', 'population')
            ? $children->map(fn ($p) => (int) $p)->values()->all()
            : $children->map(fn () => 0)->values()->all();

        $startingRep = Schema::hasTable('constitutional_settings') && Schema::hasColumn('constitutional_settings', 'type_b_seats_per_child')
            ? (int) (DB::table('constitutional_settings')->where('jurisdiction_id', $parent)->value('type_b_seats_per_child') ?? 5)
            : 5;
        $typeA = (int) ($leg->type_a_seats ?? 0);
        $ladder = \App\Services\Legislature\TypeBSeatLadder::apportion($typeA, $populations, $startingRep, (int) array_sum(array_map(fn ($p) => max(0, $p), $populations)));

        $old = (int) $leg->type_b_seats;
        $new = (int) $ladder['seats'];
        // Operator ruling 2026-12-20: at zero the serving panel members keep their seats until
        // the next general election (PanelSeatsEnd). This step does not end them.
        if ($startingRep === 0 && $old > 0 && Schema::hasTable('legislature_members')
            && DB::table('legislature_members')->where('legislature_id', $leg->id)->where('seat_type', 'b')
                ->whereIn('status', ['elected', 'seated'])->whereNull('deleted_at')->exists()) {
            return [0, 0, 0, true, null, null];
        }
        $total = max(0, (int) ($leg->total_seats ?? ($typeA + $old)) - $old + $new);
        $update = ['type_b_seats' => $new, 'updated_at' => now()];
        foreach (['total_seats' => $total, 'quorum_required' => \App\Support\QuorumLaw::required($total),
            'type_b_rep_floor' => $ladder['rep_floor'], 'type_b_needs_districting' => $ladder['needs_districting']] as $col => $value) {
            if (Schema::hasColumn('legislatures', $col)) {
                $update[$col] = $value;
            }
        }
        DB::table('legislatures')->where('id', $leg->id)->update($update);

        $this->detail = ['legislature_id' => (string) $leg->id, 'constituents' => count($populations), 'type_b_before' => $old,
            'type_b_after' => $new, 'rep_floor' => (int) $ladder['rep_floor'], 'needs_districting' => (bool) $ladder['needs_districting'], 'total_seats' => $total];

        return [1, 1, 1, true, null, null];
    }

    // ------------------------------------------------------------------ open cases

    /** @return array{0:int,1:int,2:int,3:bool,4:?string,5:?string} */
    private function listCases(object $closure, object $step, int $n): array
    {
        $courts = $this->markedIds($closure, 'judiciary');
        $rows = collect();
        if ($courts !== [] && Schema::hasTable('cases')) {
            $rows = DB::table('cases')->whereIn('judiciary_id', $courts)->whereNull('deleted_at')
                ->whereNotIn('status', CourtCase::TERMINAL_STATUSES)
                ->when($step->cursor !== null, fn ($q) => $q->where('id', '>', (string) $step->cursor))
                ->orderBy('id')->limit($n)->get(['id', 'judiciary_id', 'docket_no']);
        }

        $listed = $rows->isEmpty() ? [] : DB::table('layer_closure_cases')
            ->whereIn('case_id', $rows->pluck('id')->map(fn ($v) => (string) $v)->all())->pluck('case_id')->map(fn ($v) => (string) $v)->all();
        $now = now();
        $insert = [];
        foreach ($rows as $row) {
            if (! in_array((string) $row->id, $listed, true)) {
                $insert[] = ['id' => (string) Str::uuid(), 'closure_id' => (string) $closure->id, 'case_id' => (string) $row->id,
                    'from_judiciary_id' => (string) $row->judiciary_id, 'from_docket_no' => $row->docket_no, 'state' => 'waiting',
                    'created_at' => $now, 'updated_at' => $now];
            }
        }
        if ($insert !== []) {
            DB::table('layer_closure_cases')->insert($insert);
        }

        $finished = $rows->count() < $n;
        $all = DB::table('layer_closure_cases')->where('closure_id', (string) $closure->id);
        $total = (clone $all)->count();
        $moved = (clone $all)->where('state', 'moved')->count();
        $cursor = $rows->isEmpty() ? $step->cursor : (string) $rows->last()->id;
        $state = ! $finished ? LayerClosures::STATE_RUNNING : ($moved < $total ? LayerClosures::STATE_WAITING : LayerClosures::STATE_DONE);

        return [count($insert), $moved, $total, $finished, $cursor, $state];
    }

    // ------------------------------------------------------------------ helpers

    /** Writes one mark. Returns false when the subject was already marked (a resumed batch). */
    private function mark(object $closure, string $type, string $id, ?string $parent, ?string $place, ?string $user, ?string $previous): bool
    {
        if (DB::table('layer_closure_marks')->where('subject_type', $type)->where('subject_id', $id)->exists()) {
            return false;
        }
        $now = now();
        DB::table('layer_closure_marks')->insert([
            'id' => (string) Str::uuid(),
            'closure_id' => (string) $closure->id,
            'subject_type' => $type,
            'subject_id' => $id,
            'parent_id' => $parent,
            'jurisdiction_id' => $place,
            'user_id' => $user,
            'previous_status' => $previous !== null ? Str::limit($previous, 24, '') : null,
            'closed_on' => (string) $closure->closed_on,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return true;
    }

    /** @return list<string> */
    private function markedIds(object $closure, string $type): array
    {
        return DB::table('layer_closure_marks')->where('closure_id', (string) $closure->id)->where('subject_type', $type)
            ->pluck('subject_id')->map(fn ($v) => (string) $v)->all();
    }

    private function result(object $closure, object $step, int $batch, int $done, int $total, string $state): array
    {
        return array_filter([
            'closure_id' => (string) $closure->id,
            'process_id' => (string) $closure->process_id,
            'step' => (string) $step->step_key,
            'kind' => (string) $step->kind,
            'batch' => $batch,
            'done' => $done,
            'total' => $total,
            'state' => $state,
            'closure' => (string) DB::table('layer_closures')->where('id', $closure->id)->value('status'),
            'detail' => $this->detail,
        ], fn ($v) => $v !== null);
    }
}
