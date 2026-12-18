<?php

namespace App\Services\Assistant;

use App\Services\Household\Households;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Spoken task commands that need no model: add a task, finish one, hear what is due, and move one
 * to another day. Every command acts on the speaker's own tasks and on the lists a household
 * shares with them. The person's own choice for the tasks tool is checked first.
 */
class SpokenTasks
{
    private const DAYS = 'today|tomorrow|next week|monday|tuesday|wednesday|thursday|friday|saturday|sunday';

    /** How many titles one answer reads out. */
    private const READ = 8;

    public function __construct(private readonly AssistantAccess $access, private readonly Households $households) {}

    /** What to say back, or null when the words are not a task command. $t is lower case with no punctuation. */
    public function handle(string $uid, string $t, string $tz): ?string
    {
        if (preg_match('/^(?:add|create|make|new) (?:a |another )?(?:new )?(?:task|to do|todo)(?: to| called| named)? (.+)$/', $t, $m)
            || preg_match('/^add (.+) to (?:my |the )?(?:tasks|task list|to do list|todo list|list|shopping list)$/', $t, $m)) {
            return $this->refused($uid) ?? $this->add($uid, $m[1], $tz);
        }
        if (preg_match('/^(?:move|push|put off|postpone|reschedule) (?:the |my )?(?:task )?(.+?) (?:to|until|till|for) ('.self::DAYS.')$/', $t, $m)) {
            return $this->move($uid, $m[1], $m[2], $tz, self::named($t));
        }
        if (preg_match('/^(?:mark|check off|tick off|complete|finish) (?:the |my )?(?:task )?(.+?) (?:as |is )?(?:done|complete|completed|finished)$/', $t, $m)
            || preg_match('/^(?:complete|finish|check off|tick off) (?:the |my )?(?:task )?(.+)$/', $t, $m)
            || preg_match('/^i (?:finished|completed) (?:the |my )?(?:task )?(.+)$/', $t, $m)) {
            return $this->complete($uid, $m[1], self::named($t));
        }
        if (preg_match('/^(?:what is|whats|what s|what tasks are|which tasks are|what are my tasks) due(?: (today|tomorrow|this week))?$/', $t, $m)
            || preg_match('/^what do i (?:need|have) to do(?: (today|tomorrow|this week))?$/', $t, $m)) {
            return $this->refused($uid) ?? $this->due($uid, $m[1] ?? 'today', $tz);
        }
        if (preg_match('/^(?:what are|read|read me|list|tell me) my (?:open )?(?:tasks|to dos|todos|to do list)$/', $t)) {
            return $this->refused($uid) ?? $this->due($uid, 'all', $tz);
        }

        return null;
    }

    /**
     * The open tasks due in a span, as words to say. The span is today, tomorrow, this week or all.
     * Today also names the tasks that are already late.
     */
    public function due(string $uid, string $span, string $tz): string
    {
        $span = in_array($span, ['today', 'tomorrow', 'this week', 'all'], true) ? $span : 'today';
        $now = now($tz);
        $from = $span === 'tomorrow' ? $now->copy()->addDay()->startOfDay() : null;
        $to = match ($span) {
            'today' => $now->copy()->endOfDay(),
            'tomorrow' => $now->copy()->addDay()->endOfDay(),
            'this week' => $now->copy()->endOfWeek(),
            default => null,
        };
        $q = $this->mine($uid, false)->where('status', 'open')
            ->when($span !== 'all', fn ($w) => $w->whereNotNull('due_at'))
            ->when($from, fn ($w) => $w->where('due_at', '>=', $from->copy()->utc()->format('Y-m-d H:i:s')))
            ->when($to, fn ($w) => $w->where('due_at', '<=', $to->copy()->utc()->format('Y-m-d H:i:s')));
        $count = (clone $q)->count();
        if ($count === 0) {
            return ['today' => 'Nothing is due today.', 'tomorrow' => 'Nothing is due tomorrow.', 'this week' => 'Nothing is due this week.', 'all' => 'You have no open tasks.'][$span];
        }
        $rows = $q->orderByRaw('due_at is null')->orderBy('due_at')->orderBy('priority')->limit(self::READ)->get(['id', 'title', 'due_at']);
        if ($count === 1) {
            // One task was named, so "finish it" and "move it to tomorrow" mean this one.
            $this->remember($uid, (string) $rows[0]->id);
        }
        $said = $rows->map(function ($r) {
            $late = $r->due_at && Carbon::parse((string) $r->due_at, 'UTC')->lt(now());

            return rtrim((string) $r->title, '.!? ').($late ? ', which is late' : '').'.';
        })->implode(' ');
        $head = 'You have '.$count.' '.($span === 'all' ? 'open ' : '').Str::plural('task', $count).($span === 'all' ? '' : ' due '.$span).'.';

        return $head.' '.$said.($count > $rows->count() ? ' And '.($count - $rows->count()).' more.' : '');
    }

