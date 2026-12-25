<?php

namespace App\Services\Workouts;

use App\Services\Sharing\Audience;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane workout-model (W-0625, W-0627): workout programs.
 *
 * A program belongs to one person. It has days, and each day holds exercises in order with the
 * plan: sets, repetitions, weight or time, and the rest time. The owner writes and changes it.
 * Who else sees it is decided by App\Services\Sharing\Audience (kind "program"): the owner can
 * open it to a household, to named people, and the other rings Audience offers. A person who sees
 * a program can start it, copy it and export it. Only the owner changes or deletes it.
 *
 * Deleting a program sets deleted_at and removes its audience. Sessions keep their own copy of the
 * program name, the day name and each exercise name, so the history stays readable.
 *
 * The export file is JSON: {"format": "cga-workout-program", "version": 1, "program": {...}}.
 * An import reads the file as untrusted text. It takes only names, numbers and short text from
 * it, inside fixed bounds. No id in the file is ever used.
 *
 * Methods that change something return ['id' => ..., 'error' => null] when they succeed, or
 * ['id' => null, 'error' => one plain sentence] when they do not.
 */
class WorkoutPrograms
{
    public const FORMAT = 'cga-workout-program';

    public const VERSION = 1;

    /** The bounds of one program. An import outside them is refused. */
    public const MAX_DAYS = 14;

    public const MAX_EXERCISES_PER_DAY = 30;

    /** The most rounds of one day: the list of exercises is done this many times at most. */
    public const MAX_ROUNDS = 20;

    public const MAX_IMPORT_BYTES = 65536;

    /** The most programs one person owns, and the most rows one list read takes. */
    public const MAX_OWN = 200;

    private const LIST_LIMIT = 300;

    public function __construct(
        private readonly Audience $audience,
        private readonly ExerciseLibrary $library,
    ) {}

    public function ready(): bool
    {
        return Schema::hasTable('workout_programs') && Schema::hasTable('workout_program_days') && Schema::hasTable('workout_day_exercises');
    }

    // ── Reading ──────────────────────────────────────────────────────────────────────────────

    /**
     * The programs this person sees: their own and the ones other people opened to them.
     *
     * @return list<array{id: string, name: string, description: string, own: bool, owner: string, days: int, updated_at: string}>
     */
    public function visible(string $userId): array
    {
        if (! $this->ready()) {
            return [];
        }
        $shared = $this->audience->readable($userId, 'program');
        $rows = DB::table('workout_programs')->whereNull('deleted_at')
            ->where(fn ($w) => $w->where('user_id', $userId)->when($shared !== [], fn ($q) => $q->orWhereIn('id', $shared)))
            ->orderBy('name')->limit(self::LIST_LIMIT)->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $days = DB::table('workout_program_days')->whereIn('program_id', $rows->pluck('id')->all())
            ->selectRaw('program_id, COUNT(*) as n')->groupBy('program_id')->pluck('n', 'program_id');
        $names = $this->ownerNames($rows->pluck('user_id')->map(fn ($v) => (string) $v)->unique()->values()->all());

        return $rows->map(fn ($p) => [
            'id' => (string) $p->id,
            'name' => (string) $p->name,
            'description' => (string) $p->description,
            'own' => (string) $p->user_id === $userId,
            'owner' => (string) $p->user_id === $userId ? '' : ($names[(string) $p->user_id] ?? ''),
            'days' => (int) ($days[(string) $p->id] ?? 0),
            'updated_at' => (string) $p->updated_at,
        ])->all();
    }

    /** May this person see this program now? The owner always may. Others through Audience. */
    public function may(string $userId, string $id): bool
    {
        $row = $this->row($id);

        return $row !== null && ((string) $row->user_id === $userId || $this->audience->may($userId, 'program', $id));
    }

    /** The program row when it exists and is not deleted. */
    public function row(string $id): ?object
    {
        if (! $this->ready() || ! Str::isUuid($id)) {
            return null;
        }

        return DB::table('workout_programs')->where('id', $id)->whereNull('deleted_at')->first();
    }

