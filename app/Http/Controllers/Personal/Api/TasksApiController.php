<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Tasks\TaskActor;
use App\Services\Tasks\TaskBook;
use App\Services\Tasks\WorkListFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Native tasks and projects. Replaces Planner and To Do as the place tasks live.
 *
 * W-1109: a list can hold a whole list of work. TaskBook owns that part: numbers, sections, states,
 * blockers, the tasks a task waits on, and the history that names who changed what. The pages call
 * these methods with the session of the person; a program or an agent calls them with an API key.
 */
class TasksApiController extends Controller
{
    public function projects(Request $r)
    {
        if (TaskBook::ready()) {
            $f = $r->validate(['owner' => 'nullable|in:me,household,organization', 'owner_id' => 'nullable|uuid']);
            $book = app(TaskBook::class);

            return ['data' => array_values(array_map(fn ($l) => $book->shapeList($l, $book->mayChangeList($r->user(), $l)),
                $book->lists((string) $r->user()->id, $f['owner'] ?? null, $f['owner_id'] ?? null)))];
        }
        // Own lists, and the lists other people let the person see (W-0504).
        $shared = app(\App\Services\Sharing\Audience::class)->readable((string) $r->user()->id, 'task_list');

        return ['data' => DB::table('task_projects')->where(fn ($q) => $q->where(fn ($o) => $o->where('user_id', $r->user()->id)->whereNull('household_id'))->orWhereIn('id', $shared))->orderBy('name')->get()];
    }

