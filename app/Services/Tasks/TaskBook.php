<?php

namespace App\Services\Tasks;

use App\Models\User;
use App\Services\Household\Households;
use App\Services\Labels\Labels;
use App\Services\Organizations\OrgAssets;
use App\Services\Personal\ChangeFeed;
use App\Services\Sharing\Audience;
use App\Support\ReaderLanguage;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1109: the one owner of a task that is part of a list of work.
 *
 * A task is a row of personal_tasks and a list is a row of task_projects, as before. This class
 * adds what a list of work needs: a number, a section, a kind, a state out of the statuses of the
 * list, a blocker, the text that says when it is done, who it is given to, the tasks it waits on,
 * and a dated history that names who changed what.
 *
 * WHO SEES. The rule of the task lists stands: the person's own tasks, and every task of a list
 * that a household, an organization or another person lets them see (Audience).
 * WHO CHANGES. The person's own tasks, the lists of a household where they are more than a guest,
 * and the lists of an organization where they are an officer (OrgAssets::mayManage).
 *
 * STATE AND STATUS. personal_tasks.status stays open, done or cancelled, so every other reader of
 * tasks counts right. "state" is the finer word of the list. Each state stands for one status. A
 * writer that knows only the status leaves the state behind; the read then shows the first state
 * of that status, so the two never say different things.
 *
 * Methods that change something return the row, or one plain sentence that says why they did not.
 */
class TaskBook
{
    public const PER_PAGE = 50;

    public const MAX_PER_PAGE = 200;

    /** The most lines of history one read returns. */
    public const HISTORY = 200;

    private const MAX_WAITS = 100;

    /** The states every list has until it names its own. The key, and the status it stands for. */
    public const STATES = ['open' => 'open', 'doing' => 'open', 'blocked' => 'open', 'awaiting_go' => 'open', 'deferred' => 'open', 'done' => 'done', 'moot' => 'cancelled'];

    /** A blocker that means "nothing". */
    public const NO_BLOCKER = 'none';

    public const SORTS = ['order', 'number', 'title', 'due', 'changed', 'section', 'state'];

    /** The fields a change may name, and their longest text. */
    public const TEXTS = ['title' => 240, 'notes' => 5000, 'section' => 80, 'work_kind' => 40, 'blocker' => 60, 'done_when' => 5000];

    private static ?bool $ready = null;

    public function __construct(private readonly Audience $audience, private readonly Households $households, private readonly OrgAssets $orgs) {}

    /** True when this box has the tables of W-1109. */
    public static function ready(): bool
    {
        return app()->runningUnitTests()
            ? Schema::hasTable('task_history') && Schema::hasColumn('personal_tasks', 'number')
            : self::$ready ??= Schema::hasTable('task_history') && Schema::hasColumn('personal_tasks', 'number');
    }

    // ── Lists ────────────────────────────────────────────────────────────────────────────────

    /**
     * The lists the person sees, by id. $owner narrows them: "me", "household" or "organization".
     *
     * @return array<string, object>
     */
    public function lists(string $userId, ?string $owner = null, ?string $ownerId = null): array
    {
        $shared = $this->audience->readable($userId, 'task_list');

        return DB::table('task_projects')
            ->where(fn ($q) => $q->where(fn ($o) => $o->where('user_id', $userId)->whereNull('household_id'))->orWhereIn('id', $shared))
            ->when($owner === 'me', fn ($q) => $q->where('user_id', $userId)->whereNull('household_id'))
            ->when($owner === 'household', fn ($q) => $q->whereNotNull('household_id')->when($ownerId, fn ($w) => $w->where('household_id', $ownerId)))
            ->when($owner === 'organization', fn ($q) => Schema::hasColumn('task_projects', 'organization_id')
                ? $q->whereNotNull('organization_id')->when($ownerId, fn ($w) => $w->where('organization_id', $ownerId)) : $q->whereRaw('1 = 0'))
            ->orderBy('name')->get()->keyBy(fn ($l) => (string) $l->id)->all();
    }

    /** One list the person sees, or null. */
    public function list(string $userId, ?string $id): ?object
    {
        return $id !== null && Str::isUuid($id) ? ($this->lists($userId)[strtolower($id)] ?? null) : null;
    }

    public function mayChangeList(User $user, object $list): bool
    {
        if (($list->organization_id ?? null) !== null) {
            return $this->orgs->mayManage($user, (string) $list->organization_id);
        }
        if ($list->household_id !== null) {
            return in_array((string) $list->household_id, $this->households->ids((string) $user->getKey(), true), true);
        }

        return (string) $list->user_id === (string) $user->getKey();
    }

    /** What a screen or a program reads about a list. */
    public function shapeList(object $list, ?bool $mayChange = null): array
    {
        return ['id' => (string) $list->id, 'name' => (string) $list->name, 'user_id' => $list->user_id, 'household_id' => $list->household_id,
            'organization_id' => $list->organization_id ?? null, 'status' => $list->status, 'created_at' => $list->created_at, 'updated_at' => $list->updated_at,
            'number_prefix' => $list->number_prefix ?? null, 'statuses' => self::statuses($list),
            'sections' => array_map(fn ($s) => ['id' => (string) ($s['id'] ?? ''), 'name' => (string) ($s['name'] ?? $s['id'] ?? '')], self::json($list->sections ?? null))]
            + ($mayChange === null ? [] : ['can_change' => $mayChange]);
    }

