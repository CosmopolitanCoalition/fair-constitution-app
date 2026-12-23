<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Native tasks and projects. Replaces Planner and To Do as the place tasks live. */
class TasksApiController extends Controller
{
    public function projects(Request $r)
    {
        // Own lists, and the lists other people let the person see (W-0504).
        $shared = app(\App\Services\Sharing\Audience::class)->readable((string) $r->user()->id, 'task_list');

        return ['data' => DB::table('task_projects')->where(fn ($q) => $q->where(fn ($o) => $o->where('user_id', $r->user()->id)->whereNull('household_id'))->orWhereIn('id', $shared))->orderBy('name')->get()];
    }

    public function createProject(Request $r)
    {
        $d = $r->validate(['name' => 'required|string|max:120']);
        $id = (string) Str::uuid();
        DB::table('task_projects')->insert($d + ['id' => $id, 'user_id' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['data' => DB::table('task_projects')->find($id)], 201);
    }

    public function index(Request $r)
    {
        $d = $r->validate(['status' => 'nullable|in:open,done,cancelled', 'project_id' => 'nullable|uuid', 'due_before' => 'nullable|date', 'limit' => 'nullable|integer|min:1|max:500']);
        $shared = app(\App\Services\Sharing\Audience::class)->readable((string) $r->user()->id, 'task_list');
        $q = DB::table('personal_tasks')->where(fn ($w) => $w->where('user_id', $r->user()->id)->orWhereIn('project_id', $shared))->whereNull('deleted_at')
            ->where('status', $d['status'] ?? 'open')
            ->when($d['project_id'] ?? null, fn ($q, $v) => $q->where('project_id', $v))
            ->when($d['due_before'] ?? null, fn ($q, $v) => $q->where('due_at', '<=', $v));

        // Lane labels-projects (W-0604): the label filter of this list. The owner rule above stays in the query.
        app(\App\Services\Labels\Labels::class)->narrow($q, (string) $r->user()->id, $r->query('label_id'), 'task');

        return ['data' => $q->orderByRaw('due_at asc nulls last')->orderBy('priority')->limit($d['limit'] ?? 200)->get()];
    }

    public function store(Request $r)
    {
        $d = $this->rules($r, true);
        $this->checkProject($r, $d);
        $id = (string) Str::uuid();
        DB::table('personal_tasks')->insert($d + ['id' => $id, 'user_id' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        // Tell the person's other screens that a task was added (ids only, W-0590).
        app(\App\Services\Personal\ChangeFeed::class)->recordFor([$r->user()->id, ...$this->listMembers($d['project_id'] ?? null)], 'task', $id, 'added');

        return response()->json(['data' => DB::table('personal_tasks')->find($id)], 201);
    }

    public function update(Request $r, string $id)
    {
        $t = $this->own($r, $id);
        $d = $this->rules($r, false);
        $this->checkProject($r, $d);
        if (($d['status'] ?? null) === 'done' && $t->status !== 'done') {
            $d['completed_at'] = now();
        } elseif (($d['status'] ?? null) === 'open') {
            $d['completed_at'] = null;
        }
        DB::table('personal_tasks')->where('id', $t->id)->update($d + ['updated_at' => now()]);
        app(\App\Services\Personal\ChangeFeed::class)->recordFor([$r->user()->id, $t->user_id, ...$this->listMembers($t->project_id),
            ...$this->listMembers(array_key_exists('project_id', $d) ? $d['project_id'] : null)], 'task', (string) $t->id, 'changed');

        return ['data' => DB::table('personal_tasks')->find($t->id)];
    }

    public function destroy(Request $r, string $id)
    {
        $t = $this->own($r, $id);
        // The change time moves too, so the person's own boxes read the delete at the next sync (OwnSyncStores::after).
        DB::table('personal_tasks')->where('id', $t->id)->update(['deleted_at' => now(), 'updated_at' => now()]);
        app(\App\Services\Personal\ChangeFeed::class)->recordFor([$r->user()->id, $t->user_id, ...$this->listMembers($t->project_id)], 'task', (string) $t->id, 'removed');

        return response()->noContent();
    }

    /** Insert or update tasks pulled from Planner or To Do, keyed by (source, external id). */
    public function sync(Request $r)
    {
        $d = $r->validate([
            'source' => 'required|in:microsoft,google', 'tasks' => 'required|array|max:500',
            'tasks.*.external_id' => 'required|string|max:200', 'tasks.*.title' => 'required|string|max:240',
            'tasks.*.status' => 'nullable|in:open,done,cancelled', 'tasks.*.due_at' => 'nullable|date',
        ]);
        foreach ($d['tasks'] as $t) {
            DB::table('personal_tasks')->updateOrInsert(
                ['user_id' => $r->user()->id, 'external_source' => $d['source'], 'external_id' => $t['external_id']],
                array_intersect_key($t, array_flip(['title', 'status', 'due_at'])) + ['deleted_at' => null, 'updated_at' => now()]
                + ['id' => (string) Str::uuid(), 'created_at' => now()],
            );
        }

        // One row for the whole pull: the screens load the list again.
        app(\App\Services\Personal\ChangeFeed::class)->record((string) $r->user()->id, 'task', null, 'synced');

        return ['synced' => count($d['tasks'])];
    }

    /**
     * W-0590: the members of the household that owns a task list, so a task on that list reaches
     * the screens of every member. Empty for a list with no household.
     *
     * @return list<string>
     */
    private function listMembers(?string $projectId): array
    {
        if ($projectId === null || ! Str::isUuid($projectId)) {
            return [];
        }
        $household = rescue(fn () => DB::table('task_projects')->where('id', $projectId)->value('household_id'), null, false);

        return app(\App\Services\Personal\ChangeFeed::class)->householdMembers($household === null ? null : (string) $household);
    }

    private function rules(Request $r, bool $create): array
    {
        return $r->validate([
            'title' => __(':value|string|max:240', ['value' => $create ? 'required' : 'sometimes']), 'notes' => 'nullable|string|max:5000',
            'status' => 'nullable|in:open,done,cancelled', 'priority' => 'nullable|integer|between:1,5',
            'due_at' => 'nullable|date', 'remind_at' => 'nullable|date', 'project_id' => 'nullable|uuid', 'repeat_rule' => 'nullable|string|max:60',
        ]);
    }

    private function checkProject(Request $r, array $d): void
    {
        if (! empty($d['project_id'])) {
            $shared = app(\App\Services\Household\Households::class)->shared((string) $r->user()->id, 'task_projects', true);
            abort_unless(DB::table('task_projects')->where('id', $d['project_id'])->where(fn ($w) => $w->where('user_id', $r->user()->id)->orWhereIn('id', $shared))->exists(), 422, __('Unknown project.'));
        }
    }

    private function own(Request $r, string $id): object
    {
        $shared = app(\App\Services\Household\Households::class)->shared((string) $r->user()->id, 'task_projects', true);
        $t = DB::table('personal_tasks')->where('id', $id)->where(fn ($w) => $w->where('user_id', $r->user()->id)->orWhereIn('project_id', $shared))->whereNull('deleted_at')->first();
        abort_unless($t, 404);

        return $t;
    }
}
