<?php

namespace App\Services\Tasks;

use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\Locked\LockedAnswers;
use App\Services\Assistant\Voice\CommandWords;
use App\Support\CodeWords;
use App\Support\ReaderLanguage;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-1109: the tasks of a list of work by voice and by the assistant.
 *
 *   "What is blocked?"  "Which tasks are blocked in Garden?"  "Which tasks are given to me?"
 *   "Status of task W-12"  "Set task W-12 to done"  "Give task W-12 to Ann"  "Note on task W-12: the part came"
 *   "Task W-12 waits on W-11"
 *
 * The words stand in the catalogue c_spoken (lists wl_*). A task is named by its number, so words
 * that hold no number of a list the person sees are not taken: null, and the other commands hear them.
 *
 * WHAT THE ASSISTANT MAY USE. The person's own lists as the store "tasks" allows, the lists of a
 * household as "household_calendar" allows, and the lists of an organization as
 * "organization_records" allows. A change also needs the right of the person (TaskBook). A locked
 * task or list is never read, named or counted. The history of a change names the assistant.
 */
class SpokenWorkList
{
    public const READ = 'tsk_list';

    public const CHANGE = 'tsk_change';

    /** How many tasks one answer names. */
    private const NAMED = 6;

    public function __construct(private readonly TaskBook $book, private readonly AssistantAccess $access) {}

    /** What to say back, or null when the words are about no task of a list. $t is lower case with no punctuation. */
    public function handle(string $uid, string $t, string $surface = 'voice', bool $changeChecked = false): ?string
    {
        if (! TaskBook::ready()) {
            return null;
        }
        $lex = CommandWords::current();
        $change = $this->changeWords($lex, $t);
        if ($change !== null) {
            // A number alone is a task only when the word "task" was said: "set 2 to 50" is about something else.
            $task = ctype_digit(self::bare($change[0])) && ! $lex->holds('task_words', $t) ? null : $this->task($uid, $change[0], true);

            return $task === null ? null : ($this->refused($uid, self::CHANGE, $surface, $changeChecked) ?? $this->change($uid, $task, $change[1]));
        }
        if (($m = $lex->match('wl_show', $t)) !== null) {
            $task = $this->task($uid, $m['name'], false);

            return $task === null ? null : ($this->refused($uid, self::READ, $surface) ?? (is_string($task) ? $task : $this->one($uid, $task)));
        }
        foreach (['wl_blocked' => 'blocked', 'wl_mine' => 'mine', 'wl_open' => 'open'] as $words => $show) {
            if (($m = $lex->match($words, $t)) === null) {
                continue;
            }
            $list = isset($m['name']) ? $this->listNamed($uid, $m['name']) : null;
            if (isset($m['name']) && $list === null) {
                return null;
            }

            return $this->refused($uid, self::READ, $surface) ?? $this->many($uid, $show, $list);
        }

        return null;
    }

    /**
     * The assistant tools tsk_list and tsk_change. A brain gives named values. The router gives the words.
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    public function tool(string $uid, string $tool, array $args): array
    {
        $say = fn (?string $text) => ['text' => $text ?? __('Say the number of the task. For example: status of task 12.'), 'data' => ['href' => '/workspace/tasks/lists']];
        if (! TaskBook::ready()) {
            return $say(__('This box needs its database update first.'));
        }
        $value = fn (string $k) => is_scalar($args[$k] ?? null) && trim((string) $args[$k]) !== '' ? trim((string) $args[$k]) : null;
        if ($value('text') !== null) {
            // Words that change a task run only when the call is the change tool, or the person allows that tool too:
            // a call of the read tool never writes on the permission to read.
            return $say($this->handle($uid, CommandWords::norm((string) $value('text')), 'assistant', $tool === self::CHANGE));
        }
        $list = $value('list') !== null ? $this->listNamed($uid, CommandWords::norm((string) $value('list'))) : null;
        if ($value('list') !== null && $list === null) {
            return $say(__('I found no list like :name.', ['name' => $value('list')]));
        }
        $task = $value('task') !== null ? $this->task($uid, CommandWords::norm((string) $value('task')), $tool === self::CHANGE) ?? __('I found no task with the number :number.', ['number' => $value('task')]) : null;
        if (is_string($task)) {
            return $say($task);
        }
        if ($tool === self::READ) {
            return $say($task !== null ? $this->one($uid, $task) : $this->many($uid, in_array($value('show'), ['blocked', 'mine', 'open'], true) ? $value('show') : 'open', $list));
        }
        $d = array_filter(['state' => $value('status'), 'give' => $value('give_to'), 'note' => $value('note'), 'blocker' => $value('blocker'), 'section' => $value('section'),
            'title' => $value('title'), 'waits' => $value('waits_on')], fn ($v) => $v !== null);
        if ($task === null) {
            return $say($list !== null && isset($d['title']) ? $this->add($uid, $list, $d) : null);
        }

        return $say($d === [] ? __('Say what to change on task :number.', ['number' => $task->number]) : $this->change($uid, $task, $d));
    }

    // ── The words ────────────────────────────────────────────────────────────────────────────

    /** @return array{0: string, 1: array<string, string>}|null the words of the task, and what to change on it */
    private function changeWords(CommandWords $lex, string $t): ?array
    {
        foreach (['wl_note' => 'note', 'wl_wait' => 'waits', 'wl_give' => 'give', 'wl_set' => 'state'] as $list => $what) {
            foreach ($lex->matches($list, $t) as $m) {
                if (self::hasDigit($m['name'] ?? '') && ($m['value'] ?? '') !== '') {
                    return [$m['name'], [$what => $m['value']]];
                }
            }
        }
        $m = $lex->match('wl_done', $t);

        return $m !== null && self::hasDigit($m['name']) ? [$m['name'], ['state' => 'done']] : null;
    }