    /** Adds one task for the speaker. A day said at the end becomes the due day. Returns the words to say. */
    public function add(string $uid, string $words, string $tz): string
    {
        $due = null;
        $day = null;
        if (preg_match('/^(.+?) (?:due |for |by |on )?('.self::DAYS.')$/', $words, $m)) {
            [$words, $day] = [$m[1], $m[2]];
            $due = $this->day($day, $tz);
        }
        $title = Str::limit(ucfirst(trim($words)), 240, '');
        if ($title === '') {
            return 'Tell me what the task is.';
        }
        $id = (string) Str::uuid();
        DB::table('personal_tasks')->insert([
            'id' => $id, 'user_id' => $uid, 'title' => $title, 'status' => 'open', 'priority' => 3,
            'due_at' => $due, 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(\App\Services\Personal\ChangeFeed::class)->record($uid, 'task', $id, 'added');
        $this->remember($uid, $id);
        // Lane wi-voice-state-card: the screen shows a card of the new task, with Open and Undo.
        app(TurnResult::class)->made('task', $id, $title, 'Tasks');

        return 'Added the task: '.$title.($day ? ', due '.$this->dayWords($day) : '').'.';
    }

    /** Null when the words name no task of the speaker and the word "task" was not said. The words then go on to the other commands. */
    private function complete(string $uid, string $name, bool $named): ?string
    {
        $task = $this->pick($uid, $name, $named);
        if ($task === null) {
            return null;
        }
        if (($no = $this->refused($uid)) !== null) {
            return $no;
        }
        if (is_string($task)) {
            return $task;
        }
        DB::table('personal_tasks')->where('id', $task->id)->update(['status' => 'done', 'completed_at' => now(), 'updated_at' => now()]);
        app(\App\Services\Personal\ChangeFeed::class)->recordFor([$uid, $task->user_id ?? null], 'task', (string) $task->id, 'changed');
        $this->remember($uid, (string) $task->id);

        return 'Done: '.rtrim((string) $task->title, '.!? ').'.';
    }

    /** Null when the words name no task of the speaker and the word "task" was not said, so "move the meeting to Friday" goes on to the assistant. */
    private function move(string $uid, string $name, string $day, string $tz, bool $named): ?string
    {
        $task = $this->pick($uid, $name, $named);
        if ($task === null) {
            return null;
        }
        if (($no = $this->refused($uid)) !== null) {
            return $no;
        }
        if (is_string($task)) {
            return $task;
        }
        DB::table('personal_tasks')->where('id', $task->id)->update(['due_at' => $this->day($day, $tz), 'updated_at' => now()]);
        app(\App\Services\Personal\ChangeFeed::class)->recordFor([$uid, $task->user_id ?? null], 'task', (string) $task->id, 'changed');
        $this->remember($uid, (string) $task->id);

        return 'Moved '.rtrim((string) $task->title, '.!? ').' to '.$this->dayWords($day).'.';
    }

    /**
     * The one open task the spoken name means, or a sentence to say when there is none or more than one.
     * "It" means the task named last. Only tasks the speaker may change are looked at.
     * When nothing matches and the word "task" was not said, the answer is null: the words were not about a task.
     */
    private function pick(string $uid, string $name, bool $named): object|string|null
    {
        $name = trim($name);
        if (in_array($name, ['it', 'that', 'this', 'that one', 'this one', 'that task', 'this task'], true)) {
            $id = Cache::get('jarvis:task:'.$uid);
            $task = $id ? $this->mine($uid, true)->where('id', $id)->where('status', 'open')->first(['id', 'title']) : null;

            return $task ?? 'Say the name of the task.';
        }
        // A person's open tasks are few. The titles are compared as spoken words, so marks in a title do not matter.
        $open = $this->mine($uid, true)->where('status', 'open')->orderBy('title')->limit(300)->get(['id', 'title']);
        $hits = $open->filter(fn ($r) => str_contains(self::words((string) $r->title), $name))->values();
        if ($hits->isEmpty()) {
            return $named ? 'I found no open task like '.$name.'.' : null;
        }
        $exact = $hits->filter(fn ($r) => self::words((string) $r->title) === $name)->values();
        if ($hits->count() > 1 && $exact->count() !== 1) {
            return 'I found more than one: '.$hits->take(4)->pluck('title')->implode(', ').'. Say more of the name.';
        }

        return $exact->count() === 1 ? $exact[0] : $hits[0];
    }

    /** The speaker's own tasks and the tasks on lists shared with them. A guest of a household cannot change a shared list. */
    private function mine(string $uid, bool $writable): \Illuminate\Database\Query\Builder
    {
        // The shared lists come only from the households the permission check names for the person now.
        $in = $this->access->households($uid, 'household_calendar', $writable);
        $shared = $in === [] ? [] : DB::table('task_projects')->whereIn('household_id', $in)->pluck('id')->map(fn ($v) => (string) $v)->all();
        // Lane audience-rings: for a read, the audience class (W-0504) says which lists those households let the person see.
        // A change still takes only the lists a household owns: a ring gives sight and never the right to change.
        if (! $writable && $in !== []) {
            $shared = app(\App\Services\Sharing\Audience::class)->readable($uid, 'task_list', $in);
        }

        return DB::table('personal_tasks')->where(fn ($w) => $w->where('user_id', $uid)->orWhereIn('project_id', $shared))->whereNull('deleted_at')
            // Lane locked-assistant (W-0608): a spoken answer in a room never reads, names or counts a locked task or a task of a locked list.
            ->tap(fn ($q) => app(\App\Services\Assistant\Locked\LockedAnswers::class)->filter($q, $uid, 'task'))->tap(fn ($q) => app(\App\Services\Assistant\Locked\LockedAnswers::class)->filter($q, $uid, 'task_list', 'project_id'));
    }

    /** Five in the afternoon of the named day in the speaker's time zone, stored in UTC. The tasks page uses the same hour. */
    private function day(string $word, string $tz): string
    {
        $d = now($tz);
        if ($word === 'tomorrow') {
            $d = $d->copy()->addDay();
        } elseif ($word === 'next week') {
            $d = $d->copy()->addWeek();
        } elseif ($word !== 'today') {
            $d = $d->copy()->addDay();
            for ($i = 0; $i < 7 && strtolower($d->format('l')) !== $word; $i++) {
                $d = $d->copy()->addDay();
            }
        }

        return $d->copy()->setTime(17, 0)->utc()->format('Y-m-d H:i:s');
    }

    private function dayWords(string $word): string
    {
        return in_array($word, ['today', 'tomorrow', 'next week'], true) ? $word : ucfirst($word);
    }

    private function remember(string $uid, string $taskId): void
    {
        Cache::put('jarvis:task:'.$uid, $taskId, 1800);
    }

    /** True when the word "task" was said, so the words are about a task even when no title matches. */
    private static function named(string $t): bool
    {
        return (bool) preg_match('/(^| )tasks?( |$)/', $t);
    }

    private function refused(string $uid): ?string
    {
        // The one permission check decides and records a refusal. The sentence names the tasks, so it stays here.
        return $this->access->call($uid, 'tasks', 'voice')['allowed'] ? null : 'The assistant may not use your tasks. You can change that under My node.';
    }

    /** Lower case words with no punctuation, the same shape the voice loop gives a command. */
    public static function words(string $s): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', strtolower(str_replace("'", '', $s)))));
    }
}