    public function createProject(Request $r)
    {
        $d = $r->validate(['name' => 'required|string|max:120'] + (TaskBook::ready() ? $this->listRules() + ['household_id' => 'nullable|uuid', 'organization_id' => 'nullable|uuid|prohibits:household_id'] : []));
        if (TaskBook::ready()) {
            $made = app(TaskBook::class)->createList($r->user(), $d);
            abort_if(is_string($made), 422, is_string($made) ? $made : '');

            return response()->json(['data' => app(TaskBook::class)->shapeList($made, true)], 201);
        }
        $id = (string) Str::uuid();
        DB::table('task_projects')->insert($d + ['id' => $id, 'user_id' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['data' => DB::table('task_projects')->find($id)], 201);
    }

    /** W-1109: one list with its statuses and sections, how many tasks each holds, and the people a task can be given to. */
    public function project(Request $r, string $id)
    {
        $book = $this->book();
        abort_unless($list = $book->list((string) $r->user()->id, $id), 404);
        $counts = $book->search((string) $r->user()->id, ['project_id' => $id, 'per_page' => 1, 'facets' => true])['meta']['facets'];

        return ['data' => $book->shapeList($list, $book->mayChangeList($r->user(), $list)) + ['counts' => $counts, 'people' => $book->people((string) $r->user()->id, $list)]];
    }

    /** W-1109: changes the name, the numbers, the statuses or the sections of a list. */
    public function updateProject(Request $r, string $id)
    {
        $book = $this->book();
        abort_unless($list = $book->list((string) $r->user()->id, $id), 404);
        $done = $book->changeList($r->user(), $list, $r->validate(['name' => 'sometimes|string|max:120'] + $this->listRules()));
        abort_if(is_string($done), $book->mayChangeList($r->user(), $list) ? 422 : 403, is_string($done) ? $done : '');

        return ['data' => $book->shapeList($done, true)];
    }

    /** W-1109: a whole list as a file, in the form it was imported from. */
    public function export(Request $r, string $id, WorkListFile $file)
    {
        abort_unless($list = $this->book()->list((string) $r->user()->id, $id), 404);

        return response($file->export($list), 200, ['Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.(Str::slug((string) $list->name) ?: (string) $list->id).'.json"']);
    }

    /**
     * W-1109: brings a file of work into a list. Without "write" it only says what would happen. A
     * write must name the check it follows ("seen", given by that check), so nobody writes a file
     * unseen. With no list named, a new list of the person is made by the write.
     */
    public function import(Request $r, WorkListFile $file, ?string $id = null)
    {
        $book = $this->book();
        $d = $r->validate(['file' => 'required|file|max:'.(int) (WorkListFile::MAX_BYTES / 1024), 'write' => 'nullable|boolean', 'seen' => 'nullable|string|size:64',
            'name' => 'nullable|string|max:120', 'conflicts' => 'nullable|in:keep,file', 'household_id' => 'nullable|uuid', 'organization_id' => 'nullable|uuid|prohibits:household_id']);
        $list = $id !== null ? $book->list((string) $r->user()->id, $id) : null;
        abort_if($id !== null && $list === null, 404);
        abort_if($list !== null && ! $book->mayChangeList($r->user(), $list), 403, __('You can see this list. You cannot change it.'));
        $text = (string) file_get_contents($r->file('file')->getRealPath());
        $write = (bool) ($d['write'] ?? false);
        abort_if($write && ! hash_equals(WorkListFile::seen($text, $list), (string) ($d['seen'] ?? '')), 409, __('Check the file first. Then bring it in.'));
        $plan = $file->read($text);
        abort_if(is_string($plan), 422, is_string($plan) ? $plan : '');
        if (! $write) {
            return ['data' => $file->plan($plan, $list, ($d['conflicts'] ?? 'keep') === 'file') + ['seen' => WorkListFile::seen($text, $list), 'written' => false, 'project_id' => $list?->id]];
        }
        if ($list === null) {
            $list = $book->createList($r->user(), ['name' => trim((string) ($d['name'] ?? '')) ?: __('Work list')] + array_intersect_key($d, ['household_id' => 1, 'organization_id' => 1]));
            abort_if(is_string($list), 422, is_string($list) ? $list : '');
        }

        return ['data' => $file->write($r->user(), $list, $plan, ($d['conflicts'] ?? 'keep') === 'file') + ['written' => true, 'project_id' => (string) $list->id]];
    }

    public function index(Request $r)
    {
        // W-1109: any filter of a work list, or a page number, answers one page with its total.
        if (TaskBook::ready() && $r->hasAny(['page', 'per_page', 'state', 'section', 'kind', 'blocker', 'assignee', 'blocked', 'q', 'owner', 'sort'])) {
            $f = $r->validate(['status' => 'nullable|in:open,done,cancelled', 'project_id' => 'nullable|uuid', 'owner' => 'nullable|in:me,household,organization', 'owner_id' => 'nullable|uuid',
                'state' => 'nullable|string|max:24', 'section' => 'nullable|string|max:80', 'kind' => 'nullable|string|max:40', 'blocker' => 'nullable|string|max:60',
                'assignee' => 'nullable|string|max:120', 'blocked' => 'nullable|in:0,1,true,false', 'label_id' => 'nullable|uuid', 'due_before' => 'nullable|date', 'q' => 'nullable|string|max:120',
                'sort' => 'nullable|in:'.implode(',', TaskBook::SORTS), 'page' => 'nullable|integer|min:1|max:100000', 'per_page' => 'nullable|integer|min:1|max:'.TaskBook::MAX_PER_PAGE, 'facets' => 'nullable|boolean']);

            return app(TaskBook::class)->search((string) $r->user()->id, array_filter($f, fn ($v) => $v !== null));
        }
        $d = $r->validate(['status' => 'nullable|in:open,done,cancelled', 'project_id' => 'nullable|uuid', 'due_before' => 'nullable|date', 'limit' => 'nullable|integer|min:1|max:500']);
        $shared = app(\App\Services\Sharing\Audience::class)->readable((string) $r->user()->id, 'task_list');
        $q = DB::table('personal_tasks')->where(fn ($w) => $w->where('user_id', $r->user()->id)->orWhereIn('project_id', $shared))->whereNull('deleted_at')
            ->where('status', $d['status'] ?? 'open')
            ->when($d['project_id'] ?? null, fn ($q, $v) => $q->where('project_id', $v))
            ->when($d['due_before'] ?? null, fn ($q, $v) => $q->where('due_at', '<=', $v));

        // Lane labels-projects (W-0604): the label filter of this list. The owner rule above stays in the query.
        app(\App\Services\Labels\Labels::class)->narrow($q, (string) $r->user()->id, $r->query('label_id'), 'task');

        $rows = $q->orderByRaw('due_at asc nulls last')->orderBy('priority')->limit($d['limit'] ?? 200)->get();

        return ['data' => TaskBook::ready() ? app(TaskBook::class)->shape($rows->all()) : $rows];
    }

    /** W-1109: one task with its sources, the tasks it waits on, the tasks that wait on it, and its history. The id, or a number with ?project_id=. */
    public function show(Request $r, string $id)
    {
        $task = $this->book()->find((string) $r->user()->id, $id, $this->listOf($r));
        abort_unless($task, 404);

        return ['data' => $this->book()->detail($r->user(), $task)];
    }

    /** W-1109: who changed this task and when, one page at a time, the newest first. */
    public function history(Request $r, string $id)
    {
        $d = $r->validate(['page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:'.TaskBook::HISTORY]);
        abort_unless($task = $this->book()->find((string) $r->user()->id, $id, $this->listOf($r)), 404);

        return $this->book()->history((string) $task->id, (int) ($d['page'] ?? 1), (int) ($d['per_page'] ?? 50));
    }

    public function store(Request $r)
    {
        $d = $this->rules($r, true);
        if (TaskBook::ready()) {
            $made = $this->book()->create($r->user(), $d, TaskActor::of($r));
            abort_if(is_string($made), 422, is_string($made) ? $made : '');

            return response()->json(['data' => $this->book()->shape([$made])[0]], 201);
        }
        $this->checkProject($r, $d);
        $id = (string) Str::uuid();
        DB::table('personal_tasks')->insert($d + ['id' => $id, 'user_id' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        // Tell the person's other screens that a task was added (ids only, W-0590).
        app(\App\Services\Personal\ChangeFeed::class)->recordFor([$r->user()->id, ...$this->listMembers($d['project_id'] ?? null)], 'task', $id, 'added');

        return response()->json(['data' => DB::table('personal_tasks')->find($id)], 201);
    }

    public function update(Request $r, string $id)
    {
        if (TaskBook::ready()) {
            abort_unless($task = $this->book()->find((string) $r->user()->id, $id, $this->listOf($r)), 404);
            // A task the person sees and may not change: 404, as before for a list that is not theirs to change.
            abort_unless($this->book()->mayChange($r->user(), $task), 404);
            $done = $this->book()->change($r->user(), $task, $this->rules($r, false), TaskActor::of($r));
            abort_if(is_string($done), 422, is_string($done) ? $done : '');

            return ['data' => $this->book()->shape([$done])[0]];
        }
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
        if (TaskBook::ready()) {
            abort_unless(($task = $this->book()->find((string) $r->user()->id, $id, $this->listOf($r))) && $this->book()->remove($r->user(), $task, TaskActor::of($r)) === null, 404);

            return response()->noContent();
        }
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
            'title' => ($create ? 'required' : 'sometimes').'|string|max:240', 'notes' => 'nullable|string|max:5000',
            'status' => 'nullable|in:open,done,cancelled', 'priority' => 'nullable|integer|between:1,5',
            'due_at' => 'nullable|date', 'remind_at' => 'nullable|date', 'project_id' => 'nullable|uuid', 'repeat_rule' => 'nullable|string|max:60',
        ] + (TaskBook::ready() ? [
            'section' => 'nullable|string|max:80', 'kind' => 'nullable|string|max:40', 'state' => 'nullable|string|max:24', 'blocker' => 'nullable|string|max:60',
            'done_when' => 'nullable|string|max:5000', 'sort_order' => 'nullable|integer|between:-1000000,1000000',
            'depends_on' => 'sometimes|array|max:100', 'depends_on.*' => 'string|max:40', 'sources' => 'sometimes|array|max:100', 'sources.*' => 'string|max:500',
            'assignee' => 'nullable|array', 'assignee.kind' => 'required_with:assignee|in:person,agent', 'assignee.id' => 'required_if:assignee.kind,person|nullable|uuid', 'assignee.name' => 'nullable|string|max:120',
            'note' => 'nullable|string|max:5000',
        ] + ($create ? ['number' => 'nullable|string|max:40'] : []) : []));
    }

    /** The parts of a list a person sets (W-1109). */
    private function listRules(): array
    {
        return [
            'number_prefix' => ['nullable', 'string', 'max:16', 'regex:/^[\p{L}\p{N}_.\-]+$/u'],
            'statuses' => 'nullable|array|max:20', 'statuses.*.key' => ['required', 'string', 'max:24', 'regex:/^[a-z0-9_]+$/'],
            'statuses.*.is' => 'required|in:open,done,cancelled', 'statuses.*.name' => 'nullable|string|max:60',
            'sections' => 'nullable|array|max:300', 'sections.*.id' => 'required|string|max:80', 'sections.*.name' => 'nullable|string|max:200',
        ];
    }

    /** The list that a number in the address belongs to: ?list= or ?project_id=. Never from the body, where project_id moves the task. */
    private function listOf(Request $r): ?string
    {
        $list = $r->query('list') ?? $r->query('project_id');

        return is_string($list) ? $list : null;
    }

    private function book(): TaskBook
    {
        abort_unless(TaskBook::ready(), 503, __('This box needs its database update first.'));

        return app(TaskBook::class);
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
