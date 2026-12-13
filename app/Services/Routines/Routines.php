<?php

namespace App\Services\Routines;

use App\Services\Assistant\SpokenTasks;
use App\Services\Integrations\Integrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Routines a person owns: a named list of steps from a fixed safe set.
 *
 * A routine runs by voice, by a button, or at a time of day. Every run loads the routine by its
 * id together with its owner, so one person's routine never runs for another person. A step only
 * reads the owner's own data, says a line, adds a task for the owner, or starts a scene in the
 * owner's own Home Assistant. No step sends a message or spends money.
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

    public function __construct(private readonly Integrations $integrations) {}

    /** @return list<array<string, mixed>> the person's routines, as the page shows them */
    public function list(string $userId): array
    {
        return DB::table('routines')->where('user_id', $userId)->whereNull('deleted_at')->orderBy('name')->limit(self::MAX_PER_PERSON)->get()
            ->map(fn ($r) => [
                'id' => (string) $r->id, 'name' => $r->name, 'phrase' => $r->phrase, 'steps' => $this->steps($r),
                'run_at' => $r->run_at, 'days' => $r->days ? array_map('intval', explode(',', (string) $r->days)) : [],
                'enabled' => (bool) $r->enabled, 'last_run_at' => $r->last_run_at,
                'last_said' => DB::table('routine_runs')->where('routine_id', $r->id)->orderByDesc('created_at')->value('said'),
            ])->values()->all();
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
     * Returns null when the person has no such routine. The run is written down.
     */
    public function run(string $userId, string $routineId, string $via, ?string $tz = null): ?string
    {
        $r = DB::table('routines')->where('id', $routineId)->where('user_id', $userId)->whereNull('deleted_at')->first();
        if (! $r) {
            return null;
        }
        $tz = $this->zone($tz ?? (string) DB::table('users')->where('id', $userId)->value('timezone'));
        $said = [];
        foreach ($this->steps($r) as $step) {
            try {
                $line = trim($this->step($userId, $step, $tz));
            } catch (\Throwable) {
                $line = 'One step did not work.';
            }
            if ($line !== '') {
                $said[] = $line;
            }
        }
        $text = $said === [] ? 'Done.' : implode(' ', $said);
        DB::table('routine_runs')->insert(['id' => (string) Str::uuid(), 'routine_id' => $r->id, 'user_id' => $userId, 'via' => $via, 'said' => $text, 'created_at' => now()]);
        DB::table('routines')->where('id', $r->id)->update(['last_run_at' => now()]);

        return $text;
    }

    /**
     * Starts every routine whose time of day has come, once per day each. Called each minute by the scheduler.
     * A routine is claimed for the day in one update before it runs, so two clocks never run it twice.
     * Returns how many routines ran.
     */
    public function runDue(?Carbon $now = null): int
    {
        $now ??= now();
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

    /** @return list<array{kind: string, text?: string}> the stored steps that this node still knows */
    private function steps(object $routine): array
    {
        $steps = json_decode((string) $routine->steps, true);

        return array_values(array_filter(is_array($steps) ? $steps : [], fn ($s) => is_array($s) && isset(self::KINDS[$s['kind'] ?? ''])));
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
        $shared = $in === [] ? [] : DB::table('personal_calendars')->whereIn('household_id', $in)->pluck('id')->all();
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