    /**
     * The statuses of a list: the key, the status it stands for, and the name a person gave it.
     *
     * @return list<array{key: string, is: string, name: ?string}>
     */
    public static function statuses(?object $list): array
    {
        $own = self::json($list->statuses ?? null);
        if ($own !== []) {
            return array_map(fn ($s) => ['key' => (string) $s['key'], 'is' => (string) $s['is'], 'name' => $s['name'] ?? null], $own);
        }

        return array_map(fn ($k, $is) => ['key' => $k, 'is' => $is, 'name' => null], array_keys(self::STATES), self::STATES);
    }

    /** Makes a list for the person, for a household or for an organization. */
    public function createList(User $user, array $d): object|string
    {
        $row = ['id' => (string) Str::uuid(), 'user_id' => (string) $user->getKey(), 'name' => mb_substr(trim((string) $d['name']), 0, 120),
            'household_id' => $d['household_id'] ?? null, 'created_at' => now(), 'updated_at' => now()];
        if (($d['organization_id'] ?? null) !== null) {
            $row = ['user_id' => null, 'household_id' => null, 'organization_id' => $d['organization_id']] + $row;
        }
        if (! $this->mayChangeList($user, (object) $row)) {
            return $row['household_id'] !== null ? __('Only a member of the household makes a list for it.') : __('Only an officer of the organization does this.');
        }
        DB::table('task_projects')->insert($row);
        $list = DB::table('task_projects')->where('id', $row['id'])->first();

        return array_intersect_key($d, ['number_prefix' => 1, 'statuses' => 1, 'sections' => 1]) === [] ? $list : $this->changeList($user, $list, $d);
    }