    private static function hasDigit(string $words): bool
    {
        return preg_match('/\p{N}/u', $words) === 1;
    }

    /** Letters and digits only, in lower case: "w 12", "W-12" and "w12" are the same number. */
    private static function bare(string $s): string
    {
        return (string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', mb_strtolower($s));
    }

    /** The one task the words name by its number, a sentence when more than one has it, or null. Only lists the assistant may use now. */
    private function task(string $uid, string $words, bool $write): object|string|null
    {
        $said = self::bare($words);
        if (! self::hasDigit($said)) {
            return null;
        }
        $lists = array_filter($this->lists($uid, $write), fn ($l) => ($l->number_prefix ?? null) !== null);
        if ($lists === []) {
            return null;
        }
        $rows = $this->tasks($uid, $lists)->where(function ($w) use ($lists, $said, $words) {
            foreach ($lists as $id => $l) {
                $start = self::bare((string) $l->number_prefix);
                $digits = $start !== '' && str_starts_with($said, $start) ? substr($said, strlen($start)) : $said;
                $forms = [mb_strtolower(trim($words))];
                if (preg_match('/^\d{1,9}$/', $digits)) {
                    $forms[] = mb_strtolower($l->number_prefix.str_pad(ltrim($digits, '0') ?: '0', (int) $l->number_digits, '0', STR_PAD_LEFT));
                }
                $w->orWhere(fn ($o) => $o->where('project_id', $id)->whereIn(DB::raw('lower(number)'), $forms));
            }
        })->limit(5)->get();
        if ($rows->count() > 1) {
            return __('More than one list has that number: :list. Say the whole number.', ['list' => $rows->map(fn ($r) => $r->number.', '.$lists[(string) $r->project_id]->name)->implode('; ')]);
        }

        return $rows->first();
    }

    private function listNamed(string $uid, string $words): ?object
    {
        $words = trim($words);
        $names = array_map(fn ($l) => CommandWords::norm((string) $l->name), $this->lists($uid, false));
        $id = array_search($words, $names, true) ?: collect($names)->search(fn ($n) => $n !== '' && $words !== '' && (str_contains(" $n ", " $words ") || str_contains(" $words ", " $n ")));

        return $id !== false ? $this->lists($uid, false)[$id] : null;
    }

    /**
     * The lists the assistant may use for the person now, by id.
     *
     * @return array<string, object>
     */
    private function lists(string $uid, bool $write): array
    {
        if (! $this->access->decideStore($uid, 'tasks', $write ? 'write' : 'read')['allowed']) {
            return [];
        }
        $homes = $this->access->households($uid, 'household_calendar', $write);
        $shared = $write || $homes === [] ? [] : app(\App\Services\Sharing\Audience::class)->readable($uid, 'task_list', $homes);
        $user = $write ? User::query()->find($uid) : null;
        $locked = DB::table('task_projects')->select('id');
        app(LockedAnswers::class)->filter($locked, $uid, 'task_list');
        $open = $locked->pluck('id')->map(fn ($v) => (string) $v)->flip();

        return array_filter($this->book->lists($uid), fn ($l) => isset($open[(string) $l->id]) && match (true) {
            ($l->organization_id ?? null) !== null => $this->access->decideStore($uid, 'organization_records', 'read', (string) $l->organization_id)['allowed']
                && (! $write || $this->book->mayChangeList($user, $l)),
            $l->household_id !== null => in_array((string) $l->household_id, $homes, true),
            default => (string) $l->user_id === $uid || in_array((string) $l->id, $shared, true),
        });
    }

    /** @param  array<string, object>  $lists */
    private function tasks(string $uid, array $lists): Builder
    {
        return $this->narrow($uid, $lists)(DB::table('personal_tasks')->whereNull('personal_tasks.deleted_at'));
    }

    /** @param  array<string, object>  $lists */
    private function narrow(string $uid, array $lists, bool $loose = false): \Closure
    {
        return function (Builder $q) use ($uid, $lists, $loose) {
            $q->where(fn ($w) => $w->whereIn('project_id', array_keys($lists))
                ->when($loose, fn ($o) => $o->orWhere(fn ($n) => $n->whereNull('project_id')->where('personal_tasks.user_id', $uid))));
            app(LockedAnswers::class)->filter($q, $uid, 'task', 'personal_tasks.id');

            return $q;
        };
    }

    // ── The answers ──────────────────────────────────────────────────────────────────────────

    private function one(string $uid, object $task): string
    {
        $row = $this->book->shape([$task])[0];
        $last = $this->book->history((string) $task->id, 1, 1)['data'][0] ?? null;
        $on = array_filter($row['waits_on'], fn ($w) => $w['open']);
        Cache::put('jarvis:task:'.$uid, (string) $task->id, 1800);

        return implode(' ', array_filter([
            $row['number'].': '.rtrim((string) $row['title'], '.!? ').'.',
            __('Status: :status.', ['status' => $this->stateName((string) $row['state'], (string) $row['project_id'])]),
            $row['blocker'] !== null ? __('Blocked by: :blocker.', ['blocker' => CodeWords::of((string) $row['blocker'])]) : null,
            $on !== [] ? __('It waits on: :list.', ['list' => ReaderLanguage::list(array_map(fn ($w) => $w['number'] ?? $w['title'], $on))]) : null,
            $row['assignee'] !== null ? __('Given to :name.', ['name' => $row['assignee']['name']]) : null,
            $last !== null && $last['by'] !== null ? __('Last change: :day, by :name.', ['day' => (string) $last['date'], 'name' => $last['by']['name']]) : null,
        ]));
    }

    private function many(string $uid, string $show, ?object $list): string
    {
        $lists = $list !== null ? [(string) $list->id => $list] : $this->lists($uid, false);
        $f = ['status' => 'open', 'per_page' => self::NAMED] + ($list !== null ? ['project_id' => (string) $list->id] : [])
            + match ($show) {
                'blocked' => ['blocked' => '1'], 'mine' => ['assignee' => 'me'], default => [],
            };
        $found = $this->book->search($uid, $f, $this->narrow($uid, $lists, $list === null));
        $n = $found['meta']['total'];
        $in = $list !== null ? ' '.__('List: :name.', ['name' => $list->name]) : '';
        if ($n === 0) {
            return ['blocked' => __('Nothing is blocked.'), 'mine' => __('No open task is given to you.'), 'open' => __('No task is open.')][$show].$in;
        }
        $head = match ($show) {
            'blocked' => trans_choice('{1} :count task is blocked.|[2,*] :count tasks are blocked.', $n, ['count' => $n]),
            'mine' => trans_choice('{1} :count open task is given to you.|[2,*] :count open tasks are given to you.', $n, ['count' => $n]),
            default => trans_choice('{1} :count task is open.|[2,*] :count tasks are open.', $n, ['count' => $n]),
        };
        $said = implode(' ', array_map(fn ($r) => ($r['number'] !== null ? $r['number'].': ' : '').rtrim((string) $r['title'], '.!? ').'.', $found['data']));

        return $head.$in.' '.$said.($n > count($found['data']) ? ' '.__('And :count more.', ['count' => $n - count($found['data'])]) : '');
    }

    /** @param  array<string, string>  $d  state, give, note, blocker, section, title, waits: in words */
    private function change(string $uid, object|string $task, array $d): string
    {
        if (is_string($task)) {
            return $task;
        }
        $list = DB::table('task_projects')->where('id', $task->project_id)->first();
        $set = $this->values($uid, $list, $d, $task);
        if (is_string($set)) {
            return $set;
        }
        $done = $this->book->change(User::query()->findOrFail($uid), $task, $set, TaskActor::assistant($uid));
        if (is_string($done)) {
            return $done;
        }
        Cache::put('jarvis:task:'.$uid, (string) $task->id, 1800);

        return __('Changed.').' '.$this->one($uid, $done);
    }

    private function add(string $uid, object $list, array $d): string
    {
        if (! isset($this->lists($uid, true)[(string) $list->id])) {
            return __('You can see this list. You cannot change it.');
        }
        $set = $this->values($uid, $list, $d, null);
        $made = is_string($set) ? $set : $this->book->create(User::query()->findOrFail($uid), $set + ['project_id' => (string) $list->id], TaskActor::assistant($uid));

        return is_string($made) ? $made : __('Added the task: :title.', ['title' => trim($made->number.' '.$made->title)]);
    }

    /** What the words mean for this list, as the values TaskBook takes, or a sentence. */
    private function values(string $uid, object $list, array $d, ?object $task): array|string
    {
        $set = [];
        foreach (['note' => 5000, 'title' => 240, 'section' => 80] as $k => $max) {
            if (isset($d[$k])) {
                $set[$k] = Str::limit($k === 'note' ? Str::ucfirst($d[$k]) : $d[$k], $max, '');
            }
        }
        if (isset($d['section'])) {
            $sections = TaskBook::json($list->sections ?? null);
            $hit = collect($sections)->first(fn ($s) => in_array(CommandWords::norm($d['section']), [CommandWords::norm((string) $s['id']), CommandWords::norm((string) ($s['name'] ?? ''))], true));
            if ($sections !== [] && $hit === null) {
                return __('This list has no section :name.', ['name' => $d['section']]);
            }
            $set['section'] = $hit !== null ? (string) $hit['id'] : $set['section'];
        }
        if (isset($d['blocker'])) {
            $set['blocker'] = mb_strtolower($d['blocker']) === TaskBook::NO_BLOCKER ? null : Str::limit($d['blocker'], 60, '');
        }
        if (isset($d['state'])) {
            $state = $this->state($list, $d['state']);
            if ($state === null) {
                return __('This list has no status ":status". It has: :list.', ['status' => $d['state'],
                    'list' => ReaderLanguage::list(array_map(fn ($s) => $this->stateName($s['key'], null, $s['name']), TaskBook::statuses($list)))]);
            }
            $set['state'] = $state;
        }
        if (isset($d['give'])) {
            $name = CommandWords::norm($d['give']);
            $lex = CommandWords::current();
            $people = collect($this->book->people($uid, $list));
            $hits = $lex->is('wl_me', $name) ? $people->where('id', $uid) : $people->filter(fn ($p) => \App\Services\Flows\Spoken\SpokenScript::holds(CommandWords::norm($p['name']), $name));
            if ($lex->is('wl_nobody', $name)) {
                $set['assignee'] = null;
            } elseif ($hits->count() !== 1) {
                return $hits->isEmpty() ? __('No person of this list has the name :name.', ['name' => $d['give']])
                    : __('I found more than one: :list. Say more of the name.', ['list' => $hits->pluck('name')->pipe(ReaderLanguage::list(...))]);
            } else {
                $set['assignee'] = ['kind' => 'person', 'id' => $hits->first()['id']];
            }
        }
        if (isset($d['waits'])) {
            $on = $this->task($uid, CommandWords::norm($d['waits']), false);
            if (! is_object($on)) {
                return $on ?? __('I found no task with the number :number.', ['number' => $d['waits']]);
            }
            $now = $task === null ? [] : array_column($this->book->shape([$task])[0]['waits_on'], 'id');
            $set['depends_on'] = array_values(array_unique([...array_filter($now), (string) $on->id]));
        }

        return $set;
    }

    /** The status key the words mean in this list: its key, the name a person gave it, or a common word for it. */
    private function state(object $list, string $words): ?string
    {
        $words = CommandWords::norm(strtr($words, '_', ' '));
        $all = TaskBook::statuses($list);
        foreach ($all as $s) {
            if (in_array($words, [CommandWords::norm(CodeWords::of($s['key'])), CommandWords::norm($this->stateName($s['key'], null, $s['name']))], true)) {
                return $s['key'];
            }
        }
        $key = CommandWords::current()->value('wl_states', $words);
        $keys = array_column($all, 'key');

        // "Done" is always known: the first status of the list that means finished.
        return $key === null ? null : (in_array($key, $keys, true) ? $key : ($key === 'done' ? collect($all)->firstWhere('is', 'done')['key'] ?? null : null));
    }

    private function stateName(string $key, ?string $listId, ?string $name = null): string
    {
        $name ??= $listId === null ? null : collect(TaskBook::statuses(DB::table('task_projects')->where('id', $listId)->first()))->firstWhere('key', $key)['name'] ?? null;

        return $name ?? ['open' => __('Open'), 'doing' => __('In progress'), 'blocked' => __('Blocked'), 'awaiting_go' => __('Waits for a go'), 'deferred' => __('Put off'),
            'done' => __('Done'), 'moot' => __('Not needed')][$key] ?? CodeWords::of($key, true);
    }

    private function refused(string $uid, string $tool, string $surface, bool $checked = false): ?string
    {
        // A brain's call has passed the check of the tool it called (AssistantService). The spoken path asks here,
        // and so does a change that came in through the call of the read tool.
        $asked = $surface !== 'voice' && ($tool === self::READ || $checked);

        return $asked || $this->access->call($uid, $tool, $surface)['allowed'] ? null : __('The assistant may not use your tasks. You can change that under This box.');
    }
}
