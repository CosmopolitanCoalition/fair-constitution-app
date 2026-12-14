<?php

namespace App\Services\Routines;

use App\Services\Assistant\SpokenTasks;
use App\Services\Integrations\Integrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Routines a person owns: a named list of steps from a fixed safe set.
 *
 * A routine runs by voice, by a button, or at a time of day. Every run loads the routine by its
 * id together with its owner, so one person's routine never runs for another person. A step only
 * reads the owner's own data, says a line, adds a task for the owner, or starts a scene in the
 * owner's own Home Assistant. No step of these kinds sends a message or spends money.
 *
 * A step may also call a tool of the assistant (W-0601, RoutineTools). Such a step runs as the owner,
 * with the owner's roles and switches of that moment. A step that changes something waits for the
 * owner's approval, unless the owner approved that exact step in advance and the tool allows that.
 * A run has a bounded time, and each step of a run gets one record.
 */
class Routines
{
    /** The kinds of step, in the order the page offers them. A kind marked true needs words from the person. */
    public const KINDS = ['say' => true, 'events' => false, 'tasks_due' => false, 'mail_count' => false, 'add_task' => true, 'scene' => true];

    public const MAX_STEPS = 12;

    public const MAX_PER_PERSON = 50;

    /** How long after its time of day a routine may still start, in minutes. A routine made later in the day waits for tomorrow. */
    private const LATE_MINUTES = 10;

    /** How many routines one pass of the clock reads at a time. */
    private const BATCH = 200;

    /** The cache key of the mark a run holds while it goes on after an approval. */
    private const RESUMING = 'routines:resuming:';

    public function __construct(private readonly Integrations $integrations, private readonly RoutineTools $tools) {}

    /** @return list<array<string, mixed>> the person's routines, as the page shows them */
    public function list(string $userId): array
    {
        return DB::table('routines')->where('user_id', $userId)->whereNull('deleted_at')->orderBy('name')->limit(self::MAX_PER_PERSON)->get()
            ->map(function ($r) use ($userId) {
                // The newest run of this routine: what it said, and the outcome of each step.
                $last = DB::table('routine_runs')->where('routine_id', $r->id)->orderByDesc('created_at')->first();

                return [
                    'id' => (string) $r->id, 'name' => $r->name, 'phrase' => $r->phrase,
                    // A tool step also carries the name of its tool, for the page to show.
                    'steps' => array_map(fn ($s) => $s['kind'] === RoutineTools::KIND ? $s + ['tool_name' => RoutineTools::name((string) $s['tool'])] : $s, $this->steps($r)),
                    'run_at' => $r->run_at, 'days' => $r->days ? array_map('intval', explode(',', (string) $r->days)) : [],
                    'enabled' => (bool) $r->enabled, 'last_run_at' => $r->last_run_at,
                    'last_said' => $last->said ?? null,
                    'last_run' => $last ? $this->tools->runView($userId, $last) : null,
                ];
            })->values()->all();
    }

