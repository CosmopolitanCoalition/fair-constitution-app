<?php

namespace App\Services\Routines;

use App\Services\Assistant\SpokenTasks;
use App\Services\Integrations\Integrations;
use App\Support\ReaderLanguage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Routines: a trigger and a graph of steps, owned by a person, a household or an organization.
 *
 * A routine runs by voice, by a button, at a time of day, every few minutes, or from an incoming
 * hook address. Every run loads the routine by its id and checks who may run it, so one person's
 * routine never runs for another person.
 *
 * The steps are stored as one JSON list (see RoutineFlow for the shape). Each step has an id and a
 * kind (RoutineFlow::KINDS). A step goes on to the next step in the list, or to the step its "next"
 * names; a test step goes one of two ways. A step reads the values of earlier steps through the
 * small expression form (FlowExpression): paths and comparisons only, never code.
 *
 * A tool step runs as the person who runs the routine, with that person's roles and switches of
 * that moment (W-0601, RoutineTools). A step that changes something waits for that person's
 * approval, unless they approved that exact step in advance and the tool allows that.
 *
 * A run is stored step by step: the input, the output, the time and the outcome of each step.
 * A run that waits (for an approval, an answer or a time) keeps its place and its values, so it
 * goes on at that step after a restart. A run is bounded in steps and in time by the settings in
 * config/routines.php.
 */
class Routines
{
    /** The fixed kinds of step of the first routines page. A kind marked true needs words from the person. */
    public const KINDS = ['say' => true, 'events' => false, 'tasks_due' => false, 'mail_count' => false, 'add_task' => true, 'scene' => true];

    /** The most steps one routine holds. */
    public const MAX_STEPS = 40;

    public const MAX_PER_PERSON = 50;

    /** The shortest and the longest repeat, in minutes. */
    public const REPEAT_MIN = 5;

    public const REPEAT_MAX = 10080;

    /** How long after its time of day a routine may still start, in minutes. A routine made later in the day waits for tomorrow. */
    private const LATE_MINUTES = 10;

    /** How many routines one pass of the clock reads at a time. */
    private const BATCH = 200;

    /** The cache key of the mark a run holds while it goes on after a wait. */
    private const RESUMING = 'routines:resuming:';

    public function __construct(private readonly Integrations $integrations, private readonly RoutineTools $tools) {}

    /** @return list<array<string, mixed>> the person's own routines, as the routines page shows them */
    public function list(string $userId): array
    {
        // W-0677: what a switched off routine from a template waits for, for example a mail account.
        $waits = app(Pack\RoutinePack::class)->waiting($userId);

        return DB::table('routines')->where('user_id', $userId)->whereNull('deleted_at')
            ->when(RoutineFlow::ready(), fn ($q) => $q->where('owner_kind', 'person'))
            ->orderBy('name')->limit(self::MAX_PER_PERSON)->get()
            ->map(function ($r) use ($userId, $waits) {
                // The newest run of this routine: what it said, and the outcome of each step.
                $last = DB::table('routine_runs')->where('routine_id', $r->id)->orderByDesc('created_at')->first();
                $steps = $this->steps($r);

                return [
                    'id' => (string) $r->id, 'name' => $r->name, 'phrase' => $r->phrase,
                    // A tool step also carries the name of its tool, for the page to show.
                    'steps' => array_map(fn ($s) => $s['kind'] === RoutineTools::KIND ? $s + ['tool_name' => RoutineTools::name((string) $s['tool'])] : $s, $steps),
                    'run_at' => $r->run_at, 'days' => $r->days ? array_map('intval', explode(',', (string) $r->days)) : [],
                    'enabled' => (bool) $r->enabled, 'last_run_at' => $r->last_run_at,
                    'last_said' => $last->said ?? null,
                    'last_run' => $last ? $this->tools->runView($userId, $last) : null,
                    // W-0755: a routine with branches or the newer step kinds is changed in the workflow editor.
                    'is_flow' => self::isFlow($steps),
                    'needs' => $waits[(string) $r->id] ?? null,
                ];
            })->values()->all();
    }

