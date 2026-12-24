<?php

namespace App\Services\Workouts;

use App\Services\Timers\Timers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane workout-model (W-0625): workout sessions and their sets.
 *
 * A session is one run of one program day by one person. It is the person's own: nobody else
 * reads it, and sharing a program never shares the sessions of the people who start it. A person
 * can start a day of any program they see (their own, or one opened to them through Audience).
 *
 * A session keeps the program name and the day name, and each set keeps the exercise name, so
 * the history reads the same after the program or the exercise entry is deleted.
 *
 * States: running, done, stopped. A person has at most one running session. A new one does not
 * start while one runs (lane workout-mode, W-0628).
 *
 * Methods that change something return ['id' => ..., 'error' => null] when they succeed, or
 * ['id' => null, 'error' => one plain sentence] when they do not.
 */
class WorkoutSessions
{
    public const STATES = ['running', 'done', 'stopped'];

    /** The most sets one session records, and the most sessions one history read gives. */
    public const MAX_SETS = 500;

    public const HISTORY_LIMIT = 100;

    /** Lane workout-mode (W-0628): the sentence when a person starts a workout while one runs. */
    public const ONE_LIVE = 'You have a workout running. Resume it or end it first.';

    public function __construct(
        private readonly WorkoutPrograms $programs,
        private readonly ExerciseLibrary $library,
    ) {}

    public function ready(): bool
    {
        return Schema::hasTable('workout_sessions') && Schema::hasTable('workout_sets');
    }