    /**
     * One program with its days and their exercises, for a person who may see it. Null otherwise.
     *
     * @return array<string, mixed>|null
     */
    public function get(string $userId, string $id): ?array
    {
        $row = $this->row($id);
        if ($row === null || ! ((string) $row->user_id === $userId || $this->audience->may($userId, 'program', $id))) {
            return null;
        }
        $days = DB::table('workout_program_days')->where('program_id', $id)->orderBy('position')->limit(self::MAX_DAYS)->get();
        $items = $days->isEmpty() ? collect() : DB::table('workout_day_exercises')->whereIn('day_id', $days->pluck('id')->all())
            ->orderBy('position')->limit(self::MAX_DAYS * self::MAX_EXERCISES_PER_DAY)->get()->groupBy('day_id');
        $own = (string) $row->user_id === $userId;

        return [
            'id' => (string) $row->id,
            'name' => (string) $row->name,
            'description' => (string) $row->description,
            'own' => $own,
            'owner' => $own ? '' : ($this->ownerNames([(string) $row->user_id])[(string) $row->user_id] ?? ''),
            'days' => $days->map(fn ($d) => [
                'id' => (string) $d->id,
                'name' => (string) $d->name,
                'rounds' => self::roundsOf($d),
                'exercises' => ($items[(string) $d->id] ?? collect())->map(fn ($e) => [
                    'id' => (string) $e->id,
                    'exercise_id' => $e->exercise_id !== null ? (string) $e->exercise_id : null,
                    'name' => ExerciseCatalogue::shown((string) $e->exercise_name),
                    'sets' => (int) $e->sets,
                    'reps' => $e->reps !== null ? (int) $e->reps : null,
                    'weight_kg' => $e->weight_kg !== null ? (float) $e->weight_kg : null,
                    'seconds' => $e->seconds !== null ? (int) $e->seconds : null,
                    'rest_seconds' => $e->rest_seconds !== null ? (int) $e->rest_seconds : null,
                    'note' => (string) $e->note,
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    // ── Writing ──────────────────────────────────────────────────────────────────────────────

    /**
     * Writes a program by hand. With $id, the owner replaces the program's name, description and
     * days. Without, a new program is made for the person.
     *
     * Each exercise names an entry of the library by exercise_id (an entry the person reads), or
     * gives a name. A name that matches an entry the person reads is linked to that entry.
     *
     * @return array{id: ?string, error: ?string}
     */
    public function save(string $userId, array $data, ?string $id = null): array
    {
        if (! $this->ready()) {
            return ['id' => null, 'error' => __('Workouts are not set up on this box yet.')];
        }
        if ($id !== null) {
            $row = $this->row($id);
            if ($row === null || (string) $row->user_id !== $userId) {
                return ['id' => null, 'error' => __('You can change only the programs you own.')];
            }
        } elseif ($this->ownCount($userId) >= self::MAX_OWN) {
            return ['id' => null, 'error' => __('You have the most programs one person can keep. Delete one first.')];
        }
        [$clean, $error] = $this->shapeInput($userId, $data, false);
        if ($error !== null) {
            return ['id' => null, 'error' => $error];
        }

        return ['id' => $this->write($userId, $clean, $id), 'error' => null];
    }

    /** Makes a copy of a program the person sees. The copy is the person's own and private. */
    public function copy(string $userId, string $id): array
    {
        $program = $this->get($userId, $id);
        if ($program === null) {
            return ['id' => null, 'error' => __('That program was not found.')];
        }
        $program['name'] = mb_substr(__(':name (copy)', ['name' => $program['name']]), 0, 120);
        // An entry the copier cannot read (the owner's own entry) is kept by its name only.
        foreach ($program['days'] as $d => $day) {
            foreach ($day['exercises'] as $i => $e) {
                if ($e['exercise_id'] !== null && $this->library->row($userId, $e['exercise_id']) === null) {
                    $program['days'][$d]['exercises'][$i]['exercise_id'] = null;
                }
            }
        }

        return $this->save($userId, $program);
    }

    /** The most households of the owner whose members are told of a change to a shared program. */
    private const TOLD_HOUSEHOLDS = 10;

    /**
     * The people whose open screens load the programs again after a change to this program
     * (W-0627): the owner, and for a program that is open to anyone (or with $shared, one whose
     * audience just changed) the active members of the owner's households and the named people.
     * The feed row carries no content, and each person's own read decides what that person sees,
     * so a member who lost sight of the program loads a list without it. Bounded. Ids only.
     *
     * @return list<string>
     */
    public function screens(string $ownerId, string $id, bool $shared = false): array
    {
        $ids = [$ownerId];
        $rings = $this->audience->rings('program', $id);
        if ($rings === [] && ! $shared) {
            return $ids;
        }
        foreach ($rings as $ring) {
            if ($ring['ring'] === 'people' && $ring['ring_id'] !== null) {
                $ids[] = $ring['ring_id'];
            }
        }
        $feed = app(\App\Services\Personal\ChangeFeed::class);
        foreach (array_slice($this->audience->households($ownerId), 0, self::TOLD_HOUSEHOLDS) as $household) {
            array_push($ids, ...$feed->householdMembers($household));
        }

        return array_values(array_unique($ids));
    }

    /** True when this person owns this program. */
    public function owns(string $userId, string $id): bool
    {
        $row = $this->row($id);

        return $row !== null && (string) $row->user_id === $userId;
    }

    /** The owner deletes a program. Past sessions and their sets stay readable. */
    public function delete(string $userId, string $id): ?string
    {
        $row = $this->row($id);
        if ($row === null || (string) $row->user_id !== $userId) {
            return __('You can delete only the programs you own.');
        }
        DB::table('workout_programs')->where('id', $id)->update(['deleted_at' => now(), 'updated_at' => now()]);
        $this->audience->forget('program', $id);

        return null;
    }

    // ── The file ─────────────────────────────────────────────────────────────────────────────

    /**
     * The export of a program the person sees, as an array ready to write as JSON. Null when the
     * person may not see it. The file carries names and numbers only, and no id.
     *
     * @return array<string, mixed>|null
     */
    public function export(string $userId, string $id): ?array
    {
        $program = $this->get($userId, $id);
        if ($program === null) {
            return null;
        }
        $entries = [];
        foreach ($program['days'] as $day) {
            foreach ($day['exercises'] as $e) {
                if ($e['exercise_id'] !== null) {
                    $entries[$e['exercise_id']] = true;
                }
            }
        }
        $facts = $entries === [] ? collect() : DB::table('workout_exercises')->whereIn('id', array_keys($entries))->get(['id', 'muscles', 'equipment', 'measure'])->keyBy('id');

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'program' => [
                'name' => $program['name'],
                'description' => $program['description'],
                'days' => array_map(fn ($day) => [
                    'name' => $day['name'],
                    'rounds' => $day['rounds'] ?? 1,
                    'exercises' => array_map(function ($e) use ($facts) {
                        $fact = $e['exercise_id'] !== null ? ($facts[$e['exercise_id']] ?? null) : null;

                        return [
                            // The file holds the library's own name, so any box in any language finds the entry.
                            'name' => ExerciseCatalogue::stored($e['name']),
                            'muscles' => $fact !== null ? (string) $fact->muscles : '',
                            'equipment' => $fact !== null ? (string) $fact->equipment : '',
                            'measure' => $fact !== null ? (string) $fact->measure : 'reps',
                            'sets' => $e['sets'],
                            'reps' => $e['reps'],
                            'weight_kg' => $e['weight_kg'],
                            'seconds' => $e['seconds'],
                            'rest_seconds' => $e['rest_seconds'],
                            'note' => $e['note'],
                        ];
                    }, $day['exercises']),
                ], $program['days']),
            ],
        ];
    }

    /**
     * Reads an export file and makes a new private program for the person. The text is untrusted:
     * it is bounded in size, must name this format and a version this node reads, and every field
     * is checked. Ids in the file are ignored. An exercise name that matches an entry the person
     * reads is linked to it. Another name becomes one of the person's own entries, while the person
     * has room for more; otherwise the name is kept without an entry.
     *
     * @return array{id: ?string, error: ?string}
     */
    public function import(string $userId, string $text): array
    {
        if (! $this->ready()) {
            return ['id' => null, 'error' => __('Workouts are not set up on this box yet.')];
        }
        if (strlen($text) > self::MAX_IMPORT_BYTES) {
            return ['id' => null, 'error' => __('That file is too large for a program.')];
        }
        if ($this->ownCount($userId) >= self::MAX_OWN) {
            return ['id' => null, 'error' => __('You have the most programs one person can keep. Delete one first.')];
        }
        try {
            $doc = json_decode($text, true, 12, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['id' => null, 'error' => __('That file is not a program file.')];
        }
        if (! is_array($doc) || ($doc['format'] ?? null) !== self::FORMAT || ! is_array($doc['program'] ?? null)) {
            return ['id' => null, 'error' => __('That file is not a program file.')];
        }
        if (! is_int($doc['version'] ?? null) || $doc['version'] < 1 || $doc['version'] > self::VERSION) {
            return ['id' => null, 'error' => __('That program file was made by a newer version. This box cannot read it.')];
        }
        // One transaction: a file refused part way leaves no new exercise entries behind.
        try {
            return DB::transaction(function () use ($userId, $doc) {
                [$clean, $error] = $this->shapeInput($userId, $doc['program'], true);
                if ($error !== null) {
                    throw new \DomainException($error);
                }

                return ['id' => $this->write($userId, $clean, null), 'error' => null];
            });
        } catch (\DomainException $e) {
            return ['id' => null, 'error' => $e->getMessage()];
        }
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    /**
     * Checks and cuts the fields of a program. With $fromFile, any exercise_id is ignored and a
     * name that is not in the library becomes the person's own entry.
     *
     * @return array{0: array<string, mixed>, 1: ?string}
     */
    private function shapeInput(string $userId, array $data, bool $fromFile): array
    {
        $text = fn ($v, int $max) => mb_substr(trim(preg_replace('/\s+/u', ' ', is_string($v) || is_int($v) || is_float($v) ? (string) $v : '') ?? ''), 0, $max);
        $name = $text($data['name'] ?? '', 120);
        if ($name === '') {
            return [[], __('Give the program a name.')];
        }
        $days = $data['days'] ?? [];
        if (! is_array($days) || ! array_is_list($days) || count($days) < 1) {
            return [[], __('A program needs at least one day.')];
        }
        if (count($days) > self::MAX_DAYS) {
            return [[], trans_choice('{1} A program can have at most :max_days day.|[2,*] A program can have at most :max_days days.', self::MAX_DAYS, ['max_days' => self::MAX_DAYS])];
        }
        $made = [];
        $outDays = [];
        foreach ($days as $i => $day) {
            if (! is_array($day)) {
                return [[], __('A day of the program is not readable.')];
            }
            $dayName = $text($day['name'] ?? '', 80);
            $dayName = $dayName === '' ? __('Day :number', ['number' => $i + 1]) : $dayName;
            [$rounds, $badRounds] = self::number($day['rounds'] ?? 1, 1, self::MAX_ROUNDS, false, __('Rounds'));
            if ($badRounds !== null) {
                return [[], $dayName.': '.$badRounds];
            }
            $list = $day['exercises'] ?? [];
            if (! is_array($list) || ! array_is_list($list)) {
                return [[], __('The exercises of ":day_name" are not readable.', ['day_name' => $dayName])];
            }
            if (count($list) > self::MAX_EXERCISES_PER_DAY) {
                return [[], trans_choice('{1} A day can have at most :max_exercises_per_day exercise.|[2,*] A day can have at most :max_exercises_per_day exercises.', self::MAX_EXERCISES_PER_DAY, ['max_exercises_per_day' => self::MAX_EXERCISES_PER_DAY])];
            }
            $outList = [];
            foreach ($list as $e) {
                if (! is_array($e)) {
                    return [[], __('An exercise of ":day_name" is not readable.', ['day_name' => $dayName])];
                }
                $entry = null;
                // An id the person cannot read (an entry they removed, or another person's own entry)
                // is dropped. The row keeps its name, so a program that used a removed entry still saves.
                if (! $fromFile && isset($e['exercise_id']) && is_string($e['exercise_id']) && $e['exercise_id'] !== '') {
                    $entry = $this->library->row($userId, $e['exercise_id']);
                }
                $exName = $entry !== null ? (string) $entry->name : ExerciseCatalogue::stored($text($e['name'] ?? '', 120));
                if ($exName === '') {
                    return [[], __('Each exercise of ":day_name" needs a name.', ['day_name' => $dayName])];
                }
                [$sets, $e1] = self::number($e['sets'] ?? 1, 1, 20, false, __('Sets'));
                [$reps, $e2] = self::number($e['reps'] ?? null, 0, 1000, true, __('Repetitions'));
                [$weight, $e3] = self::number($e['weight_kg'] ?? null, 0, 1000, true, __('Weight'), true);
                [$seconds, $e4] = self::number($e['seconds'] ?? null, 0, 86400, true, __('Time'));
                [$rest, $e5] = self::number($e['rest_seconds'] ?? null, 0, 3600, true, __('Rest time'));
                $bad = $e1 ?? $e2 ?? $e3 ?? $e4 ?? $e5;
                if ($bad !== null) {
                    return [[], ExerciseCatalogue::shown($exName).': '.$bad];
                }
                if ($entry === null) {
                    $entry = $this->library->findByName($userId, $exName);
                }
                if ($entry === null && $fromFile) {
                    $key = mb_strtolower($exName);
                    if (! array_key_exists($key, $made)) {
                        $made[$key] = $this->library->save($userId, ['name' => $exName] + array_intersect_key($e, array_flip(['muscles', 'equipment', 'measure'])))['id'];
                    }
                    $entryId = $made[$key];
                } else {
                    $entryId = $entry !== null ? (string) $entry->id : null;
                }
                $outList[] = ['exercise_id' => $entryId, 'exercise_name' => $exName, 'sets' => (int) $sets, 'reps' => $reps, 'weight_kg' => $weight,
                    'seconds' => $seconds, 'rest_seconds' => $rest, 'note' => $text($e['note'] ?? '', 200)];
            }
            $outDays[] = ['name' => $dayName, 'rounds' => (int) $rounds, 'exercises' => $outList];
        }

        return [['name' => $name, 'description' => $text($data['description'] ?? '', 600), 'days' => $outDays], null];
    }

    /**
     * A number inside its bounds. Null is allowed when $nullable. Text such as "12" is read.
     *
     * @return array{0: int|float|null, 1: ?string}
     */
    private static function number(mixed $v, int $min, int $max, bool $nullable, string $what, bool $decimal = false): array
    {
        if ($v === null || $v === '') {
            return $nullable ? [null, null] : [null, __(':field: give a number.', ['field' => $what])];
        }
        if (is_bool($v) || ! is_numeric($v)) {
            return [null, __(':field: this must be a number.', ['field' => $what])];
        }
        $n = $decimal ? round((float) $v, 2) : (float) $v;
        if (! $decimal && floor($n) !== $n) {
            return [null, __(':field: this must be a whole number.', ['field' => $what])];
        }
        if ($n < $min || $n > $max) {
            return [null, __(':field: this must be from :min to :max.', ['field' => $what, 'min' => $min, 'max' => $max])];
        }

        return [$decimal ? $n : (int) $n, null];
    }

    /** Writes a checked program. Replaces the days of an existing one. Returns the id. */
    private function write(string $userId, array $clean, ?string $id): string
    {
        return DB::transaction(function () use ($userId, $clean, $id) {
            $now = now();
            if ($id === null) {
                $id = (string) Str::uuid();
                DB::table('workout_programs')->insert(['id' => $id, 'user_id' => $userId, 'name' => $clean['name'], 'description' => $clean['description'], 'created_at' => $now, 'updated_at' => $now]);
            } else {
                DB::table('workout_programs')->where('id', $id)->update(['name' => $clean['name'], 'description' => $clean['description'], 'updated_at' => $now]);
                $old = DB::table('workout_program_days')->where('program_id', $id)->pluck('id')->all();
                if ($old !== []) {
                    DB::table('workout_day_exercises')->whereIn('day_id', $old)->delete();
                    DB::table('workout_program_days')->whereIn('id', $old)->delete();
                }
            }
            // A node that has not run the rounds migration yet keeps every day at one round.
            $hasRounds = Schema::hasColumn('workout_program_days', 'rounds');
            foreach ($clean['days'] as $d => $day) {
                $dayId = (string) Str::uuid();
                DB::table('workout_program_days')->insert(['id' => $dayId, 'program_id' => $id, 'position' => $d, 'name' => $day['name'], 'created_at' => $now, 'updated_at' => $now]
                    + ($hasRounds ? ['rounds' => max(1, (int) ($day['rounds'] ?? 1))] : []));
                foreach ($day['exercises'] as $p => $e) {
                    DB::table('workout_day_exercises')->insert($e + ['id' => (string) Str::uuid(), 'day_id' => $dayId, 'position' => $p, 'created_at' => $now, 'updated_at' => $now]);
                }
            }

            return $id;
        });
    }

    /** The rounds of a day row: how many times its list of exercises is done. One when the row gives none. */
    public static function roundsOf(?object $day): int
    {
        return max(1, min(self::MAX_ROUNDS, (int) ($day->rounds ?? 1)));
    }

    private function ownCount(string $userId): int
    {
        return DB::table('workout_programs')->where('user_id', $userId)->whereNull('deleted_at')->count();
    }

    /**
     * The names of the owners, read by their keys. The users table is never scanned.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function ownerNames(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('users')->whereIn('id', $ids)->get(['id', 'name', 'display_name']) as $u) {
            $out[(string) $u->id] = (string) (($u->display_name ?? null) ?: $u->name);
        }

        return $out;
    }
}
