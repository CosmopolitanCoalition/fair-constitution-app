<?php

namespace App\Services\Assistant;

use App\Models\User;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Household\Households;
use App\Services\Tasks\SpokenWorkList;
use App\Services\Tasks\TaskActor;
use App\Services\Tasks\TaskBook;
use App\Support\ReaderLanguage;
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
    /** How many titles one answer reads out. */
    private const READ = 8;

    public function __construct(private readonly AssistantAccess $access, private readonly Households $households) {}

    /** What to say back, or null when the words are not a task command. $t is lower case with no punctuation. */
    public function handle(string $uid, string $t, string $tz): ?string
    {
        // W-1109: words that name a task of a list by its number ("set task W-12 to done") are read first.
        if (($said = app(SpokenWorkList::class)->handle($uid, self::words($t))) !== null) {
            return $said;
        }
        if (($title = self::addTitle($t)) !== null) {
            return $this->refused($uid) ?? $this->add($uid, $title, $tz);
        }
        $lex = CommandWords::current();
        if (($m = $lex->match('task_move', $t, ['day' => 'task_days'])) !== null) {
            return $this->move($uid, $m['name'], (string) $lex->value('task_days', $m['day']), $tz, self::named($t));
        }
        if (($m = $lex->match('task_complete', $t)) !== null) {
            return $this->complete($uid, $m['name'], self::named($t));
        }
        if (($m = $lex->match('task_due', $t, ['span' => 'task_spans'])) !== null) {
            return $this->refused($uid) ?? $this->due($uid, $lex->value('task_spans', $m['span'] ?? '') ?? 'today', $tz);
        }
        if ($lex->match('task_read_list', $t, ['list' => 'task_list_names']) !== null) {
            return $this->refused($uid) ?? $this->due($uid, 'all', $tz);
        }

        return null;
    }

    /**
     * Lane wl-assistant-faults: the title of a task the words ask to add, or null when the words do not ask to add one.
     * The one owner of the add grammar: the spoken turn, the typed turn (both through VoiceCommands) and the phrase
     * router of AssistantService read it here. The words are read as the voice loop gives them: lower case, no punctuation.
     *  - "add a task buy milk", "make a task called buy milk"
     *  - "add milk to my list", "add eggs to my shopping list", "put milk on my list"
     *  - "put a task on my list that says buy milk", "add a task to my list called buy milk"
     *  - "remind me to buy milk"
     *  - "i need to buy milk add it to my tasks"
     * These are the entries of the list task_add. {list} is a name of the task list (task_list_names).
     * A closing request to be told ("and tell me when it is done") is not part of the title.
     */
    public static function addTitle(string $t): ?string
    {
        $t = self::words($t);
        $lex = CommandWords::current();
        $t = $lex->withoutTail('task_tail', $lex->withoutLead('task_lead', $t, true), true);
        $t = $lex->withoutTail('task_tell_me', $t);
        $title = trim((string) ($lex->match('task_add', $t, ['list' => 'task_list_names'])['name'] ?? ''));

        return $title === '' ? null : $title;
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
            return ['today' => __('Nothing is due today.'), 'tomorrow' => __('Nothing is due tomorrow.'), 'this week' => __('Nothing is due this week.'), 'all' => __('You have no open tasks.')][$span];
        }
        $rows = $q->orderByRaw('due_at is null')->orderBy('due_at')->orderBy('priority')->limit(self::READ)->get(['id', 'title', 'due_at']);
        if ($count === 1) {
            // One task was named, so "finish it" and "move it to tomorrow" mean this one.
            $this->remember($uid, (string) $rows[0]->id);
        }
        $said = $rows->map(function ($r) {
            $late = $r->due_at && Carbon::parse((string) $r->due_at, 'UTC')->lt(now());

            $title = rtrim((string) $r->title, '.!? ');

            return $late ? __(':title, which is late.', ['title' => $title]) : $title.'.';
        })->implode(' ');
        $head = match ($span) {
            'all' => trans_choice('{1} You have :count open task.|[2,*] You have :count open tasks.', $count, ['count' => $count]),
            'tomorrow' => trans_choice('{1} You have :count task due tomorrow.|[2,*] You have :count tasks due tomorrow.', $count, ['count' => $count]),
            'this week' => trans_choice('{1} You have :count task due this week.|[2,*] You have :count tasks due this week.', $count, ['count' => $count]),
            default => trans_choice('{1} You have :count task due today.|[2,*] You have :count tasks due today.', $count, ['count' => $count]),
        };

        return $head.' '.$said.($count > $rows->count() ? ' '.__('And :count more.', ['count' => ($count - $rows->count())]) : '');
    }

    /** Adds one task for the speaker. A day said at the end becomes the due day. Returns the words to say. */
    public function add(string $uid, string $words, string $tz): string
    {
        $due = null;
        $day = null;
        $lex = CommandWords::current();
        if (($m = $lex->match('task_title_day', $words, ['day' => 'task_days'])) !== null) {
            [$words, $day] = [$m['name'], (string) $lex->value('task_days', $m['day'])];
            $due = $this->day($day, $tz);
        }
        $title = Str::limit(ucfirst(trim($words)), 240, '');
        if ($title === '') {
            return __('Tell me what the task is.');
        }
        $id = (string) Str::uuid();
        DB::table('personal_tasks')->insert([
            'id' => $id, 'user_id' => $uid, 'title' => $title, 'status' => 'open', 'priority' => 3,
            'due_at' => $due, 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(TaskBook::class)->log($id, null, TaskActor::assistant($uid), [['f' => 'added']], null);
        app(\App\Services\Personal\ChangeFeed::class)->record($uid, 'task', $id, 'added');
        $this->remember($uid, $id);
        // Lane wi-voice-state-card: the screen shows a card of the new task, with Open and Undo.
        app(TurnResult::class)->made('task', $id, $title, __('Tasks'));

        return $day ? __('Added the task: :title, due :day.', ['title' => $title, 'day' => $this->dayWords($day)]) : __('Added the task: :title.', ['title' => $title]);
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
        if (($no = $this->change($uid, (string) $task->id, ['status' => 'done'])) !== null) {
            return $no;
        }
        $this->remember($uid, (string) $task->id);

        return __('Done: :title.', ['title' => rtrim((string) $task->title, '.!? ')]);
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
        if (($no = $this->change($uid, (string) $task->id, ['due_at' => $this->day($day, $tz)])) !== null) {
            return $no;
        }
        $this->remember($uid, (string) $task->id);

        return __('Moved :title to :day_words.', ['title' => rtrim((string) $task->title, '.!? '), 'day_words' => $this->dayWords($day)]);
    }

    /** Changes one task for the speaker. On a box with the lists of work (W-1109) the history names the assistant. Null when it is done. */
    private function change(string $uid, string $taskId, array $set): ?string
    {
        $user = TaskBook::ready() ? User::query()->find($uid) : null;
        if ($user !== null) {
            $book = app(TaskBook::class);
            $task = $book->find($uid, $taskId);
            $done = $task === null ? __('That task was not found.') : $book->change($user, $task, $set, TaskActor::assistant($uid));

            return is_string($done) ? $done : null;
        }
        DB::table('personal_tasks')->where('id', $taskId)->update($set + (($set['status'] ?? null) === 'done' ? ['completed_at' => now()] : []) + ['updated_at' => now()]);
        app(\App\Services\Personal\ChangeFeed::class)->recordFor([$uid], 'task', $taskId, 'changed');

        return null;
    }

    /**
     * The one open task the spoken name means, or a sentence to say when there is none or more than one.
     * "It" means the task named last. Only tasks the speaker may change are looked at.
     * When nothing matches and the word "task" was not said, the answer is null: the words were not about a task.
     */
    private function pick(string $uid, string $name, bool $named): object|string|null
    {
        $name = trim($name);
        if (CommandWords::current()->is('task_it', $name)) {
            $id = Cache::get('jarvis:task:'.$uid);
            $task = $id ? $this->mine($uid, true)->where('id', $id)->where('status', 'open')->first(['id', 'title']) : null;

            return $task ?? __('Say the name of the task.');
        }
        // A person's open tasks are few. The titles are compared as spoken words, so marks in a title do not matter.
        $open = $this->mine($uid, true)->where('status', 'open')->orderBy('title')->limit(300)->get(['id', 'title']);
        $hits = $open->filter(fn ($r) => str_contains(self::words((string) $r->title), $name))->values();
        if ($hits->isEmpty()) {
            return $named ? __('I found no open task like :name.', ['name' => $name]) : null;
        }
        $exact = $hits->filter(fn ($r) => self::words((string) $r->title) === $name)->values();
        if ($hits->count() > 1 && $exact->count() !== 1) {
            return __('I found more than one: :list. Say more of the name.', ['list' => $hits->take(4)->pluck('title')->pipe(ReaderLanguage::list(...))]);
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
            for ($i = 0; $i < 7 && strtolower($d->englishDayOfWeek) !== $word; $i++) {
                $d = $d->copy()->addDay();
            }
        }

        return $d->copy()->setTime(17, 0)->utc()->format('Y-m-d H:i:s');
    }

    private function dayWords(string $word): string
    {
        return match ($word) {
            'today' => __('today'), 'tomorrow' => __('tomorrow'), 'next week' => __('next week'),
            'monday' => __('Monday'), 'tuesday' => __('Tuesday'), 'wednesday' => __('Wednesday'), 'thursday' => __('Thursday'),
            'friday' => __('Friday'), 'saturday' => __('Saturday'), 'sunday' => __('Sunday'),
            default => ucfirst($word),
        };
    }

    private function remember(string $uid, string $taskId): void
    {
        Cache::put('jarvis:task:'.$uid, $taskId, 1800);
    }

    /** True when the word "task" was said, so the words are about a task even when no title matches. */
    private static function named(string $t): bool
    {
        return CommandWords::current()->holds('task_words', $t);
    }

    private function refused(string $uid): ?string
    {
        // The one permission check decides and records a refusal. The sentence names the tasks, so it stays here.
        return $this->access->call($uid, 'tasks', 'voice')['allowed'] ? null : __('The assistant may not use your tasks. You can change that under This box.');
    }

    /** Lower case words with no punctuation, the same shape the voice loop gives a command. */
    public static function words(string $s): string
    {
        return CommandWords::norm($s);
    }
}