    /** True when the steps use a branch, a jump or a kind the first routines page does not show. */
    public static function isFlow(array $steps): bool
    {
        foreach ($steps as $s) {
            $kind = (string) ($s['kind'] ?? '');
            if ((! isset(self::KINDS[$kind]) && $kind !== RoutineTools::KIND) || isset($s['next']) || isset($s['map']) || isset($s['label'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Makes a routine, or changes the one with the given id. Returns a sentence when it cannot be saved, or null.
     *
     * @param  array<string, mixed>  $d
     */
    public function save(string $userId, ?string $id, array $d): ?string
    {
        $saved = $this->store($userId, $id, $d);

        return is_string($saved) ? $saved : null;
    }

    /**
     * Makes a routine, or changes the one with the given id. Returns the id, or a sentence when it cannot be saved.
     * A new routine may belong to a household or an organization (owner_kind, owner_id); that body's rule decides.
     *
     * @param  array{name: string, phrase?: ?string, steps: mixed, run_at?: ?string, days?: list<int>, enabled?: bool, repeat_minutes?: ?int, owner_kind?: string, owner_id?: ?string}  $d
     * @return array{id: string}|string
     */
    public function store(string $userId, ?string $id, array $d): array|string
    {
        $name = trim((string) ($d['name'] ?? ''));
        if (self::nameKey($name) === '') {
            return __('Give the routine a name with letters or numbers.');
        }
        $owners = app(RoutineOwners::class);
        $flow = RoutineFlow::ready();
        $old = null;
        if ($id !== null) {
            $old = DB::table('routines')->where('id', $id)->whereNull('deleted_at')->first();
            if (! $old || ! $owners->may($userId, $old)) {
                return __('That routine is gone.');
            }
            $kind = RoutineOwners::kindOf($old);
            $ownerId = $kind === 'person' ? null : (string) $old->owner_id;
        } else {
            $kind = (string) ($d['owner_kind'] ?? 'person');
            $ownerId = $kind === 'person' ? null : (string) ($d['owner_id'] ?? '');
            if (! in_array($kind, RoutineOwners::KINDS, true)) {
                return __('Pick who owns the routine.');
            }
            if ($kind !== 'person' && (! $flow || ! $owners->mayForBody($userId, $kind, (string) $ownerId))) {
                return $kind === 'household' ? __('You cannot make routines for that household.') : __('You cannot make routines for that organization.');
            }
        }
        $steps = app(RoutineFlow::class)->clean($userId, $d['steps'] ?? null, ! ($d['enabled'] ?? true));
        if (is_string($steps)) {
            return $steps;
        }
        $repeat = $d['repeat_minutes'] ?? null;
        if ($repeat !== null && $repeat !== '') {
            if (! is_numeric($repeat) || (int) $repeat < self::REPEAT_MIN || (int) $repeat > self::REPEAT_MAX) {
                return trans_choice('{1} A routine repeats every :repeat_min to :repeat_max minute.|[2,*] A routine repeats every :repeat_min to :repeat_max minutes.', self::REPEAT_MAX, ['repeat_min' => self::REPEAT_MIN, 'repeat_max' => self::REPEAT_MAX]);
            }
            if (! $flow) {
                return __('This box needs a database update before a routine can repeat.');
            }
            $repeat = (int) $repeat;
        } else {
            $repeat = null;
        }
        $phrase = SpokenTasks::words((string) ($d['phrase'] ?? ''));
        // The names and phrases of the same owner's other routines.
        $others = DB::table('routines')->whereNull('deleted_at')->when($id, fn ($q) => $q->where('id', '!=', $id))
            ->when($kind === 'person', fn ($q) => $q->where('user_id', $userId)->when($flow, fn ($w) => $w->where('owner_kind', 'person')))
            ->when($kind !== 'person', fn ($q) => $q->where('owner_kind', $kind)->where('owner_id', $ownerId))
            ->limit(self::MAX_PER_PERSON + 1)->get(['name', 'phrase']);
        if ($id === null && $others->count() >= self::MAX_PER_PERSON) {
            return __('You have the most routines this box keeps for one owner.');
        }
        if ($others->contains(fn ($o) => self::nameKey((string) $o->name) === self::nameKey($name))) {
            return __('You already have a routine with that name.');
        }
        if ($phrase !== '' && $others->contains(fn ($o) => (string) $o->phrase === $phrase)) {
            return __('Another routine of yours already starts with those words.');
        }
        $days = array_values(array_unique(array_filter(array_map('intval', $d['days'] ?? []), fn ($n) => $n >= 1 && $n <= 7)));
        sort($days);
        $row = [
            'name' => mb_substr($name, 0, 80), 'phrase' => $phrase !== '' ? mb_substr($phrase, 0, 80) : null, 'steps' => json_encode($steps, JSON_UNESCAPED_UNICODE),
            'run_at' => ($d['run_at'] ?? null) ?: null, 'days' => $days !== [] && count($days) < 7 ? implode(',', $days) : null,
            'enabled' => (bool) ($d['enabled'] ?? true), 'updated_at' => now(),
        ];
        if ($flow) {
            $row['repeat_minutes'] = $repeat;
            if ($old === null || (int) ($old->repeat_minutes ?? 0) !== (int) $repeat) {
                $row['next_repeat_at'] = $repeat ? now()->addMinutes($repeat) : null;
            }
        }
        if ($old === null) {
            $newId = (string) Str::uuid();
            DB::table('routines')->insert($row + ['id' => $newId, 'user_id' => $userId, 'created_at' => now()]
                + ($flow ? ['owner_kind' => $kind, 'owner_id' => $ownerId] : []));

            return ['id' => $newId];
        }
        // The routine of a household or an organization runs by clock and by hook as the person who saved it last.
        if ($kind !== 'person') {
            $row['user_id'] = $userId;
        }
        // A changed time of day may run again today, so the day mark is cleared with it.
        DB::table('routines')->where('id', $old->id)->update($row + ($old->run_at !== $row['run_at'] ? ['last_run_on' => null] : []));

        return ['id' => (string) $old->id];
    }

    public function delete(string $userId, string $id): bool
    {
        $r = DB::table('routines')->where('id', $id)->whereNull('deleted_at')->first();
        if (! $r || ! app(RoutineOwners::class)->may($userId, $r)) {
            return false;
        }

        return DB::table('routines')->where('id', $id)->whereNull('deleted_at')->update(['deleted_at' => now(), 'updated_at' => now()]) === 1;
    }

    /** The person's routine a spoken name means ("morning" or "morning routine"), or null. */
    public function byName(string $userId, string $spoken): ?object
    {
        $want = self::spokenName($spoken);
        if ($want === '') {
            return null;
        }

        return $this->enabled($userId)->first(fn ($r) => self::spokenName((string) $r->name) === $want);
    }

    /** The person's routine that starts with exactly these words ("good morning"), or null. */
    public function byPhrase(string $userId, string $words): ?object
    {
        return $words === '' ? null : DB::table('routines')->where('user_id', $userId)->whereNull('deleted_at')->where('enabled', true)->where('phrase', $words)->first();
    }

    /** @return list<string> the names of the person's routines that are switched on */
    public function names(string $userId): array
    {
        return $this->enabled($userId)->pluck('name')->map(fn ($n) => (string) $n)->all();
    }

    /**
     * Runs one routine for this person, from its first step, and returns the words to say.
     * Returns null when the person may not run it. The run is written down, with one record for
     * each step. A run that reaches a step that waits stops there and keeps its place.
     *
     * @param  array<string, mixed>  $trigger  what started the run beside "via" (a hook sends checked values as data)
     */
    public function run(string $userId, string $routineId, string $via, ?string $tz = null, array $trigger = []): ?string
    {
        // Lane reader-language: the clock starts most runs. The words are made in the language of the person who hears them.
        return ReaderLanguage::as($userId, fn () => $this->runIn($userId, $routineId, $via, $tz, $trigger));
    }

    private function runIn(string $userId, string $routineId, string $via, ?string $tz, array $trigger): ?string
    {
        $r = DB::table('routines')->where('id', $routineId)->whereNull('deleted_at')->first();
        if (! $r || ! app(RoutineOwners::class)->may($userId, $r)) {
            return null;
        }
        $tz = $this->zone($tz ?? (string) DB::table('users')->where('id', $userId)->value('timezone'));
        $runId = (string) Str::uuid();
        $steps = $this->steps($r);
        $start = ['via' => $via] + $trigger;
        $flow = new FlowRun($userId, $r, $tz, FlowRun::fresh($start), false, RoutineOwners::householdOf($r), $runId);
        $out = $this->walk($flow, $steps, 0, 0);
        $text = $out['said'] === [] ? __('Done.') : implode(' ', $out['said']);
        DB::table('routine_runs')->insert(['id' => $runId, 'routine_id' => $r->id, 'user_id' => $userId, 'via' => mb_substr($via, 0, 12), 'said' => $text, 'created_at' => now()]
            + $this->runState($out, $steps, 0)
            + (RoutineFlow::ready() ? ['trigger_data' => json_encode(RoutineFlow::bound($start), JSON_UNESCAPED_UNICODE)] : []));
        $this->tools->record($runId, $userId, $out['records']);
        DB::table('routines')->where('id', $r->id)->update(['last_run_at' => now()]);

        return $text;
    }

    /**
     * A test run: every step shows what it would do. A tool that changes something is not called,
     * nothing waits, nobody is asked and no notice is sent. Steps that only read do run, so a test
     * step sees real values. Nothing of the test run is stored. Null when the person may not run it.
     *
     * @param  array<string, string>  $answers  the answer to use for each ask step, by step id
     * @return array{said: string, status: string, steps: list<array<string, mixed>>}|null
     */
    public function dryRun(string $userId, string $routineId, array $answers = []): ?array
    {
        $r = DB::table('routines')->where('id', $routineId)->whereNull('deleted_at')->first();
        if (! $r || ! app(RoutineOwners::class)->may($userId, $r)) {
            return null;
        }
        $tz = $this->zone((string) DB::table('users')->where('id', $userId)->value('timezone'));
        $flow = new FlowRun($userId, $r, $tz, FlowRun::fresh(['via' => 'test']), true, RoutineOwners::householdOf($r), null, 0, 0, $answers);
        $out = $this->walk($flow, $this->steps($r), 0, 0);

        return ['said' => $out['said'] === [] ? __('Done.') : implode(' ', $out['said']), 'status' => (string) $out['status'],
            'steps' => array_map(fn ($x) => [
                'position' => (int) $x['position'], 'step_id' => $x['step_id'] ?? null, 'kind' => (string) $x['kind'], 'tool' => $x['tool'] ?? null,
                'tool_name' => ! empty($x['tool']) ? RoutineTools::name((string) $x['tool']) : null, 'outcome' => (string) $x['outcome'],
                'reason' => $x['reason'] ?? null, 'said' => (string) ($x['said'] ?? ''), 'ms' => (int) ($x['ms'] ?? 0),
                'input' => $x['input'] ?? null, 'output' => $x['output'] ?? null,
            ], $out['records'])];
    }

    /**
     * Goes on with the runs that wait: for an approval or an answer once it came or ran out, and for a time once it came.
     * With a person, only that person's runs. Called each minute by the clock, and by the page.
     * Returns how many runs moved on.
     */
    public function resumeWaiting(?string $userId = null): int
    {
        if (! $this->tools->ready()) {
            return 0;
        }
        $flow = RoutineFlow::ready();
        $rows = DB::table('routine_runs')->where('status', 'waiting')->when($userId, fn ($q) => $q->where('user_id', $userId))
            // A run that waits for a time is read only once its time came, so long waits never crowd out the others.
            ->when($flow, fn ($q) => $q->where(fn ($w) => $w->whereNull('wake_at')->orWhere('wake_at', '<=', now())))
            ->orderBy('created_at')->limit(self::BATCH)->get();
        $moved = 0;
        foreach ($rows as $run) {
            try {
                $moved += ReaderLanguage::as((string) $run->user_id, fn () => $this->resume($run)) ? 1 : 0;
            } catch (\Throwable) {
                // One run that cannot go on is closed, so it never holds up the runs after it.
                $this->close($run);
            }
        }
        // A run whose process ended in the middle of going on is closed. Its step is never run a second time.
        $stuck = DB::table('routine_runs')->where('status', 'resuming')->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->orderBy('created_at')->limit(self::BATCH)->get();
        foreach ($stuck as $run) {
            if (! Cache::has(self::RESUMING.$run->id)) {
                $this->close($run);
            }
        }

        return $moved;
    }

    /** Closes a run that cannot go on. The step it waited at is marked as not done. */
    private function close(object $run): void
    {
        ReaderLanguage::as((string) $run->user_id, fn () => $this->closeIn($run));
    }

    private function closeIn(object $run): void
    {
        try {
            DB::table('routine_runs')->where('id', $run->id)->whereIn('status', ['waiting', 'resuming'])
                ->update(['status' => 'stopped', 'waiting_approval_id' => null, 'steps_left' => null]);
            $this->tools->settle((string) $run->id, (int) $run->step_offset + (int) ($run->flow_cursor ?? 0), 'failed', 'interrupted', __('The routine stopped at this step. It did not finish.'));
        } catch (\Throwable) {
            // The next pass of the clock tries again.
        }
    }

    /**
     * The person decides the approval request one of their runs waits for, from the routines page.
     * The run goes on at once. Returns false when the person has no such waiting run, or the
     * request was already decided or ran out.
     */
    public function decide(string $userId, string $runId, bool $approve): bool
    {
        if (! $this->tools->ready()) {
            return false;
        }
        $run = DB::table('routine_runs')->where('id', $runId)->where('user_id', $userId)->where('status', 'waiting')->first(['id', 'waiting_approval_id']);
        if (! $run || ! $run->waiting_approval_id) {
            return false;
        }
        $decided = app(\App\Services\Assistant\Approvals::class)->decide($userId, (string) $run->waiting_approval_id, $approve, 'screen');
        $this->resumeWaiting($userId);

        return $decided;
    }

    /**
     * The person picks one choice of the question one of their runs waits at. The run goes on at once.
     * Returns false when the person has no such waiting run, or the choice is not one of the choices.
     */
    public function answer(string $userId, string $runId, string $choice): bool
    {
        if (! RoutineFlow::ready() || ! $this->tools->ready()) {
            return false;
        }
        $run = DB::table('routine_runs')->where('id', $runId)->where('user_id', $userId)->where('status', 'waiting')->whereNotNull('question_id')->first(['id', 'question_id']);
        $q = $run ? DB::table('assistant_questions')->where('id', $run->question_id)->where('user_id', $userId)->where('status', 'open')->first(['id', 'options']) : null;
        if (! $q) {
            return false;
        }
        $options = json_decode((string) ($q->options ?? '[]'), true);
        if (! is_array($options) || ! in_array($choice, $options, true)) {
            return false;
        }
        $done = DB::table('assistant_questions')->where('id', $q->id)->where('status', 'open')
            ->update(['status' => 'answered', 'answer' => $choice, 'answered_at' => now(), 'updated_at' => now()]) === 1;
        $this->resumeWaiting($userId);

        return $done;
    }

    /**
     * The stored steps of a waiting run, the place of the step it waits at, and the place of the
     * first stored step in the routine. A run stored before the flow columns keeps only the steps
     * from its waiting step on.
     *
     * @return array{0: list<array<string, mixed>>, 1: int, 2: int}
     */
    private function snapshot(object $run): array
    {
        $steps = json_decode((string) ($run->steps_left ?? ''), true);
        $steps = is_array($steps) ? array_values(array_filter($steps, 'is_array')) : [];
        if (RoutineFlow::ready() && isset($run->flow_cursor)) {
            return [$steps, (int) $run->flow_cursor, (int) $run->step_offset];
        }

        return [$steps, 0, (int) $run->step_offset];
    }

    /** One waiting run goes on, or ends. False while it must still wait. */
    private function resume(object $run): bool
    {
        $userId = (string) $run->user_id;
        [$steps, $cursor, $base] = $this->snapshot($run);
        $step = $steps[$cursor] ?? null;
        $position = $base + $cursor;
        $r = DB::table('routines')->where('id', $run->routine_id)->whereNull('deleted_at')->first();
        $values = json_decode((string) ($run->flow_values ?? ''), true);
        $values = is_array($values) ? $values + FlowRun::fresh() : FlowRun::fresh();
        $tz = $this->zone((string) DB::table('users')->where('id', $userId)->value('timezone'));
        $flow = new FlowRun($userId, $r ?? (object) ['id' => (string) $run->routine_id, 'name' => '', 'user_id' => $userId], $tz, $values, false,
            $r ? RoutineOwners::householdOf($r) : null, (string) $run->id, $position, (int) ($run->steps_taken ?? 0));
        $handler = is_array($step) ? RoutineFlow::kind((string) ($step['kind'] ?? '')) : null;
        $tooOld = RoutineFlow::ready() && Carbon::parse((string) $run->created_at)->lt(now()->subDays(RoutineFlow::runDays()));
        if ($handler !== null && ! $tooOld && $handler->pending($flow, $step, $run)) {
            return false;
        }
        // The mark tells the clock that this run is going on now. A run in that state with no mark was left by a process that ended.
        Cache::put(self::RESUMING.$run->id, true, 300);
        // The run is claimed in one update, so two callers never go on with it twice.
        if (DB::table('routine_runs')->where('id', $run->id)->where('status', 'waiting')->update(['status' => 'resuming']) !== 1) {
            return false;
        }
        $out = ['said' => [], 'records' => [], 'status' => 'done', 'waiting' => null, 'taken' => $flow->taken, 'values' => $values];
        $n = $position + 1;
        if ($handler === null || $r === null || ! app(RoutineOwners::class)->may($userId, $r)) {
            $line = __('The routine was removed. It stopped at step :count.', ['count' => $n]);
            $this->tools->settle((string) $run->id, $position, 'failed', 'routine-gone', $line);
            $out['said'] = [$line];
            $out['status'] = 'stopped';
        } elseif ($tooOld) {
            $line = __('The routine waited too long. It stopped at step :count.', ['count' => $n]);
            $this->tools->settle((string) $run->id, $position, 'timeout', 'run-too-long', $line);
            $out['said'] = [$line];
            $out['status'] = 'timeout';
        } else {
            try {
                $res = RoutineFlow::result($handler->resume($flow, $step, $run));
            } catch (\Throwable) {
                $res = RoutineFlow::result(['outcome' => 'failed', 'reason' => 'error', 'said' => __('One step did not work.'), 'end' => 'stopped']);
            }
            if ($res['outcome'] === 'waiting') {
                // The step must wait a little longer, for example while another screen runs the approved tool.
                DB::table('routine_runs')->where('id', $run->id)->update(['status' => 'waiting']);

                return false;
            }
            $this->tools->settle((string) $run->id, $position, $res['outcome'], $res['reason'], $res['said'], $res['output']);
            $flow->values['steps'][(string) ($step['id'] ?? 's'.$n)] = ['text' => $res['said'], 'outcome' => $res['outcome']] + $res['output'];
            if ($res['end'] !== null) {
                $out['status'] = $res['end'];
                $out['values'] = $flow->values;
            } else {
                $next = RoutineFlow::next($steps, $cursor, RoutineFlow::index($steps), $res['next']);
                $out = $next === null ? ['values' => $flow->values] + $out : $this->walk($flow, $steps, $next, $base);
            }
            if ($res['said'] !== '') {
                array_unshift($out['said'], $res['said']);
            }
        }
        DB::table('routine_runs')->where('id', $run->id)->update(['said' => trim((string) $run->said.' '.implode(' ', $out['said']))] + $this->runState($out, $steps, $base));
        $this->tools->record((string) $run->id, $userId, $out['records']);

        return true;
    }

    /**
     * Runs the steps from the step at place $cursor, following the graph, and returns what was said,
     * one record for each step, the state the run ends in, and the values of the steps.
     * It stops at a step that waits, at a stop step, at the end, when the time of this stretch is
     * used up, and when the run took the most steps the settings allow.
     * $base is the place in the routine of the first of these stored steps.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return array{said: list<string>, records: list<array<string, mixed>>, status: string, waiting: ?array<string, mixed>, taken: int, values: array<string, mixed>}
     */
    private function walk(FlowRun $run, array $steps, int $cursor, int $base): array
    {
        // Lane connections-scopes (W-0509): the steps reach outside services with the named use "routines".
        // A use the person did not give is said once, with the permission it misses and the page.
        if (\App\Services\Credentials\ServiceUses::current() !== \App\Services\Credentials\ServiceUses::ROUTINES) {
            $walked = \App\Services\Credentials\ServiceUses::within(\App\Services\Credentials\ServiceUses::ROUTINES, fn () => $this->walk($run, $steps, $cursor, $base), $no);
            if ($no !== null && ! in_array($no, $walked['said'], true)) {
                $walked['said'][] = $no;
            }

            return $walked;
        }
        $out = ['said' => [], 'records' => [], 'status' => 'done', 'waiting' => null, 'taken' => $run->taken, 'values' => $run->values];
        $steps = array_values($steps);
        $index = RoutineFlow::index($steps);
        $ready = $this->tools->ready();
        $flowReady = RoutineFlow::ready();
        $started = microtime(true);
        $slow = false;
        $n = 0;
        $i = isset($steps[$cursor]) ? $cursor : null;
        while ($i !== null) {
            $step = $steps[$i];
            $kind = (string) ($step['kind'] ?? '');
            $id = (string) ($step['id'] ?? 's'.($base + $i + 1));
            $head = ['position' => $base + $i, 'kind' => $kind, 'tool' => $kind === RoutineTools::KIND ? (string) ($step['tool'] ?? '') : null, 'step_id' => $id];
            // The stretch has a bounded time. When it is used up, or one step took too long, the steps that are left do not run.
            if ($n > 0 && ($slow || microtime(true) - $started >= RoutineTools::routineSeconds())) {
                $out['status'] = 'timeout';
                $out['said'][] = __('The routine ran out of time. The steps that were left did not run.');
                foreach (RoutineFlow::chain($steps, $i, $index) as $j) {
                    $s = $steps[$j];
                    $out['records'][] = ['position' => $base + $j, 'kind' => (string) ($s['kind'] ?? ''), 'tool' => ($s['kind'] ?? '') === RoutineTools::KIND ? (string) ($s['tool'] ?? '') : null,
                        'step_id' => (string) ($s['id'] ?? ''), 'outcome' => 'timeout', 'reason' => $slow ? 'step-too-slow' : 'routine-out-of-time', 'said' => '', 'ms' => 0];
                }
                break;
            }
            // The run has a bounded number of steps, counted over all its stretches. A loop stops here.
            if ($out['taken'] >= RoutineFlow::maxSteps()) {
                $out['status'] = 'limit';
                $out['said'][] = __('The routine took more steps than this box allows. It stopped.');
                $out['records'][] = $head + ['outcome' => 'limit', 'reason' => 'too-many-steps', 'said' => '', 'ms' => 0];
                break;
            }
            $run->position = $base + $i;
            $run->taken = $out['taken'];
            $handler = RoutineFlow::kind($kind);
            $before = microtime(true);
            try {
                $res = RoutineFlow::result($handler !== null ? $handler->run($run, $step) : ['outcome' => 'skipped', 'reason' => 'unknown-kind', 'said' => '']);
            } catch (\Throwable) {
                $res = RoutineFlow::result(['outcome' => 'failed', 'reason' => 'error', 'said' => __('One step did not work.')]);
            }
            // A wait this node cannot keep is not started: the step is skipped and the run goes on.
            $waitKind = (string) ($res['wait']['kind'] ?? '');
            if ($res['outcome'] === 'waiting' && (! $ready || $res['wait'] === null || ($waitKind !== 'approval' && ! $flowReady))) {
                $res = RoutineFlow::result(['outcome' => 'skipped', 'reason' => 'needs-update', 'said' => __('Step :base was skipped. This box needs a database update before a routine can wait.', ['base' => $base + $i + 1])]);
                $waitKind = '';
            }
            $ms = (int) round((microtime(true) - $before) * 1000);
            $n++;
            $out['taken']++;
            $run->values['steps'][$id] = ['text' => $res['said'], 'outcome' => $res['outcome']] + $res['output'];
            $out['records'][] = $head + ['outcome' => $res['outcome'], 'reason' => $res['reason'], 'said' => $res['said'], 'ms' => $ms,
                'approval' => $res['approval'] ?? ($waitKind === 'approval' ? (string) $res['wait']['id'] : null),
                'input' => $res['input'] ?? RoutineFlow::given($step), 'output' => $res['output']];
            if ($res['said'] !== '') {
                $out['said'][] = $res['said'];
            }
            if ($res['outcome'] === 'waiting') {
                $w = $res['wait'];
                $out['status'] = 'waiting';
                $out['waiting'] = ['cursor' => $i, 'kind' => $waitKind, 'approval' => $waitKind === 'approval' ? (string) $w['id'] : null,
                    'question' => $waitKind === 'question' ? (string) $w['id'] : null, 'wake_at' => $waitKind === 'time' ? $w['until'] : null];
                break;
            }
            if ($res['end'] !== null) {
                $out['status'] = $res['end'];
                break;
            }
            $slow = $ms > RoutineTools::stepSeconds() * 1000;
            $i = RoutineFlow::next($steps, $i, $index, $res['next']);
        }
        $out['values'] = $run->values;

        return $out;
    }

    /**
     * The state columns of a run row, from the result of a walk. Empty on a node that has no state columns yet.
     * With the flow columns, a waiting run keeps every step, its place and the values of the earlier steps.
     * Without them, it keeps the steps from the waiting step on, as the first routines did.
     *
     * @param  array<string, mixed>  $out
     * @param  list<array<string, mixed>>  $steps
     * @return array<string, mixed>
     */
    private function runState(array $out, array $steps, int $base): array
    {
        if (! $this->tools->ready()) {
            return [];
        }
        $w = $out['waiting'] ?? null;
        $row = ['status' => (string) $out['status'], 'waiting_approval_id' => $w['approval'] ?? null];
        $flow = RoutineFlow::ready();
        if ($w === null) {
            return $row + ['steps_left' => null, 'step_offset' => 0]
                + ($flow ? ['flow_cursor' => null, 'flow_values' => null, 'wake_at' => null, 'waiting_kind' => null, 'question_id' => null, 'steps_taken' => (int) ($out['taken'] ?? 0)] : []);
        }
        if ($flow) {
            return $row + ['steps_left' => json_encode($steps, JSON_UNESCAPED_UNICODE), 'step_offset' => $base, 'flow_cursor' => (int) $w['cursor'],
                'flow_values' => json_encode($out['values'] ?? FlowRun::fresh(), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
                'steps_taken' => (int) ($out['taken'] ?? 0), 'wake_at' => $w['wake_at'], 'waiting_kind' => $w['kind'], 'question_id' => $w['question']];
        }

        return $row + ['steps_left' => json_encode(array_slice($steps, (int) $w['cursor']), JSON_UNESCAPED_UNICODE), 'step_offset' => $base + (int) $w['cursor']];
    }

    /**
     * Starts every routine whose time of day has come, once per day each, and every routine whose
     * repeat has come. Called each minute by the scheduler. A routine is claimed before it runs, so
     * two clocks never run it twice. Returns how many routines ran.
     */
    public function runDue(?Carbon $now = null): int
    {
        $now ??= now();
        // The runs that wait go on first, once their request is decided, their answer came or their time came.
        $this->resumeWaiting();
        $ran = 0;
        $after = null;
        do {
            $rows = DB::table('routines')->whereNull('deleted_at')->where('enabled', true)->whereNotNull('run_at')
                ->when($after, fn ($q) => $q->where('id', '>', $after))->orderBy('id')->limit(self::BATCH)->get(['id', 'user_id', 'run_at', 'days', 'last_run_on']);
            if ($rows->isEmpty()) {
                break;
            }
            $after = (string) $rows->last()->id;
            // The owners are read by their ids. The users table is never scanned.
            $zones = DB::table('users')->whereIn('id', $rows->pluck('user_id')->unique()->values()->all())->pluck('timezone', 'id');
            foreach ($rows as $r) {
                $tz = $this->zone((string) ($zones[$r->user_id] ?? ''));
                $local = $now->copy()->setTimezone($tz);
                if (! preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/', (string) $r->run_at, $hm)) {
                    continue;
                }
                $at = $local->copy()->setTime((int) $hm[1], (int) $hm[2], 0);
                if ($local->lt($at) || $local->gte($at->copy()->addMinutes(self::LATE_MINUTES))) {
                    continue;
                }
                if ($r->days && ! in_array((string) $local->dayOfWeekIso, explode(',', (string) $r->days), true)) {
                    continue;
                }
                $day = $local->format('Y-m-d');
                $claimed = DB::table('routines')->where('id', $r->id)->where('enabled', true)->whereNull('deleted_at')
                    ->where(fn ($w) => $w->whereNull('last_run_on')->orWhere('last_run_on', '!=', $day))->update(['last_run_on' => $day]);
                if ($claimed === 1 && $this->run((string) $r->user_id, (string) $r->id, 'schedule', $tz) !== null) {
                    $ran++;
                }
            }
        } while ($rows->count() === self::BATCH);

        return $ran + $this->runRepeats($now);
    }

    /** W-0755: starts the routines whose repeat has come. Each is claimed by moving its next time first. */
    private function runRepeats(Carbon $now): int
    {
        if (! RoutineFlow::ready()) {
            return 0;
        }
        $ran = 0;
        $after = null;
        do {
            $rows = DB::table('routines')->whereNull('deleted_at')->where('enabled', true)->whereNotNull('repeat_minutes')
                ->where(fn ($w) => $w->whereNull('next_repeat_at')->orWhere('next_repeat_at', '<=', $now))
                ->when($after, fn ($q) => $q->where('id', '>', $after))->orderBy('id')->limit(self::BATCH)->get(['id', 'user_id', 'repeat_minutes', 'next_repeat_at']);
            if ($rows->isEmpty()) {
                break;
            }
            $after = (string) $rows->last()->id;
            foreach ($rows as $r) {
                $old = $r->next_repeat_at;
                $claimed = DB::table('routines')->where('id', $r->id)->where('enabled', true)
                    ->where(fn ($w) => $old === null ? $w->whereNull('next_repeat_at') : $w->where('next_repeat_at', $old))
                    ->update(['next_repeat_at' => $now->copy()->addMinutes(max(self::REPEAT_MIN, (int) $r->repeat_minutes))]);
                if ($claimed === 1 && $this->run((string) $r->user_id, (string) $r->id, 'repeat') !== null) {
                    $ran++;
                }
            }
        } while ($rows->count() === self::BATCH);

        return $ran;
    }

    /**
     * W-0755: the routines the workflow editor lists for this person: their own, and those of the
     * households and organizations they belong to.
     *
     * @return list<array<string, mixed>>
     */
    public function editorList(string $userId): array
    {
        $owners = app(RoutineOwners::class);
        $bodies = RoutineFlow::ready() ? $owners->bodies($userId) : ['household' => [], 'organization' => [], 'names' => []];
        $rows = DB::table('routines')->whereNull('deleted_at')
            ->where(function ($q) use ($userId, $bodies) {
                $q->where(fn ($w) => $w->where('user_id', $userId)->when(RoutineFlow::ready(), fn ($x) => $x->where('owner_kind', 'person')));
                foreach (['household', 'organization'] as $kind) {
                    if ($bodies[$kind] !== []) {
                        $q->orWhere(fn ($w) => $w->where('owner_kind', $kind)->whereIn('owner_id', $bodies[$kind]));
                    }
                }
            })->orderBy('name')->limit(self::MAX_PER_PERSON * 3)->get();

        return $rows->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) $r->name, 'enabled' => (bool) $r->enabled,
            'owner_kind' => RoutineOwners::kindOf($r), 'owner_id' => $r->owner_id ?? null, 'owner_name' => $bodies['names'][(string) ($r->owner_id ?? '')] ?? null,
            'steps' => count($this->steps($r)), 'can_edit' => $owners->may($userId, $r)])->values()->all();
    }

    /**
     * W-0755: one routine for the workflow editor, with the result of this person's newest run of it.
     * Null when the person may not read it.
     *
     * @return array<string, mixed>|null
     */
    public function detail(string $userId, string $id): ?array
    {
        $r = DB::table('routines')->where('id', $id)->whereNull('deleted_at')->first();
        $owners = app(RoutineOwners::class);
        if (! $r || ! $owners->mayRead($userId, $r)) {
            return null;
        }
        // Only the person's own runs are shown. A run of another member may hold that member's own data.
        $last = DB::table('routine_runs')->where('routine_id', $r->id)->where('user_id', $userId)->orderByDesc('created_at')->first();

        return [
            'id' => (string) $r->id, 'name' => (string) $r->name, 'phrase' => $r->phrase, 'run_at' => $r->run_at,
            'days' => $r->days ? array_map('intval', explode(',', (string) $r->days)) : [], 'enabled' => (bool) $r->enabled,
            'repeat_minutes' => isset($r->repeat_minutes) ? ($r->repeat_minutes === null ? null : (int) $r->repeat_minutes) : null,
            'owner_kind' => RoutineOwners::kindOf($r), 'owner_id' => $r->owner_id ?? null,
            'hook' => ! empty($r->hook_hash) ? ['hint' => (string) $r->hook_hint] : null,
            'can_edit' => $owners->may($userId, $r),
            'steps' => array_map(fn ($s) => $s['kind'] === RoutineTools::KIND ? $s + ['tool_name' => RoutineTools::name((string) $s['tool'])] : $s, $this->steps($r)),
            'last_run' => $last ? $this->tools->runView($userId, $last) : null,
        ];
    }

    /** W-0755: the routine as the file a person exports, or null when the person may not read it. */
    public function export(string $userId, string $id): ?array
    {
        $r = DB::table('routines')->where('id', $id)->whereNull('deleted_at')->first();
        if (! $r || ! app(RoutineOwners::class)->mayRead($userId, $r)) {
            return null;
        }

        return RoutineFlow::export($r, $this->steps($r));
    }

    /**
     * The results of scheduled runs of the last few minutes that no room has read aloud yet.
     * Each is handed out once. A result older than the late window is never spoken.
     *
     * @return list<array{routine: string, said: string}>
     */
    public function unspoken(string $userId): array
    {
        $rows = DB::table('routine_runs as x')->join('routines as r', 'r.id', '=', 'x.routine_id')->where('x.user_id', $userId)->where('x.via', 'schedule')
            ->whereNull('x.spoken_at')->where('x.created_at', '>=', now()->subMinutes(self::LATE_MINUTES))->orderBy('x.created_at')->limit(5)->get(['x.id', 'x.said', 'r.name']);
        $out = [];
        foreach ($rows as $row) {
            // The mark is set only where it is still empty, so two rooms never read the same run.
            if (DB::table('routine_runs')->where('id', $row->id)->whereNull('spoken_at')->update(['spoken_at' => now()]) === 1) {
                $out[] = ['routine' => (string) $row->name, 'said' => (string) $row->said];
            }
        }

        return $out;
    }

    /**
     * The name for "is this the same name". Spoken words keep the letters a to z only, so a name in
     * another script (a template in the language of the person) is compared by its own letters.
     */
    private static function nameKey(string $name): string
    {
        return preg_match('/[^\x00-\x7F]/', $name) === 1 ? trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', mb_strtolower($name))) : self::spokenName($name);
    }

    /** A routine name as spoken: lower case, no punctuation, and no "my", "the" or "routine" around it. */
    public static function spokenName(string $name): string
    {
        $lex = \App\Services\Assistant\Voice\CommandWords::current();

        return $lex->withoutTail('routine_name_tail', $lex->withoutLead('routine_name_lead', SpokenTasks::words($name)));
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function enabled(string $userId): \Illuminate\Support\Collection
    {
        return DB::table('routines')->where('user_id', $userId)->whereNull('deleted_at')->where('enabled', true)->orderBy('name')->limit(self::MAX_PER_PERSON)->get();
    }

    /** @return list<array<string, mixed>> the stored steps that this node still knows, each with an id */
    private function steps(object $routine): array
    {
        return RoutineFlow::load((string) $routine->steps);
    }

    private function zone(string $tz): string
    {
        return $tz !== '' && in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : (string) config('app.timezone');
    }

    /** One step of a fixed kind, as the words to say. Steps\FixedStep calls this. */
    public function fixed(string $userId, array $step, string $tz): string
    {
        return $this->step($userId, $step, $tz);
    }

    /** One step, as the words to say. */
    private function step(string $userId, array $step, string $tz): string
    {
        $text = trim((string) ($step['text'] ?? ''));

        return match ($step['kind']) {
            'say' => $text.(preg_match('/[.!?]$/', $text) ? '' : '.'),
            'events' => $this->events($userId, $tz),
            'tasks_due' => app(\App\Services\Assistant\AssistantAccess::class)->refusal($userId, 'tasks', 'read', 'routine') ?? app(SpokenTasks::class)->due($userId, 'today', $tz),
            'mail_count' => $this->mail($userId),
            'add_task' => app(\App\Services\Assistant\AssistantAccess::class)->refusal($userId, 'tasks', 'write', 'routine') ?? app(SpokenTasks::class)->add($userId, $text, $tz),
            'scene' => $this->scene($userId, $text),
            default => '',
        };
    }

    /** What is still to come today on the person's own calendars and the calendars shared with them. */
    private function events(string $userId, string $tz): string
    {
        // A routine speaks through the assistant, so the assistant permission check decides what it may read.
        $access = app(\App\Services\Assistant\AssistantAccess::class);
        if (($no = $access->refusal($userId, 'calendar', 'read', 'routine')) !== null) {
            return $no;
        }
        $in = $access->households($userId, 'household_calendar');
        // Lane audience-rings: the audience class (W-0504) says which calendars those households let the person see.
        $shared = $in === [] ? [] : app(\App\Services\Sharing\Audience::class)->readable($userId, 'calendar', $in);
        $rows = DB::table('personal_events')->where(fn ($w) => $w->where('user_id', $userId)->orWhereIn('calendar_id', $shared))->whereNull('deleted_at')->where('status', '!=', 'cancelled')
            ->where('starts_at', '>=', now()->utc()->format('Y-m-d H:i:s'))->where('starts_at', '<=', now($tz)->endOfDay()->utc()->format('Y-m-d H:i:s'))
            ->orderBy('starts_at')->limit(6)->get(['title', 'starts_at']);
        if ($rows->isEmpty()) {
            return __('Nothing else is on your calendar today.');
        }
        $list = $rows->map(fn ($e) => __(':title at :time', ['title' => $e->title, 'time' => \App\Support\SpokenTime::time(Carbon::parse((string) $e->starts_at, 'UTC')->setTimezone($tz))]))->pipe(ReaderLanguage::list(...));

        return trans_choice('{1} Today you have :count thing on your calendar: :list.|[2,*] Today you have :count things on your calendar: :list.', $rows->count(), ['count' => $rows->count(), 'list' => $list]);
    }

    private function mail(string $userId): string
    {
        if (($no = app(\App\Services\Assistant\AssistantAccess::class)->refusal($userId, 'inbox', 'read', 'routine')) !== null) {
            return $no;
        }
        $n = DB::table('mail_messages')->where('user_id', $userId)->whereNull('deleted_at')->where('is_read', false)->count();

        return $n === 0 ? __('You have no unread mail.') : trans_choice('{1} You have :count unread message.|[2,*] You have :count unread messages.', $n, ['count' => $n]);
    }

    /** Starts one scene by its name in the person's own Home Assistant. Nothing else in the home is touched. */
    private function scene(string $userId, string $name): string
    {
        $client = $this->integrations->client($userId, 'home_assistant');
        if (! $client) {
            return __('Home Assistant is not connected, so the scene :name did not start.', ['name' => $name]);
        }
        try {
            $want = SpokenTasks::words($name);
            $hit = collect($client->get('/api/states')->json() ?? [])->first(function ($s) use ($want) {
                $id = (string) ($s['entity_id'] ?? '');

                return str_starts_with($id, 'scene.') && in_array($want, [SpokenTasks::words((string) ($s['attributes']['friendly_name'] ?? '')), SpokenTasks::words(str_replace('_', ' ', substr($id, 6)))], true);
            });
            if (! $hit) {
                return __('Home Assistant has no scene called :name.', ['name' => $name]);
            }

            return $client->post('/api/services/scene/turn_on', ['entity_id' => $hit['entity_id']])->successful() ? __('The scene :name is on.', ['name' => $name]) : __('Home Assistant refused the scene :name.', ['name' => $name]);
        } catch (\Throwable) {
            return __('Home Assistant did not answer.');
        }
    }
}