    /**
     * Makes a routine, or changes the one with the given id. Returns a sentence when it cannot be saved, or null.
     *
     * @param  array{name: string, phrase?: ?string, steps: list<array{kind: string, text?: ?string}>, run_at?: ?string, days?: list<int>, enabled?: bool}  $d
     */
    public function save(string $userId, ?string $id, array $d): ?string
    {
        $name = trim((string) $d['name']);
        if (SpokenTasks::words($name) === '') {
            return 'Give the routine a name with letters or numbers.';
        }
        $steps = [];
        foreach ($d['steps'] as $s) {
            $kind = (string) ($s['kind'] ?? '');
            if ($kind === RoutineTools::KIND) {
                // A step that calls a tool: the tool, its fixed values and the advance approval are checked.
                $clean = $this->tools->clean($userId, $s);
                if (is_string($clean)) {
                    return $clean;
                }
                $steps[] = $clean;

                continue;
            }
            if (! isset(self::KINDS[$kind])) {
                return 'One step is not a kind this node knows.';
            }
            $text = trim((string) ($s['text'] ?? ''));
            if (self::KINDS[$kind] && $text === '') {
                return 'One step needs words. Fill it in or remove it.';
            }
            $steps[] = self::KINDS[$kind] ? ['kind' => $kind, 'text' => mb_substr($text, 0, 300)] : ['kind' => $kind];
        }
        if ($steps === [] || count($steps) > self::MAX_STEPS) {
            return 'A routine has between 1 and '.self::MAX_STEPS.' steps.';
        }
        $phrase = SpokenTasks::words((string) ($d['phrase'] ?? ''));
        $others = DB::table('routines')->where('user_id', $userId)->whereNull('deleted_at')->when($id, fn ($q) => $q->where('id', '!=', $id))->get(['name', 'phrase']);
        if ($id === null && $others->count() >= self::MAX_PER_PERSON) {
            return 'You have the most routines this node keeps for one person.';
        }
        if ($others->contains(fn ($o) => self::spokenName((string) $o->name) === self::spokenName($name))) {
            return 'You already have a routine with that name.';
        }
        if ($phrase !== '' && $others->contains(fn ($o) => (string) $o->phrase === $phrase)) {
            return 'Another routine of yours already starts with those words.';
        }
        $days = array_values(array_unique(array_filter(array_map('intval', $d['days'] ?? []), fn ($n) => $n >= 1 && $n <= 7)));
        sort($days);
        $row = [
            'name' => mb_substr($name, 0, 80), 'phrase' => $phrase !== '' ? mb_substr($phrase, 0, 80) : null, 'steps' => json_encode($steps, JSON_UNESCAPED_UNICODE),
            'run_at' => ($d['run_at'] ?? null) ?: null, 'days' => $days !== [] && count($days) < 7 ? implode(',', $days) : null,
            'enabled' => (bool) ($d['enabled'] ?? true), 'updated_at' => now(),
        ];
        if ($id === null) {
            DB::table('routines')->insert($row + ['id' => (string) Str::uuid(), 'user_id' => $userId, 'created_at' => now()]);

            return null;
        }
        // A changed time of day may run again today, so the day mark is cleared with it.
        $old = DB::table('routines')->where('id', $id)->where('user_id', $userId)->whereNull('deleted_at')->first(['run_at']);
        if (! $old) {
            return 'That routine is gone.';
        }
        DB::table('routines')->where('id', $id)->where('user_id', $userId)->update($row + ($old->run_at !== $row['run_at'] ? ['last_run_on' => null] : []));

        return null;
    }

