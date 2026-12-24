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
        if (($title = self::addTitle($t)) !== null) {
            return $this->refused($uid) ?? $this->add($uid, $title, $tz);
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
        if (preg_match('/^(?:what are|read|read me|list|tell me) my (?:open )?(?:tasks|to dos|todos|to do list)$/', $t)
            || preg_match('/^(?:what is|whats|what s|what do i have) on '.self::LIST.'$/', $t)) {
            return $this->refused($uid) ?? $this->due($uid, 'all', $tz);
        }

        return null;
    }

    /** The words that name the person's task list. */
    private const LIST = '(?:my |the )?(?:tasks|task list|to do list|todo list|to dos|todos|list|shopping list|grocery list|errands list)';

    /**
     * Lane wl-assistant-faults: the title of a task the words ask to add, or null when the words do not ask to add one.
     * The one owner of the add grammar: the spoken turn, the typed turn (both through VoiceCommands) and the phrase
     * router of AssistantService read it here. The words are read as the voice loop gives them: lower case, no punctuation.
     *  - "add a task buy milk", "make a task called buy milk"
     *  - "add milk to my list", "add eggs to my shopping list", "put milk on my list"
     *  - "put a task on my list that says buy milk", "add a task to my list called buy milk"
     *  - "remind me to buy milk"
     *  - "i need to buy milk add it to my tasks"
     * A closing request to be told ("and tell me when it is done") is not part of the title.
     */
    public static function addTitle(string $t): ?string
    {
        $t = self::words($t);
        $t = trim((string) preg_replace('/^(?:(?:please|can you|could you|would you|will you|kindly) )+/', '', $t));
        $t = trim((string) preg_replace('/(?: (?:please|for me|thanks|thank you))+$/', '', $t));
        $t = trim((string) preg_replace('/ (?:and )?(?:tell me|let me know|confirm)(?: (?:when|once|if|that) (?:it is|its|it s|that is|thats|it has been|it was|you have|youve|you did|you are) ?(?:done|added|finished|in|on it|it)?)?$/', '', $t));
        $tries = [
            // "put a task on my list that says X", "add a task to my list called X": the list words come before the title.
            '/^(?:add|put|write|make|create) (?:a |an |another )?(?:new )?(?:task|to do|todo|reminder|item) (?:on|to|onto|in|into) '.self::LIST.' (?:that says|which says|that reads|saying|called|named|reading|for|to) (.+)$/',
            '/^(?:add|create|make|new) (?:a |another )?(?:new )?(?:task|to do|todo)(?: to| called| named| that says| saying)? (.+)$/',
            '/^(?:add|put|write) (.+?) (?:to|on|onto|in|into) '.self::LIST.'$/',
            '/^remind me to (.+)$/',
            '/^(?:i need to|i have to|i must|i should|i want to|i ought to|i gotta|i got to|dont let me forget to) (.+?) (?:and )?(?:add|put|write) (?:it|that|this) (?:to|on|onto|in|into) '.self::LIST.'$/',
        ];
        foreach ($tries as $re) {
            if (preg_match($re, $t, $m) && trim($m[1]) !== '') {
                return trim($m[1]);
            }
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
        if (preg_match('/^(.+?) (?:due |for |by |on )?('.self::DAYS.')$/', $words, $m)) {
            [$words, $day] = [$m[1], $m[2]];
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
        DB::table('personal_tasks')->where('id', $task->id)->update(['status' => 'done', 'completed_at' => now(), 'updated_at' => now()]);
        app(\App\Services\Personal\ChangeFeed::class)->recordFor([$uid, $task->user_id ?? null], 'task', (string) $task->id, 'changed');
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
        DB::table('personal_tasks')->where('id', $task->id)->update(['due_at' => $this->day($day, $tz), 'updated_at' => now()]);
        app(\App\Services\Personal\ChangeFeed::class)->recordFor([$uid, $task->user_id ?? null], 'task', (string) $task->id, 'changed');
        $this->remember($uid, (string) $task->id);

        return __('Moved :title to :day_words.', ['title' => rtrim((string) $task->title, '.!? '), 'day_words' => $this->dayWords($day)]);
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
            return __('I found more than one: :list. Say more of the name.', ['list' => $hits->take(4)->pluck('title')->implode(', ')]);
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
        return (bool) preg_match('/(^| )tasks?( |$)/', $t);
    }

    private function refused(string $uid): ?string
    {
        // The one permission check decides and records a refusal. The sentence names the tasks, so it stays here.
        return $this->access->call($uid, 'tasks', 'voice')['allowed'] ? null : __('The assistant may not use your tasks. You can change that under This box.');
    }

    /** Lower case words with no punctuation, the same shape the voice loop gives a command. */
    public static function words(string $s): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', strtolower(str_replace("'", '', $s)))));
    }
}
