<?php

namespace App\Http\Controllers\Jurisdictions;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Controller;
use App\Jobs\RunLayerClosureJob;
use App\Models\DisintermediationProcess;
use App\Models\Judiciary;
use App\Services\Jurisdictions\LayerClosure\CaseVenue;
use App\Services\Jurisdictions\LayerClosure\LayerClosures;
use App\Support\SurfaceMeta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lane middle-layer (W-0710): the page of one closing of a dissolved middle layer.
 *
 * It shows each step with its count and state, what the closing closed, the copies each former
 * child received, and the open cases that wait for their justices. Anyone may read it, signed in
 * or not, like the other jurisdiction lifecycle pages. Two actions need a signed-in person: asking
 * the job to continue (harmless, it only resumes), and the justices' venue order (F-JDG-021, the
 * engine and its handler decide who may file it).
 *
 * Every list is bounded. No request scans a large table: the copies, marks and waiting cases are
 * read by the closing id, and names are read by id.
 */
class LayerClosingController extends Controller
{
    /** How many rows one list on the page shows. */
    private const PAGE_ROWS = 100;

    public function show(Request $request, string $process, LayerClosures $closures, CaseVenue $venue): Response
    {
        $p = DisintermediationProcess::query()->findOrFail($process);
        $closure = $closures->forProcess((string) $p->id);
        $children = $closure !== null ? LayerClosures::children($closure) : [];
        $names = $this->names(array_merge([(string) $p->intermediary_jurisdiction_id, (string) $p->encompassing_jurisdiction_id], $children));

        $props = [
            'surface' => SurfaceMeta::for('jurisdictions/disintermediation'),
            'process' => [
                'id' => (string) $p->id,
                'status' => (string) $p->status,
                'intermediary' => $names[(string) $p->intermediary_jurisdiction_id] ?? (string) $p->intermediary_jurisdiction_id,
                'encompassing' => $names[(string) $p->encompassing_jurisdiction_id] ?? (string) $p->encompassing_jurisdiction_id,
            ],
            'closure' => null,
            'steps' => [],
            'closed' => [],
            'judges_ended' => 0,
            'cases' => ['rows' => [], 'total' => 0, 'waiting' => 0],
            'children' => [],
            'viewer_may_order' => false,
            'copies' => null,
            'copy' => null,
        ];

        if ($closure === null) {
            return Inertia::render('Jurisdictions/LayerClosing', $props);
        }

        $props['closure'] = [
            'id' => (string) $closure->id,
            'status' => (string) $closure->status,
            'closed_on' => (string) $closure->closed_on,
            'started_at' => $closure->started_at,
            'finished_at' => $closure->finished_at,
        ];
        $props['steps'] = array_map(fn ($s) => [
            'key' => (string) $s->step_key,
            'kind' => (string) $s->kind,
            'target' => $s->target_jurisdiction_id !== null ? ($names[(string) $s->target_jurisdiction_id] ?? (string) $s->target_jurisdiction_id) : null,
            'state' => (string) $s->state,
            'done' => (int) $s->done_count,
            'total' => (int) $s->total_count,
            'batches' => (int) $s->batches,
        ], $closures->steps((string) $closure->id));

        $props['closed'] = DB::table('layer_closure_marks')->where('closure_id', $closure->id)
            ->whereIn('subject_type', ['legislature', 'executive', 'judiciary'])->orderBy('subject_type')->limit(self::PAGE_ROWS)
            ->get(['subject_type', 'subject_id', 'previous_status', 'closed_on'])
            ->map(fn ($m) => ['type' => (string) $m->subject_type, 'id' => (string) $m->subject_id, 'previous_status' => $m->previous_status, 'closed_on' => (string) $m->closed_on])
            ->all();
        $props['judges_ended'] = DB::table('layer_closure_marks')->where('closure_id', $closure->id)->where('subject_type', 'judicial_seat')->count();

        $props['cases'] = $this->cases($closure, $names);

        $user = $request->user();
        $courts = DB::table('layer_closure_marks')->where('closure_id', $closure->id)->where('subject_type', 'judiciary')->pluck('subject_id')->all();
        foreach ($courts as $court) {
            if ($venue->mayOrder($user, (string) $court)) {
                $props['viewer_may_order'] = true;
                break;
            }
        }

        $counts = DB::table('layer_record_copies')->where('closure_id', $closure->id)
            ->select('target_jurisdiction_id', 'source_type', DB::raw('count(*) as n'))
            ->groupBy('target_jurisdiction_id', 'source_type')->get();
        $laws = Schema::hasTable('law_merge_resolutions') ? DB::table('law_merge_resolutions')->where('process_id', (string) $p->id)
            ->select('target_jurisdiction_id', DB::raw('count(*) as n'))->groupBy('target_jurisdiction_id')->pluck('n', 'target_jurisdiction_id') : collect();
        $working = $children === [] || ! Schema::hasTable('judiciaries') ? [] : Judiciary::onlyGeneral(DB::table('judiciaries'))->whereIn('jurisdiction_id', $children)->whereNull('deleted_at')
            ->whereIn('status', Judiciary::OPERATING_STATUSES)->pluck('jurisdiction_id')->map(fn ($v) => (string) $v)->all();
        $props['children'] = array_map(function (string $child) use ($names, $counts, $laws, $working) {
            $mine = $counts->where('target_jurisdiction_id', $child);

            return [
                'id' => $child,
                'name' => $names[$child] ?? $child,
                'has_court' => in_array($child, $working, true),
                'laws' => (int) ($laws[$child] ?? 0),
                'committees' => (int) ($mine->firstWhere('source_type', 'committee')->n ?? 0),
                'orders' => (int) ($mine->firstWhere('source_type', 'executive_order')->n ?? 0),
                'court_records' => (int) ($mine->firstWhere('source_type', 'court_case')->n ?? 0),
            ];
        }, $children);

        $child = $request->query('child');
        if (is_string($child) && in_array($child, $children, true)) {
            $props['copies'] = [
                'child' => $names[$child] ?? $child,
                'child_id' => $child,
                'rows' => DB::table('layer_record_copies')->where('closure_id', $closure->id)->where('target_jurisdiction_id', $child)
                    ->orderBy('source_type')->orderBy('title')->limit(self::PAGE_ROWS)
                    ->get(['id', 'source_type', 'title', 'source_status', 'copied_at'])
                    ->map(fn ($c) => ['id' => (string) $c->id, 'type' => (string) $c->source_type, 'title' => (string) $c->title,
                        'source_status' => $c->source_status, 'copied_at' => $c->copied_at])->all(),
            ];
        }

        $copyId = $request->query('copy');
        if (is_string($copyId) && Str::isUuid($copyId)) {
            $copy = DB::table('layer_record_copies')->where('closure_id', $closure->id)->where('id', $copyId)->first();
            if ($copy !== null) {
                $snapshot = json_decode((string) $copy->snapshot, true) ?: [];
                $props['copy'] = [
                    'id' => (string) $copy->id,
                    'type' => (string) $copy->source_type,
                    'title' => (string) $copy->title,
                    'source_status' => $copy->source_status,
                    'held_by' => $names[(string) $copy->target_jurisdiction_id] ?? (string) $copy->target_jurisdiction_id,
                    'from' => $names[(string) $copy->source_jurisdiction_id] ?? (string) $copy->source_jurisdiction_id,
                    'copied_at' => $copy->copied_at,
                    // The page shows what happened and when. Filing text stays with the court record.
                    'history' => array_map(fn ($h) => [
                        'event' => (string) ($h['event'] ?? ''),
                        'at' => $h['at'] ?? null,
                        'title' => isset($h['title']) ? Str::limit((string) $h['title'], 200) : null,
                        'status' => $h['status'] ?? null,
                    ], array_slice((array) ($snapshot['history'] ?? []), 0, self::PAGE_ROWS)),
                ];
            }
        }

        return Inertia::render('Jurisdictions/LayerClosing', $props);
    }