    public function delete(string $userId, string $id): bool
    {
        return DB::table('routines')->where('id', $id)->where('user_id', $userId)->whereNull('deleted_at')->update(['deleted_at' => now(), 'updated_at' => now()]) === 1;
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
     * Runs one routine of this person, step by step in order, and returns the words to say.
     * Returns null when the person has no such routine. The run is written down, with one record
     * for each step. A run that reaches a step that needs the owner's approval stops there and waits.
     */
    public function run(string $userId, string $routineId, string $via, ?string $tz = null): ?string
    {
        $r = DB::table('routines')->where('id', $routineId)->where('user_id', $userId)->whereNull('deleted_at')->first();
        if (! $r) {
            return null;
        }
        $tz = $this->zone($tz ?? (string) DB::table('users')->where('id', $userId)->value('timezone'));
        $out = $this->walk($userId, $r, $this->steps($r), 0, $tz);
        $text = $out['said'] === [] ? 'Done.' : implode(' ', $out['said']);
        $runId = (string) Str::uuid();
        DB::table('routine_runs')->insert(['id' => $runId, 'routine_id' => $r->id, 'user_id' => $userId, 'via' => $via, 'said' => $text, 'created_at' => now()] + $this->runState($out));
        $this->tools->record($runId, $userId, $out['records']);
        DB::table('routines')->where('id', $r->id)->update(['last_run_at' => now()]);

        return $text;
    }

    /**
     * Goes on with the runs that wait for an approval, once the owner decided or the request ran out.
     * With a person, only that person's runs. Called each minute by the clock, and by the page.
     * Returns how many runs moved on.
     */
    public function resumeWaiting(?string $userId = null): int
    {
        if (! $this->tools->ready()) {
            return 0;
        }
        $rows = DB::table('routine_runs')->where('status', 'waiting')->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->orderBy('created_at')->limit(self::BATCH)->get(['id', 'routine_id', 'user_id', 'said', 'waiting_approval_id', 'steps_left', 'step_offset']);
        $moved = 0;
        foreach ($rows as $run) {
            try {
                $moved += $this->resume($run) ? 1 : 0;
            } catch (\Throwable) {
                // One run that cannot go on is closed, so it never holds up the runs after it.
                $this->close($run);
            }
        }
        // A run whose process ended in the middle of going on is closed. Its approved step is never run a second time.
        $stuck = DB::table('routine_runs')->where('status', 'resuming')->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->orderBy('created_at')->limit(self::BATCH)->get(['id', 'step_offset']);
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
        try {
            DB::table('routine_runs')->where('id', $run->id)->whereIn('status', ['waiting', 'resuming'])
                ->update(['status' => 'stopped', 'waiting_approval_id' => null, 'steps_left' => null]);
            $this->tools->settle((string) $run->id, (int) $run->step_offset, 'failed', 'interrupted', 'The routine stopped at this step. It did not finish.');
        } catch (\Throwable) {
            // The next pass of the clock tries again.
        }
    }

    /**
     * The owner decides the approval request one of their runs waits for, from the routines page.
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

    /** One waiting run goes on, or ends, by the state of its approval request. False while the request is still open. */
    private function resume(object $run): bool
    {
        $userId = (string) $run->user_id;
        $a = DB::table('assistant_approvals')->where('id', $run->waiting_approval_id)->where('user_id', $userId)->first();
        $state = ! $a ? 'expired' : ((string) $a->status === 'pending' ? (now()->greaterThan($a->expires_at) ? 'expired' : 'pending') : (string) $a->status);
        if ($state === 'pending') {
            return false;
        }
        // The mark tells the clock that this run is going on now. A run in that state with no mark was left by a process that ended.
        Cache::put(self::RESUMING.$run->id, true, 300);
        // The run is claimed in one update, so two callers never go on with it twice.
        if (DB::table('routine_runs')->where('id', $run->id)->where('status', 'waiting')->update(['status' => 'resuming']) !== 1) {
            return false;
        }
        $left = json_decode((string) $run->steps_left, true);
        $left = is_array($left) ? array_values($left) : [];
        $offset = (int) $run->step_offset;
        $first = $left[0] ?? null;
        $r = DB::table('routines')->where('id', $run->routine_id)->where('user_id', $userId)->whereNull('deleted_at')->first();
        $out = ['said' => [], 'records' => [], 'status' => 'done', 'waiting' => null];
        if ($state === 'approved' && $r && is_array($first)) {
            // Another screen may have run the approved tool already. Its answer is on the request.
            $text = trim((string) ($a->result ?? ''));
            $lost = $text === '' ? $this->tools->lost($userId, (string) ($first['tool'] ?? '')) : null;
            if ($lost !== null) {
                // The owner lost the tool between the request and the approval. The step is skipped.
                $this->tools->settle((string) $run->id, $offset, 'skipped', $lost['reason'], $lost['text']);
                $text = $lost['text'];
            } else {
                if ($text === '') {
                    // The same path a card uses: the approved request runs its tool once, checked again at this moment.
                    $ran = app(\App\Services\Assistant\AssistantService::class)->runApproved($userId, (string) $a->id);
                    $text = trim((string) ($ran ?? DB::table('assistant_approvals')->where('id', $a->id)->value('result')));
                }
                if ($text === '' && ! ($a->decided_at && now()->subMinutes(self::LATE_MINUTES)->greaterThan($a->decided_at))) {
                    // Another screen is running the tool at this moment. The run waits for its answer.
                    DB::table('routine_runs')->where('id', $run->id)->update(['status' => 'waiting']);

                    return false;
                }
                if ($text === '') {
                    // The answer never came. The step is closed, so the run does not wait for ever.
                    $text = 'Step '.($offset + 1).' was approved, but it gave no answer.';
                    $this->tools->settle((string) $run->id, $offset, 'failed', 'no-answer', $text);
                } else {
                    $this->tools->settle((string) $run->id, $offset, 'approved', null, $text);
                }
            }
            $tz = $this->zone((string) DB::table('users')->where('id', $userId)->value('timezone'));
            $out = $this->walk($userId, $r, array_slice($left, 1), $offset + 1, $tz);
            array_unshift($out['said'], $text);
        } else {
            [$outcome, $line] = match (true) {
                $state === 'rejected' => ['rejected', 'You said no to step '.($offset + 1).'. The routine stopped there.'],
                $state === 'approved' => ['failed', 'The routine was removed. It stopped at step '.($offset + 1).'.'],
                default => ['expired', 'Nobody approved step '.($offset + 1).' in time. The routine stopped there.'],
            };
            $this->tools->settle((string) $run->id, $offset, $outcome, $state === 'approved' ? 'routine-gone' : null, $line);
            $out['said'] = [$line];
            $out['status'] = $outcome === 'failed' ? 'stopped' : $outcome;
        }
        DB::table('routine_runs')->where('id', $run->id)->update(['said' => trim((string) $run->said.' '.implode(' ', $out['said']))] + $this->runState($out));
        $this->tools->record((string) $run->id, $userId, $out['records']);

        return true;
    }

    /**
     * Runs a list of steps in order and returns what was said and one record for each step.
     * It stops at a step that waits for approval, and when the time of the run is used up.
     * $offset is the place of the first of these steps in the routine.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return array{said: list<string>, records: list<array<string, mixed>>, status: string, waiting: ?array{approval: string, left: list<array<string, mixed>>, offset: int}}
     */
    private function walk(string $userId, object $routine, array $steps, int $offset, string $tz): array
    {
        // Lane connections-scopes (W-0509): the steps reach outside services with the named use "routines".
        // A use the person did not give is said once, with the permission it misses and the page.
        if (\App\Services\Credentials\ServiceUses::current() !== \App\Services\Credentials\ServiceUses::ROUTINES) {
            $walked = \App\Services\Credentials\ServiceUses::within(\App\Services\Credentials\ServiceUses::ROUTINES, fn () => $this->walk($userId, $routine, $steps, $offset, $tz), $no);
            if ($no !== null && ! in_array($no, $walked['said'], true)) {
                $walked['said'][] = $no;
            }

            return $walked;
        }
        $out = ['said' => [], 'records' => [], 'status' => 'done', 'waiting' => null];
        $steps = array_values($steps);
        $started = microtime(true);
        $slow = false;
        foreach ($steps as $i => $step) {
            $isTool = $step['kind'] === RoutineTools::KIND;
            $base = ['position' => $offset + $i, 'kind' => (string) $step['kind'], 'tool' => $isTool ? (string) ($step['tool'] ?? '') : null];
            // The run has a bounded time. When it is used up, or one step took too long, the steps that are left do not run.
            if ($i > 0 && ($slow || microtime(true) - $started >= RoutineTools::routineSeconds())) {
                if ($out['status'] !== 'timeout') {
                    $out['status'] = 'timeout';
                    $out['said'][] = 'The routine ran out of time. The steps that were left did not run.';
                }
                $out['records'][] = $base + ['outcome' => 'timeout', 'reason' => $slow ? 'step-too-slow' : 'routine-out-of-time', 'said' => '', 'ms' => 0];

                continue;
            }
            $before = microtime(true);
            try {
                $res = $isTool
                    ? $this->tools->step($userId, $routine, $step, $offset + $i)
                    : ['outcome' => 'ran', 'reason' => null, 'said' => trim($this->step($userId, $step, $tz)), 'approval' => null];
            } catch (\Throwable) {
                $res = ['outcome' => 'failed', 'reason' => 'error', 'said' => 'One step did not work.', 'approval' => null];
            }
            $ms = (int) round((microtime(true) - $before) * 1000);
            $out['records'][] = $base + ['outcome' => $res['outcome'], 'reason' => $res['reason'], 'said' => $res['said'], 'ms' => $ms, 'approval' => $res['approval']];
            if ($res['said'] !== '') {
                $out['said'][] = $res['said'];
            }
            if ($res['outcome'] === 'waiting') {
                $out['status'] = 'waiting';
                $out['waiting'] = ['approval' => (string) $res['approval'], 'left' => array_slice($steps, $i), 'offset' => $offset + $i];
                break;
            }
            $slow = $ms > RoutineTools::stepSeconds() * 1000;
        }

        return $out;
    }

    /**
     * The state columns of a run row, from the result of a walk. Empty on a node that has no state columns yet.
     *
     * @param  array<string, mixed>  $out
     * @return array<string, mixed>
     */
    private function runState(array $out): array
    {
        if (! $this->tools->ready()) {
            return [];
        }
        $w = $out['waiting'] ?? null;

        return ['status' => (string) $out['status'], 'waiting_approval_id' => $w['approval'] ?? null,
            'steps_left' => $w ? json_encode($w['left'], JSON_UNESCAPED_UNICODE) : null, 'step_offset' => $w['offset'] ?? 0];
    }

    /**
     * Starts every routine whose time of day has come, once per day each. Called each minute by the scheduler.
     * A routine is claimed for the day in one update before it runs, so two clocks never run it twice.
     * Returns how many routines ran.
     */
    public function runDue(?Carbon $now = null): int
    {
        $now ??= now();
        // The runs that waited for an approval go on first, once their request is decided or ran out.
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

        return $ran;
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

    /** A routine name as spoken: lower case, no punctuation, and no "my", "the" or "routine" around it. */
    public static function spokenName(string $name): string
    {
        return trim((string) preg_replace('/^(my|the) | routine$/', '', SpokenTasks::words($name)));
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function enabled(string $userId): \Illuminate\Support\Collection
    {
        return DB::table('routines')->where('user_id', $userId)->whereNull('deleted_at')->where('enabled', true)->orderBy('name')->limit(self::MAX_PER_PERSON)->get();
    }

    /** @return list<array<string, mixed>> the stored steps that this node still knows: a fixed kind, or a tool step */
    private function steps(object $routine): array
    {
        $steps = json_decode((string) $routine->steps, true);

        return array_values(array_filter(is_array($steps) ? $steps : [], fn ($s) => is_array($s)
            && (isset(self::KINDS[$s['kind'] ?? '']) || (($s['kind'] ?? '') === RoutineTools::KIND && is_string($s['tool'] ?? null)))));
    }

    private function zone(string $tz): string
    {
        return $tz !== '' && in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : (string) config('app.timezone');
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
            return 'Nothing else is on your calendar today.';
        }
        $list = $rows->map(fn ($e) => $e->title.' at '.Carbon::parse((string) $e->starts_at, 'UTC')->setTimezone($tz)->format('g:i A'))->implode(', ');

        return 'Today you have '.$rows->count().' '.Str::plural('thing', $rows->count()).' on your calendar: '.$list.'.';
    }

    private function mail(string $userId): string
    {
        if (($no = app(\App\Services\Assistant\AssistantAccess::class)->refusal($userId, 'inbox', 'read', 'routine')) !== null) {
            return $no;
        }
        $n = DB::table('mail_messages')->where('user_id', $userId)->whereNull('deleted_at')->where('is_read', false)->count();

        return $n === 0 ? 'You have no unread mail.' : 'You have '.$n.' unread '.Str::plural('message', $n).'.';
    }

    /** Starts one scene by its name in the person's own Home Assistant. Nothing else in the home is touched. */
    private function scene(string $userId, string $name): string
    {
        $client = $this->integrations->client($userId, 'home_assistant');
        if (! $client) {
            return 'Home Assistant is not connected, so the scene '.$name.' did not start.';
        }
        try {
            $want = SpokenTasks::words($name);
            $hit = collect($client->get('/api/states')->json() ?? [])->first(function ($s) use ($want) {
                $id = (string) ($s['entity_id'] ?? '');

                return str_starts_with($id, 'scene.') && in_array($want, [SpokenTasks::words((string) ($s['attributes']['friendly_name'] ?? '')), SpokenTasks::words(str_replace('_', ' ', substr($id, 6)))], true);
            });
            if (! $hit) {
                return 'Home Assistant has no scene called '.$name.'.';
            }

            return $client->post('/api/services/scene/turn_on', ['entity_id' => $hit['entity_id']])->successful() ? 'The scene '.$name.' is on.' : 'Home Assistant refused the scene '.$name.'.';
        } catch (\Throwable) {
            return 'Home Assistant did not answer.';
        }
    }
}