    /**
     * Changes a list: its name, the form of its numbers, its statuses and its sections. When a list
     * gets numbers, the tasks it already holds are numbered in the order they were added.
     */
    public function changeList(User $user, object $list, array $d): object|string
    {
        if (! $this->mayChangeList($user, $list)) {
            return __('You can see this list. You cannot change it.');
        }
        $set = [];
        if (isset($d['name']) && trim((string) $d['name']) !== '') {
            $set['name'] = mb_substr(trim((string) $d['name']), 0, 120);
        }
        if (array_key_exists('statuses', $d)) {
            $statuses = array_map(fn ($s) => ['key' => (string) $s['key'], 'is' => (string) $s['is']] + (($s['name'] ?? null) ? ['name' => (string) $s['name']] : []), (array) ($d['statuses'] ?? []));
            if (count(array_unique(array_column($statuses, 'key'))) !== count($statuses)) {
                return __('Two statuses have the same name.');
            }
            if ($statuses !== [] && array_diff(['open', 'done'], array_column($statuses, 'is')) !== []) {
                return __('A list needs one status for open work and one for finished work.');
            }
            $set['statuses'] = $statuses === [] ? null : json_encode($statuses);
        }
        if (array_key_exists('sections', $d)) {
            // A section that came with a file keeps the other parts the file gave it.
            $old = collect(self::json($list->sections ?? null))->keyBy(fn ($s) => (string) ($s['id'] ?? ''));
            $set['sections'] = json_encode(array_map(fn ($s) => array_merge((array) $old->get((string) $s['id'], []), ['id' => (string) $s['id'], 'name' => (string) ($s['name'] ?? $s['id'])]),
                (array) ($d['sections'] ?? [])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $numbers = array_key_exists('number_prefix', $d) && (string) $d['number_prefix'] !== (string) $list->number_prefix;
        if ($numbers) {
            $set['number_prefix'] = trim((string) $d['number_prefix']) !== '' ? mb_substr(trim((string) $d['number_prefix']), 0, 16) : null;
        }
        if ($set !== []) {
            DB::table('task_projects')->where('id', $list->id)->update($set + ['updated_at' => now()]);
        }
        if ($numbers && $set['number_prefix'] !== null) {
            foreach (DB::table('personal_tasks')->where('project_id', $list->id)->whereNull('number')->whereNull('deleted_at')
                ->orderBy('created_at')->orderBy('id')->pluck('id')->all() as $id) {
                $this->number((string) $list->id, (string) $id);
            }
        }

        return DB::table('task_projects')->where('id', $list->id)->first();
    }

    /** Gives a task the next number of its list. Nothing happens in a list without numbers. */
    public function number(string $listId, string $taskId): ?string
    {
        if (! self::ready()) {
            return null;
        }

        return DB::transaction(function () use ($listId, $taskId) {
            $list = DB::table('task_projects')->where('id', $listId)->lockForUpdate()->first();
            if (($list->number_prefix ?? null) === null) {
                return null;
            }
            $next = max(1, (int) $list->next_number);
            do {
                $number = $list->number_prefix.str_pad((string) $next++, (int) $list->number_digits, '0', STR_PAD_LEFT);
            } while (DB::table('personal_tasks')->where('project_id', $listId)->where('number', $number)->exists());
            DB::table('task_projects')->where('id', $listId)->update(['next_number' => $next]);
            DB::table('personal_tasks')->where('id', $taskId)->update(['number' => $number]);
            // A task that waited on this number before it was here now has its task.
            DB::table('task_dependencies')->where('project_id', $listId)->whereNull('needs_id')->where('needs_number', $number)->update(['needs_id' => $taskId]);

            return $number;
        });
    }

    // ── Reading tasks ────────────────────────────────────────────────────────────────────────

    /** The tasks the person sees, as a query on personal_tasks. */
    public function visible(string $userId): Builder
    {
        $shared = $this->audience->readable($userId, 'task_list');

        return DB::table('personal_tasks')->whereNull('personal_tasks.deleted_at')
            ->where(fn ($w) => $w->where('personal_tasks.user_id', $userId)->orWhereIn('personal_tasks.project_id', $shared));
    }

    /** One task the person sees, by its id, or by its number in a named list. */
    public function find(string $userId, string $id, ?string $listId = null): ?object
    {
        if (Str::isUuid($id)) {
            return $this->visible($userId)->where('personal_tasks.id', strtolower($id))->first();
        }

        return $listId !== null && Str::isUuid($listId) && self::ready()
            ? $this->visible($userId)->where('project_id', strtolower($listId))->whereRaw('lower(number) = ?', [mb_strtolower(trim($id))])->first() : null;
    }

    public function mayChange(User $user, object $task): bool
    {
        if ($task->user_id !== null && (string) $task->user_id === (string) $user->getKey()) {
            return true;
        }
        $list = $task->project_id !== null ? DB::table('task_projects')->where('id', $task->project_id)->first() : null;

        return $list !== null && ($list->household_id !== null || ($list->organization_id ?? null) !== null) && $this->mayChangeList($user, $list);
    }

    /**
     * One page of tasks, with the filters of the caller. Every filter is in the query, so a list
     * of thousands of rows is read one page at a time.
     *
     * @param  array<string, mixed>  $f  project_id, owner, owner_id, status, state, section, kind, blocker, assignee, blocked, label_id, due_before, q, sort, page, per_page, facets
     * @param  (callable(Builder): mixed)|null  $narrow  takes more rows away, for a caller that must not read all of them
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function search(string $userId, array $f, ?callable $narrow = null): array
    {
        $per = max(1, min(self::MAX_PER_PAGE, (int) ($f['per_page'] ?? self::PER_PAGE)));
        $page = max(1, (int) ($f['page'] ?? 1));
        $lists = $this->lists($userId);
        $list = isset($f['project_id']) ? ($lists[strtolower((string) $f['project_id'])] ?? null) : null;
        $q = $this->visible($userId);
        if ($narrow !== null) {
            $narrow($q);
        }
        if (isset($f['project_id'])) {
            $q->where('project_id', strtolower((string) $f['project_id']));
        } elseif (isset($f['owner'])) {
            $ids = array_keys($this->lists($userId, (string) $f['owner'], $f['owner_id'] ?? null));
            $q->where(fn ($w) => $w->whereIn('project_id', $ids)
                ->when($f['owner'] === 'me', fn ($o) => $o->orWhere(fn ($n) => $n->whereNull('project_id')->where('personal_tasks.user_id', $userId))));
        }
        $all = clone $q;
        $this->narrow($q, $userId, $f, $list);
        $total = (clone $q)->count();
        $this->order($q, (string) ($f['sort'] ?? 'order'));
        $rows = $q->offset(($page - 1) * $per)->limit($per)->get('personal_tasks.*');
        $out = ['data' => $this->shape($rows->all(), $lists), 'meta' => ['total' => $total, 'page' => $page, 'per_page' => $per, 'pages' => max(1, (int) ceil($total / $per))]];
        if (($f['facets'] ?? false) && isset($f['project_id'])) {
            $out['meta']['facets'] = $this->facets($all, $list);
        }

        return $out;
    }

    private function narrow(Builder $q, string $userId, array $f, ?object $list): void
    {
        $filled = fn (string $k) => isset($f[$k]) && $f[$k] !== '';
        if ($filled('status')) {
            $q->where('status', $f['status']);
        }
        if ($filled('state')) {
            $set = collect(self::statuses($list));
            $is = $set->firstWhere('key', $f['state'])['is'] ?? null;
            if ($is === null) {
                $q->whereRaw('1 = 0');
            } else {
                $same = $set->where('is', $is)->pluck('key')->all();
                $q->where('status', $is)->where(fn ($w) => $w->where('state', $f['state'])
                    // The first state of a status also takes the rows whose own state says nothing or something else.
                    ->when($same[0] === $f['state'], fn ($o) => $o->orWhereNull('state')->orWhereNotIn('state', $same)));
            }
        }
        foreach (['section' => 'section', 'kind' => 'work_kind'] as $name => $column) {
            if ($filled($name)) {
                $q->where($column, $f[$name]);
            }
        }
        if ($filled('blocker')) {
            $f['blocker'] === self::NO_BLOCKER ? $q->where(fn ($w) => $w->whereNull('blocker')->orWhereIn('blocker', ['', self::NO_BLOCKER])) : $q->where('blocker', $f['blocker']);
        }
        if ($filled('assignee')) {
            match (true) {
                $f['assignee'] === 'me' => $q->where('assignee_kind', 'person')->where('assignee_id', $userId),
                $f['assignee'] === 'none' => $q->whereNull('assignee_kind'),
                $f['assignee'] === 'agent' => $q->where('assignee_kind', 'agent'),
                Str::isUuid((string) $f['assignee']) => $q->where('assignee_id', strtolower((string) $f['assignee'])),
                default => $q->where('assignee_name', $f['assignee']),
            };
        }
        if ($filled('blocked')) {
            filter_var($f['blocked'], FILTER_VALIDATE_BOOL) ? $q->where(fn ($w) => $this->whereBlocked($w)) : $q->where('status', 'open')->whereNot(fn ($w) => $this->whereBlocked($w));
        }
        if ($filled('due_before')) {
            $q->where('due_at', '<=', $f['due_before']);
        }
        if ($filled('q')) {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim((string) $f['q']))).'%';
            $q->where(fn ($w) => $w->whereRaw("lower(title) like ? escape '!'", [$like])->orWhereRaw("lower(coalesce(number, '')) like ? escape '!'", [$like])
                ->orWhereRaw("lower(coalesce(notes, '')) like ? escape '!'", [$like])->orWhereRaw("lower(coalesce(done_when, '')) like ? escape '!'", [$like]));
        }
        app(Labels::class)->narrow($q, $userId, $f['label_id'] ?? null, 'task');
    }

    /** An open task is blocked by its blocker, by its own state "blocked", or by a task it waits on that is not finished. */
    private function whereBlocked(Builder $w): void
    {
        $w->where('personal_tasks.status', 'open')->where(fn ($b) => $b
            ->where(fn ($o) => $o->whereNotNull('personal_tasks.blocker')->whereNotIn('personal_tasks.blocker', ['', self::NO_BLOCKER]))
            // coalesce: a plain "= 'blocked'" on an empty state is unknown, and "not blocked" would then drop the row.
            ->orWhereRaw("coalesce(personal_tasks.state, '') = 'blocked'")
            ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('task_dependencies as d')->leftJoin('personal_tasks as n', 'n.id', '=', 'd.needs_id')
                ->whereColumn('d.task_id', 'personal_tasks.id')
                ->where(fn ($s) => $s->whereNull('n.id')->orWhere(fn ($o) => $o->whereNull('n.deleted_at')->where('n.status', 'open')))));
    }

    private function order(Builder $q, string $sort): void
    {
        match ($sort) {
            'number' => $q->orderByRaw('number is null, length(number), number'),
            'title' => $q->orderBy('title'),
            'due' => $q->orderByRaw('due_at is null, due_at')->orderBy('priority'),
            'changed' => $q->orderByDesc('personal_tasks.updated_at'),
            'section' => $q->orderByRaw('section is null, section')->orderByRaw('sort_order is null, sort_order'),
            'state' => $q->orderBy('status')->orderBy('state')->orderByRaw('sort_order is null, sort_order'),
            default => $q->orderByRaw('sort_order is null, sort_order')->orderByRaw('position is null, position')->orderBy('personal_tasks.created_at'),
        };
        // The id decides last, so a row is never on two pages.
        $q->orderBy('personal_tasks.id');
    }

    /** How many tasks of the list each value holds, and who has tasks. One grouped read, and one count. */
    private function facets(Builder $q, ?object $list): array
    {
        $out = ['section' => [], 'state' => [], 'kind' => [], 'blocker' => []];
        $rows = (clone $q)->groupBy('section', 'state', 'status', 'work_kind', 'blocker')
            ->selectRaw('section, state, status, work_kind, blocker, count(*) as n')->get();
        $total = 0;
        foreach ($rows as $r) {
            $total += (int) $r->n;
            foreach (['section' => $r->section, 'state' => self::stateOf($r, $list), 'kind' => $r->work_kind, 'blocker' => $r->blocker ?: self::NO_BLOCKER] as $k => $v) {
                if ($v !== null && $v !== '') {
                    $out[$k][$v] = ($out[$k][$v] ?? 0) + (int) $r->n;
                }
            }
        }
        foreach ($out as &$values) {
            arsort($values);
            $values = (object) $values;
        }
        unset($values);
        $given = (clone $q)->whereNotNull('assignee_kind')->distinct()->limit(200)->get(['assignee_kind', 'assignee_id', 'assignee_name']);
        $names = $this->names($given->pluck('assignee_id')->all());

        return $out + ['total' => $total, 'blocked' => (clone $q)->where(fn ($w) => $this->whereBlocked($w))->count(),
            'assignees' => $given->map(fn ($r) => $this->who($r->assignee_kind, $r->assignee_id, $r->assignee_name, $names))->values()->all()];
    }

    /** The state of a row, worked out so it never disagrees with its status. */
    public static function stateOf(object $row, ?object $list): string
    {
        $set = collect(self::statuses($list))->where('is', (string) $row->status);

        return (string) ($set->firstWhere('key', $row->state ?? null)['key'] ?? $set->first()['key'] ?? $row->status);
    }

    /**
     * Rows as a screen or a program reads them. The names and the tasks waited on are read once for all rows.
     *
     * @param  list<object>  $rows
     * @param  array<string, object>|null  $lists
     * @return list<array<string, mixed>>
     */
    public function shape(array $rows, ?array $lists = null): array
    {
        if ($rows === []) {
            return [];
        }
        $lists ??= DB::table('task_projects')->whereIn('id', array_values(array_unique(array_filter(array_column($rows, 'project_id')))))->get()->keyBy(fn ($l) => (string) $l->id)->all();
        $waits = $this->waits(array_map(fn ($r) => (string) $r->id, $rows));
        $names = $this->names(array_column($rows, 'assignee_id'));

        return array_map(function ($r) use ($lists, $waits, $names) {
            $list = $lists[(string) $r->project_id] ?? null;
            $on = $waits[(string) $r->id] ?? [];
            $state = self::stateOf($r, $list);
            $blocker = ($r->blocker ?? '') === self::NO_BLOCKER || ($r->blocker ?? '') === '' ? null : $r->blocker;
            $row = array_diff_key((array) $r, array_flip(['work', 'import_hash', 'position', 'assignee_kind', 'assignee_id', 'assignee_name', 'work_kind']));

            return ['state' => $state, 'blocker' => $blocker, 'kind' => $r->work_kind ?? null, 'list' => $list?->name, 'waits_on' => $on,
                'blocked' => $r->status === 'open' && ($blocker !== null || $state === 'blocked' || collect($on)->contains('open', true)),
                'assignee' => ($r->assignee_kind ?? null) !== null ? $this->who($r->assignee_kind, $r->assignee_id, $r->assignee_name, $names) : null] + $row;
        }, $rows);
    }

    /** Everything about one task: the row, its sources, what waits on it, its history, and whether the person may change it. */
    public function detail(User $user, object $task): array
    {
        $work = self::json($task->work ?? null);
        $needs = DB::table('task_dependencies as d')->join('personal_tasks as t', 't.id', '=', 'd.task_id')->where('d.needs_id', $task->id)
            ->whereNull('t.deleted_at')->orderByRaw('length(t.number), t.number')->limit(self::MAX_WAITS)->get(['t.id', 't.number', 't.title', 't.status']);

        return $this->shape([$task])[0] + ['sources' => $work['sources'] ?? [], 'evidence' => $work['evidence'] ?? [], 'more' => (object) ($work['extra'] ?? []),
            'needed_by' => $needs->map(fn ($n) => ['id' => (string) $n->id, 'number' => $n->number, 'title' => $n->title, 'open' => $n->status === 'open'])->all(),
            'can_change' => $this->mayChange($user, $task)] + ['history' => $this->history((string) $task->id)['data']];
    }

    /**
     * The history of a task, the newest line first.
     *
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function history(string $taskId, int $page = 1, int $per = self::HISTORY): array
    {
        $per = max(1, min(self::HISTORY, $per));
        $q = DB::table('task_history')->where('task_id', $taskId);
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('seq')->offset((max(1, $page) - 1) * $per)->limit($per)->get();
        $names = $this->names($rows->pluck('by_id')->all());

        return ['data' => $rows->map(fn ($h) => ['id' => (string) $h->id, 'date' => $h->on_date, 'at' => $h->created_at, 'note' => $h->note, 'imported' => (bool) $h->imported,
            'by' => $h->by_kind !== null ? $this->who($h->by_kind, $h->by_id, $h->by_name, $names) : null, 'changes' => self::json($h->changes)])->all(),
            'meta' => ['total' => $total, 'page' => max(1, $page), 'per_page' => $per]];
    }

    /**
     * The tasks each of these tasks waits on, in their order.
     *
     * @param  list<string>  $ids
     * @return array<string, list<array{id: ?string, number: ?string, title: ?string, open: bool}>>
     */
    private function waits(array $ids): array
    {
        $out = [];
        foreach (DB::table('task_dependencies as d')->leftJoin('personal_tasks as n', 'n.id', '=', 'd.needs_id')->whereIn('d.task_id', $ids)
            ->orderBy('d.task_id')->orderBy('d.place')->get(['d.task_id', 'd.needs_number', 'n.id', 'n.number', 'n.title', 'n.status', 'n.deleted_at']) as $d) {
            $out[(string) $d->task_id][] = ['id' => $d->id, 'number' => $d->number ?? $d->needs_number, 'title' => $d->title,
                'open' => $d->id === null || ($d->status === 'open' && $d->deleted_at === null)];
        }

        return $out;
    }

    /** @return array{kind: string, id: ?string, name: string, for: ?string} */
    private function who(string $kind, ?string $id, ?string $name, array $names): array
    {
        $person = $id !== null ? ($names[$id] ?? null) : null;
        if ($kind === 'agent') {
            return ['kind' => 'agent', 'id' => $id, 'name' => $name === TaskActor::ASSISTANT ? __('Assistant') : (string) $name, 'for' => $person];
        }

        return ['kind' => 'person', 'id' => $id, 'name' => $person ?? $name ?? __('A person who left'), 'for' => null];
    }

    /** @return array<string, string> the names of people, by id */
    public function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($v) => $v === null ? '' : (string) $v, $ids))));

        return $ids === [] ? [] : DB::table('users')->whereIn('id', $ids)->get(['id', 'name', 'display_name'])
            ->mapWithKeys(fn ($u) => [(string) $u->id => (string) ($u->display_name ?: $u->name)])->all();
    }

    /**
     * The people a task of this list can be given to: the people who see the list because of what
     * they are to its owner. Bounded.
     *
     * @return list<array{id: string, name: string}>
     */
    public function people(string $userId, ?object $list): array
    {
        $ids = [$userId];
        if (($list->household_id ?? null) !== null) {
            $ids = array_merge($ids, app(ChangeFeed::class)->householdMembers((string) $list->household_id));
        } elseif (($list->organization_id ?? null) !== null) {
            $ids = array_merge($ids, DB::table('org_memberships')->where('organization_id', $list->organization_id)->where('status', 'active')->whereNull('deleted_at')
                ->orderBy('user_id')->limit(200)->pluck('user_id')->map(fn ($v) => (string) $v)->all());
        }

        return collect($this->names($ids))->map(fn ($name, $id) => ['id' => (string) $id, 'name' => $name])->sortBy('name')->values()->all();
    }

    // ── Changing tasks ───────────────────────────────────────────────────────────────────────

    /** Adds a task. $d holds checked values (TasksApiController::rules). */
    public function create(User $user, array $d, TaskActor $by): object|string
    {
        $list = null;
        if (! empty($d['project_id'])) {
            $list = $this->list((string) $user->getKey(), (string) $d['project_id']);
            if ($list === null || ! $this->mayChangeList($user, $list)) {
                return __('Unknown project.');
            }
        }
        $id = (string) Str::uuid();
        $set = $this->values($user, $d, $list, null, $id);
        if (is_string($set)) {
            return $set;
        }
        $number = trim((string) ($d['number'] ?? ''));
        // Upper and lower case are one number, as find() and the import read it.
        if ($number !== '' && ($list === null || DB::table('personal_tasks')->where('project_id', $list->id)->whereRaw('lower(number) = ?', [mb_strtolower($number)])->exists())) {
            return $list === null ? __('A task needs a list to have a number.') : __('The list already has a task with that number.');
        }
        $waits = $set['depends_on'] ?? [];
        unset($set['depends_on']);
        DB::transaction(function () use ($id, $user, $list, $set, $number, $waits, $by, $d) {
            DB::table('personal_tasks')->insert(['id' => $id, 'user_id' => ($list->organization_id ?? null) !== null ? null : (string) $user->getKey(),
                'number' => $number !== '' ? $number : null, 'created_at' => now(), 'updated_at' => now()] + $set);
            if ($number !== '') {
                DB::table('task_dependencies')->where('project_id', $list->id)->whereNull('needs_id')->where('needs_number', $number)->update(['needs_id' => $id]);
            } elseif ($list !== null) {
                $this->number((string) $list->id, $id);
            }
            $this->saveWaits($id, $list?->id, $waits);
            $this->log($id, $list?->id, $by, [['f' => 'added']], $d['note'] ?? null);
        });
        $this->tell($user, $list, $id, 'added');

        return DB::table('personal_tasks')->where('id', $id)->first();
    }

    /** Changes a task and writes who changed what. $d holds checked values. A change that changes nothing writes nothing. */
    public function change(User $user, object $task, array $d, TaskActor $by): object|string
    {
        if (! $this->mayChange($user, $task)) {
            return __('You can see this task. You cannot change it.');
        }
        $listOf = fn ($id) => $id === null ? null : DB::table('task_projects')->where('id', $id)->first();
        $from = $listOf($task->project_id);
        $list = $from;
        if (array_key_exists('project_id', $d) && (string) $d['project_id'] !== (string) $task->project_id) {
            $list = $d['project_id'] ? $this->list((string) $user->getKey(), (string) $d['project_id']) : null;
            if ($d['project_id'] && ($list === null || ! $this->mayChangeList($user, $list))) {
                return __('Unknown project.');
            }
        }
        $problem = DB::transaction(function () use ($user, $task, $d, $list, $from, $by) {
            // The row is read again under its lock, so two changes at the same moment each write a true "from".
            $now = DB::table('personal_tasks')->where('id', $task->id)->whereNull('deleted_at')->lockForUpdate()->first();
            if ($now === null) {
                return __('That task was not found.');
            }
            $set = $this->values($user, $d, $list, $now, (string) $now->id);
            if (is_string($set)) {
                return $set;
            }
            $moved = array_key_exists('project_id', $set) && (string) $set['project_id'] !== (string) $now->project_id;
            if ($moved && DB::table('task_dependencies')->where('task_id', $now->id)->orWhere('needs_id', $now->id)->exists()) {
                return __('This task waits on a task of its list, or one waits on it. Take that link away first, then move the task.');
            }
            $changes = [];
            if (array_key_exists('depends_on', $set)) {
                $before = array_column($this->waits([(string) $now->id])[(string) $now->id] ?? [], 'number');
                $after = array_column($set['depends_on'], 'needs_number');
                if ($before !== $after) {
                    $this->saveWaits((string) $now->id, $list?->id, $set['depends_on']);
                    $changes[] = ['f' => 'depends_on', 'from' => implode(', ', array_filter($before)), 'to' => implode(', ', array_filter($after))];
                }
                unset($set['depends_on']);
            }
            $changes = array_merge($changes, $this->differences($now, $set, $list, $from));
            if (array_key_exists('due_at', $set) && ! in_array('due_at', array_column($changes, 'f'), true)) {
                unset($set['due_at']);
            }
            if ($moved) {
                // A task that goes to another list belongs to the owner of that list, and takes a number of that list.
                // A list of one person holds only tasks of that person: nobody else keeps a task in it, or reads its name.
                $set += ['number' => null, 'position' => null, 'import_hash' => null, 'user_id' => match (true) {
                    ($list->organization_id ?? null) !== null => null,
                    $list !== null && $list->household_id === null => (string) $list->user_id,
                    default => $now->user_id ?? (string) $user->getKey(),
                }];
            }
            $changed = array_filter($set, fn ($v, $k) => (string) ($now->{$k} ?? '') !== (string) ($v ?? ''), ARRAY_FILTER_USE_BOTH);
            if ($changed !== []) {
                DB::table('personal_tasks')->where('id', $now->id)->update($changed + ['updated_at' => now()]);
            } elseif ($changes !== [] || trim((string) ($d['note'] ?? '')) !== '') {
                DB::table('personal_tasks')->where('id', $now->id)->update(['updated_at' => now()]);
            }
            if ($moved) {
                DB::table('task_history')->where('task_id', $now->id)->update(['project_id' => $list?->id]);
                $list !== null ? $this->number((string) $list->id, (string) $now->id) : null;
            }
            $this->log((string) $now->id, $list?->id, $by, $changes, $d['note'] ?? null);

            return null;
        });
        if ($problem !== null) {
            return $problem;
        }
        $this->tell($user, $list, (string) $task->id, 'changed', [$task->user_id, ...app(ChangeFeed::class)->householdMembers($from?->household_id ?? null)]);

        return DB::table('personal_tasks')->where('id', $task->id)->first();
    }

    /** Removes a task. The row stays, marked as removed, so its number is never given again. */
    public function remove(User $user, object $task, TaskActor $by): ?string
    {
        if (! $this->mayChange($user, $task)) {
            return __('You can see this task. You cannot change it.');
        }
        DB::table('personal_tasks')->where('id', $task->id)->update(['deleted_at' => now(), 'updated_at' => now()]);
        $this->log((string) $task->id, $task->project_id, $by, [['f' => 'removed']], null);
        $list = $task->project_id !== null ? DB::table('task_projects')->where('id', $task->project_id)->first() : null;
        $this->tell($user, $list, (string) $task->id, 'removed', [$task->user_id]);

        return null;
    }

    /**
     * Writes one line of history. For a writer that changes a task without change(), for example a
     * spoken "finish it". Nothing is written when there is nothing to say.
     *
     * @param  list<array<string, mixed>>  $changes
     */
    public function log(string $taskId, ?string $listId, TaskActor $by, array $changes, ?string $note): void
    {
        $note = trim((string) $note);
        if (! self::ready() || ($changes === [] && $note === '')) {
            return;
        }
        DB::table('task_history')->insert(['id' => (string) Str::uuid(), 'task_id' => $taskId, 'project_id' => $listId,
            'seq' => (int) DB::table('task_history')->where('task_id', $taskId)->max('seq') + 1, 'on_date' => now()->format('Y-m-d'),
            'note' => $note !== '' ? mb_substr($note, 0, 5000) : null, 'by_kind' => $by->kind, 'by_id' => $by->userId, 'by_name' => $by->name,
            'changes' => $changes === [] ? null : json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'imported' => false, 'created_at' => now()]);
    }

    /**
     * The columns a change sets, from checked input, or a sentence. "state" and "status" are kept in step.
     *
     * @return array<string, mixed>|string
     */
    private function values(User $user, array $d, ?object $list, ?object $task, string $id): array|string
    {
        $set = array_intersect_key($d, array_flip(['title', 'priority', 'due_at', 'remind_at', 'repeat_rule', 'project_id', 'sort_order']));
        foreach (['notes', 'section', 'blocker', 'done_when'] as $k) {
            if (array_key_exists($k, $d)) {
                $set[$k] = trim((string) $d[$k]) !== '' ? $d[$k] : null;
            }
        }
        if (array_key_exists('kind', $d)) {
            $set['work_kind'] = trim((string) $d['kind']) !== '' ? $d['kind'] : null;
        }
        if (! isset($set['priority'])) {
            unset($set['priority']);
        }
        if (array_key_exists('project_id', $set)) {
            $set['project_id'] = $set['project_id'] ?: null;
        }

        $states = collect(self::statuses($list));
        if (($d['state'] ?? null) !== null) {
            $is = $states->firstWhere('key', $d['state'])['is'] ?? null;
            if ($is === null) {
                return __('This list has no status ":status". It has: :list.', ['status' => $d['state'], 'list' => ReaderLanguage::list($states->pluck('key'))]);
            }
            $set += ['state' => $d['state'], 'status' => $is];
        } elseif (($d['status'] ?? null) !== null) {
            $set['status'] = $d['status'];
            $set['state'] = $task !== null && $task->status === $d['status'] ? $task->state : ($states->firstWhere('is', $d['status'])['key'] ?? null);
        }
        if (isset($set['status']) && $set['status'] !== ($task->status ?? 'open')) {
            $set['completed_at'] = $set['status'] === 'done' ? now() : null;
        }

        if (array_key_exists('assignee', $d)) {
            $a = $d['assignee'];
            if ($a === null || $a === []) {
                $set += ['assignee_kind' => null, 'assignee_id' => null, 'assignee_name' => null];
            } elseif ($a['kind'] === 'agent') {
                if (trim((string) ($a['name'] ?? '')) === '') {
                    return __('Give the name of the agent.');
                }
                $set += ['assignee_kind' => 'agent', 'assignee_id' => (string) $user->getKey(), 'assignee_name' => mb_substr(trim((string) $a['name']), 0, 120)];
            } else {
                $person = strtolower((string) ($a['id'] ?? ''));
                $kept = $task !== null && $task->assignee_kind === 'person' && (string) $task->assignee_id === $person;
                if (! $kept && ! in_array($person, array_column($this->people((string) $user->getKey(), $list), 'id'), true)) {
                    return __('A task is given to a person who sees the list.');
                }
                $set += ['assignee_kind' => 'person', 'assignee_id' => $person, 'assignee_name' => null];
            }
        }
        if (array_key_exists('sources', $d)) {
            $work = json_decode((string) ($task->work ?? ''), false) ?: (object) [];
            $work->sources = array_values((array) $d['sources']);
            $set['work'] = json_encode($work, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (array_key_exists('depends_on', $d)) {
            $waits = $this->readWaits($user, array_values((array) $d['depends_on']), $list, $id);
            if (is_string($waits)) {
                return $waits;
            }
            $set['depends_on'] = $waits;
        }

        return $set;
    }

    /** @return list<array{needs_id: ?string, needs_number: ?string}>|string the tasks named by number or id, checked */
    private function readWaits(User $user, array $names, ?object $list, string $id): array|string
    {
        $out = [];
        foreach (array_values(array_unique(array_map(fn ($n) => trim((string) $n), $names))) as $name) {
            $task = $name === '' ? null : $this->find((string) $user->getKey(), $name, $list !== null ? (string) $list->id : null);
            // Both tasks stand in one list, so nobody reads the title of a task they do not see.
            if ($task === null || (string) $task->project_id !== (string) ($list?->id ?? '')) {
                return __('No task :number was found in this list.', ['number' => $name]);
            }
            if ((string) $task->id === $id || $this->reaches((string) $task->id, $id)) {
                return __('The two tasks would wait on each other: :number.', ['number' => $name]);
            }
            $out[] = ['needs_id' => (string) $task->id, 'needs_number' => $task->number];
        }

        return $out;
    }

    /** Does a task wait on another one, straight or through others? Each step reads one level. */
    private function reaches(string $from, string $to): bool
    {
        $seen = [$from => true];
        for ($level = [$from], $n = 0; $level !== [] && $n < 1000; $n++) {
            $next = DB::table('task_dependencies')->whereIn('task_id', $level)->whereNotNull('needs_id')->pluck('needs_id')->map(fn ($v) => (string) $v)->all();
            if (in_array($to, $next, true)) {
                return true;
            }
            $level = array_values(array_filter(array_unique($next), fn ($v) => ! isset($seen[$v])));
            $seen += array_fill_keys($level, true);
        }

        return false;
    }

    /** @param  list<array{needs_id: ?string, needs_number: ?string}>  $waits */
    private function saveWaits(string $taskId, ?string $listId, array $waits): void
    {
        DB::table('task_dependencies')->where('task_id', $taskId)->delete();
        if ($waits !== []) {
            DB::table('task_dependencies')->insert(array_map(fn ($w, $i) => $w + ['id' => (string) Str::uuid(), 'task_id' => $taskId, 'project_id' => $listId,
                'place' => $i, 'created_at' => now()], $waits, array_keys($waits)));
        }
    }

    /**
     * What a change does, in fields and values. A long text is named without its words.
     *
     * @return list<array<string, mixed>>
     */
    private function differences(object $now, array $set, ?object $list, ?object $from): array
    {
        $out = [];
        if (isset($set['status'])) {
            $was = self::stateOf($now, $from);
            $is = self::stateOf((object) ['state' => $set['state'], 'status' => $set['status']], $list);
            if ($was !== $is) {
                $out[] = ['f' => 'state', 'from' => $was, 'to' => $is];
            }
        }
        foreach (['title', 'section', 'work_kind', 'blocker', 'priority', 'sort_order'] as $k) {
            if (array_key_exists($k, $set) && (string) ($now->{$k} ?? '') !== (string) ($set[$k] ?? '')) {
                $out[] = ['f' => $k === 'work_kind' ? 'kind' : $k, 'from' => (string) ($now->{$k} ?? ''), 'to' => (string) ($set[$k] ?? '')];
            }
        }
        if (array_key_exists('due_at', $set)) {
            $day = fn ($v) => $v === null || $v === '' ? '' : \Illuminate\Support\Carbon::parse((string) $v)->utc()->format('Y-m-d H:i');
            if ($day($now->due_at) !== $day($set['due_at'])) {
                $out[] = ['f' => 'due_at', 'from' => substr($day($now->due_at), 0, 10), 'to' => substr($day($set['due_at']), 0, 10)];
            }
        }
        foreach (['notes', 'done_when', 'work'] as $k) {
            if (array_key_exists($k, $set) && (string) ($now->{$k} ?? '') !== (string) ($set[$k] ?? '')) {
                $out[] = ['f' => $k === 'work' ? 'sources' : $k];
            }
        }
        if (array_key_exists('assignee_kind', $set) && [$now->assignee_kind, $now->assignee_id, $now->assignee_name] != [$set['assignee_kind'], $set['assignee_id'], $set['assignee_name']]) {
            $names = $this->names([$now->assignee_id, $set['assignee_id']]);
            $name = fn ($kind, $id, $label) => $kind === null ? '' : $this->who($kind, $id, $label, $names)['name'];
            $out[] = ['f' => 'assignee', 'from' => $name($now->assignee_kind, $now->assignee_id, $now->assignee_name), 'to' => $name($set['assignee_kind'], $set['assignee_id'], $set['assignee_name'])];
        }
        if (array_key_exists('project_id', $set) && (string) $set['project_id'] !== (string) $now->project_id) {
            $out[] = ['f' => 'list', 'from' => (string) $from?->name, 'to' => (string) $list?->name];
        }

        return $out;
    }

    /** Tells the open screens of everybody who holds the task that it changed. Ids only. */
    private function tell(User $user, ?object $list, ?string $id, string $act, array $more = []): void
    {
        $feed = app(ChangeFeed::class);
        $feed->recordFor([(string) $user->getKey(), ...$more, ...$feed->householdMembers($list?->household_id ?? null)], 'task', $id, $act);
    }

    /** A stored JSON column as an array. */
    public static function json(mixed $value): array
    {
        return is_array($value) ? $value : (array) (json_decode((string) $value, true) ?: []);
    }
}