    /**
     * Starts a session of one day of a program the person sees. With no program, a free session
     * starts with the name given.
     *
     * @return array{id: ?string, error: ?string}
     */
    public function start(string $userId, ?string $programId, ?string $dayId, string $freeName = ''): array
    {
        if (! $this->ready()) {
            return ['id' => null, 'error' => __('Workouts are not set up on this box yet.')];
        }
        $programName = '';
        $dayName = mb_substr(trim($freeName), 0, 80);
        if ($programId !== null) {
            $program = $this->programs->row($programId);
            if ($program === null || ! $this->programs->may($userId, $programId)) {
                return ['id' => null, 'error' => __('That program was not found.')];
            }
            $day = $dayId !== null && Str::isUuid($dayId)
                ? DB::table('workout_program_days')->where('id', $dayId)->where('program_id', $programId)->first()
                : DB::table('workout_program_days')->where('program_id', $programId)->orderBy('position')->first();
            if ($day === null) {
                return ['id' => null, 'error' => __('That day of the program was not found.')];
            }
            $programName = (string) $program->name;
            $dayName = (string) $day->name;
            $dayId = (string) $day->id;
        } else {
            $dayId = null;
            $dayName = $dayName === '' ? __('Workout') : $dayName;
        }
        $now = now();
        $id = (string) Str::uuid();
        // Lane workout-mode (W-0628): one live session per person. A second one does not start while
        // one runs: the person resumes it or ends it first.
        // Two screens that start at the same moment meet the unique index of running sessions: the second one is refused.
        try {
            $started = DB::transaction(function () use ($userId, $programId, $dayId, $programName, $dayName, $now, $id) {
                if (DB::table('workout_sessions')->where('user_id', $userId)->where('state', 'running')->exists()) {
                    return false;
                }
                DB::table('workout_sessions')->insert(['id' => $id, 'user_id' => $userId, 'program_id' => $programId, 'day_id' => $dayId,
                    'program_name' => $programName, 'day_name' => $dayName, 'state' => 'running', 'started_at' => $now, 'created_at' => $now, 'updated_at' => $now]);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            $started = false;
        }
        if (! $started) {
            return ['id' => null, 'error' => __(self::ONE_LIVE)];
        }

        return ['id' => $id, 'error' => null];
    }

    /**
     * Records one set in the person's running session. The exercise is an entry the person reads
     * (exercise_id) or a name. The set number counts the sets of that exercise in the session.
     *
     * @param  array{exercise_id?: mixed, name?: mixed, reps?: mixed, weight_kg?: mixed, seconds?: mixed}  $data
     * @return array{id: ?string, error: ?string}
     */
    public function recordSet(string $userId, string $sessionId, array $data): array
    {
        $session = $this->own($userId, $sessionId);
        if ($session === null) {
            return ['id' => null, 'error' => __('That workout was not found.')];
        }
        if ($session->state !== 'running') {
            return ['id' => null, 'error' => __('That workout has ended.')];
        }
        $entry = null;
        if (isset($data['exercise_id']) && $data['exercise_id'] !== '') {
            $entry = is_string($data['exercise_id']) ? $this->library->row($userId, $data['exercise_id']) : null;
            if ($entry === null) {
                return ['id' => null, 'error' => __('That exercise is not in your library.')];
            }
        }
        $name = $entry !== null ? (string) $entry->name : ExerciseCatalogue::stored(mb_substr(trim(is_string($data['name'] ?? null) ? $data['name'] : ''), 0, 120));
        if ($name === '') {
            return ['id' => null, 'error' => __('Name the exercise.')];
        }
        $reps = self::bounded($data['reps'] ?? null, 1000, false);
        $weight = self::bounded($data['weight_kg'] ?? null, 1000, true);
        $seconds = self::bounded($data['seconds'] ?? null, 86400, false);
        if ($reps === false || $weight === false || $seconds === false) {
            return ['id' => null, 'error' => __('Use numbers from 0 for the repetitions, the weight and the time.')];
        }
        $count = DB::table('workout_sets')->where('session_id', $sessionId)->count();
        if ($count >= self::MAX_SETS) {
            return ['id' => null, 'error' => __('This workout has the most sets one workout can hold.')];
        }
        $same = DB::table('workout_sets')->where('session_id', $sessionId)->where('exercise_name', $name)->count();
        $now = now();
        $id = (string) Str::uuid();
        DB::table('workout_sets')->insert(['id' => $id, 'session_id' => $sessionId, 'exercise_id' => $entry !== null ? (string) $entry->id : null,
            'exercise_name' => $name, 'position' => $count, 'set_number' => $same + 1, 'reps' => $reps, 'weight_kg' => $weight, 'seconds' => $seconds,
            'done_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('workout_sessions')->where('id', $sessionId)->update(['updated_at' => $now]);

        return ['id' => $id, 'error' => null];
    }

    /** Ends the person's running session as done or stopped. */
    public function finish(string $userId, string $sessionId, string $state = 'done'): ?string
    {
        $session = $this->own($userId, $sessionId);
        if ($session === null) {
            return __('That workout was not found.');
        }
        if ($session->state !== 'running') {
            return __('That workout has already ended.');
        }
        $state = in_array($state, ['done', 'stopped'], true) ? $state : 'done';
        DB::table('workout_sessions')->where('id', $sessionId)->update(['state' => $state, 'ended_at' => now(), 'updated_at' => now()]);
        $this->stopRest($userId, $session);

        return null;
    }

    /** The person deletes one of their own sessions and its sets. */
    public function delete(string $userId, string $sessionId): ?string
    {
        $session = $this->own($userId, $sessionId);
        if ($session === null) {
            return __('That workout was not found.');
        }
        $this->stopRest($userId, $session);
        DB::transaction(function () use ($sessionId) {
            DB::table('workout_sets')->where('session_id', $sessionId)->delete();
            DB::table('workout_sessions')->where('id', $sessionId)->delete();
        });

        return null;
    }

    /**
     * The person's own sessions, newest first, with the count of sets.
     *
     * @return list<array<string, mixed>>
     */
    public function history(string $userId, int $limit = 30): array
    {
        if (! $this->ready()) {
            return [];
        }
        $rows = DB::table('workout_sessions')->where('user_id', $userId)->orderByDesc('started_at')
            ->limit(max(1, min(self::HISTORY_LIMIT, $limit)))->get();
        $counts = $rows->isEmpty() ? collect() : DB::table('workout_sets')->whereIn('session_id', $rows->pluck('id')->all())
            ->selectRaw('session_id, COUNT(*) as n')->groupBy('session_id')->pluck('n', 'session_id');

        return $rows->map(fn ($s) => $this->shape($s) + ['sets' => (int) ($counts[(string) $s->id] ?? 0)])->all();
    }

    /**
     * One of the person's own sessions with its sets in order. Null for anybody else's session.
     *
     * @return array<string, mixed>|null
     */
    public function get(string $userId, string $sessionId): ?array
    {
        $session = $this->own($userId, $sessionId);
        if ($session === null) {
            return null;
        }
        $sets = DB::table('workout_sets')->where('session_id', $sessionId)->orderBy('position')->limit(self::MAX_SETS)->get();

        return $this->shape($session) + ['sets' => $sets->map(fn ($x) => [
            'id' => (string) $x->id,
            'exercise_id' => $x->exercise_id !== null ? (string) $x->exercise_id : null,
            'name' => ExerciseCatalogue::shown((string) $x->exercise_name),
            'set_number' => (int) $x->set_number,
            'reps' => $x->reps !== null ? (int) $x->reps : null,
            'weight_kg' => $x->weight_kg !== null ? (float) $x->weight_kg : null,
            'seconds' => $x->seconds !== null ? (int) $x->seconds : null,
            'done_at' => (string) $x->done_at,
        ])->all()];
    }

    /** The person's running session, or null. */
    public function running(string $userId): ?array
    {
        if (! $this->ready()) {
            return null;
        }
        $id = DB::table('workout_sessions')->where('user_id', $userId)->where('state', 'running')->orderByDesc('started_at')->value('id');

        return $id !== null ? $this->get($userId, (string) $id) : null;
    }

    /**
     * Lane workout-mode (W-0628): a workout that ends or is deleted from any page stops its rest
     * timer, so the "Rest" timer does not ring after the workout is over.
     */
    private function stopRest(string $userId, object $session): void
    {
        $timerId = $session->rest_timer_id ?? null;
        if ($timerId !== null && Timers::ready()) {
            app(Timers::class)->cancel($userId, (string) $timerId);
        }
    }

    /** A session row of this person. */
    private function own(string $userId, string $sessionId): ?object
    {
        if (! $this->ready() || ! Str::isUuid($sessionId)) {
            return null;
        }

        return DB::table('workout_sessions')->where('id', $sessionId)->where('user_id', $userId)->first();
    }

    private function shape(object $s): array
    {
        return [
            'id' => (string) $s->id,
            'program_id' => $s->program_id !== null ? (string) $s->program_id : null,
            'day_id' => $s->day_id !== null ? (string) $s->day_id : null,
            'program_name' => (string) $s->program_name,
            'day_name' => (string) $s->day_name,
            'state' => (string) $s->state,
            'started_at' => (string) $s->started_at,
            'ended_at' => $s->ended_at !== null ? (string) $s->ended_at : null,
        ];
    }

    /**
     * A number from 0 to $max, or null when none is given. False when the value is not such a number.
     */
    private static function bounded(mixed $v, int $max, bool $decimal): int|float|null|false
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_bool($v) || ! is_numeric($v) || (float) $v < 0 || (float) $v > $max) {
            return false;
        }

        return $decimal ? round((float) $v, 2) : (int) round((float) $v);
    }
}