    /** POST — ask the job to continue. It resumes from the step cursors and does nothing twice. */
    public function resume(Request $request, string $process, LayerClosures $closures): RedirectResponse|JsonResponse
    {
        $closure = $closures->forProcess($process);
        abort_if($closure === null, 404);
        RunLayerClosureJob::dispatch((string) $closure->id);

        return $request->expectsJson() ? response()->json(['ok' => true]) : back()->with('status', 'layer-closing-continued');
    }

    /** POST — a justice's venue order (F-JDG-021). The engine records it or refuses it with a reason. */
    public function venue(Request $request, string $case, ConstitutionalEngine $engine): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'to_jurisdiction_id' => ['required', 'uuid'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $result = $engine->file('F-JDG-021', $request->user(), [
            'case_id' => $case,
            'to_jurisdiction_id' => $data['to_jurisdiction_id'],
            'jurisdiction_id' => $data['to_jurisdiction_id'],
            'reason' => $data['reason'] ?? null,
        ]);

        return $request->expectsJson()
            ? response()->json(['ok' => true, 'case' => $result->recorded])
            : back()->with('status', 'case-moved');
    }

    /** The open cases of the closed court, waiting or moved. */
    private function cases(object $closure, array $names): array
    {
        $base = fn () => DB::table('layer_closure_cases')->where('closure_id', $closure->id);
        $rows = $base()->orderByRaw("case when state = 'waiting' then 0 else 1 end")->orderBy('from_docket_no')->limit(self::PAGE_ROWS)->get();
        $info = $rows->isEmpty() ? collect() : DB::table('cases')->whereIn('id', $rows->pluck('case_id')->all())->get(['id', 'title', 'status'])->keyBy('id');

        return [
            'total' => $base()->count(),
            'waiting' => $base()->where('state', 'waiting')->count(),
            'rows' => $rows->map(function ($r) use ($info, $names) {
                $c = $info->get($r->case_id);

                return [
                    'case_id' => (string) $r->case_id,
                    'docket' => (string) ($r->from_docket_no ?? ''),
                    'title' => $c !== null ? (string) $c->title : '',
                    'case_status' => $c !== null ? (string) $c->status : '',
                    'state' => (string) $r->state,
                    'to' => $r->to_jurisdiction_id !== null ? ($names[(string) $r->to_jurisdiction_id] ?? (string) $r->to_jurisdiction_id) : null,
                    'new_docket' => $r->new_docket_no,
                    'ordered_at' => $r->ordered_at,
                ];
            })->all(),
        ];
    }

    /** @return array<string, string> */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, fn ($id) => is_string($id) && Str::isUuid($id))));

        return $ids === [] ? [] : DB::table('jurisdictions')->whereIn('id', $ids)->pluck('name', 'id')->map(fn ($v) => (string) $v)->all();
    }
}
