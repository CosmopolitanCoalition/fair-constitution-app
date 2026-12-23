<?php

namespace App\Services\Workouts;

use App\Services\Personal\ChangeFeed;
use App\Services\Timers\Timers;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane workout-mode (W-0628, W-0629): the live workout of one person, kept on the node.
 *
 * The live workout is the person's running session (WorkoutSessions). This class keeps its place:
 * the current exercise of the day's plan, the current set, a pause, and the rest between two sets.
 * Every screen reads the same row, so the TV and the phone show the same session. Each change
 * writes one row to the person's change feed (kind "workout"), so the other screen loads again.
 *
 * The steps: done (record the current set and start the rest), next, back, pause, resume, toggle
 * (pause or resume) and end. A step names its revision when it comes from a screen; a screen that
 * acts on an older revision is told the workout changed, so two screens never record one set twice.
 *
 * The rest has a server end time. It is also a timer of the person (App\Services\Timers\Timers),
 * so the existing ring path makes the sound at its end on every screen of the person.
 *
 * A workout is the person's own. Every read and every step names the person, so nobody else reads
 * or changes it. Steps return ['state' => ..., 'error' => ?string, 'said' => string].
 */
class WorkoutLive
{
    public const ACTS = ['done', 'next', 'back', 'pause', 'resume', 'toggle', 'end'];

    /** The rest after a set when the plan gives no rest time. */
    public const DEFAULT_REST = 60;

    /** The longest rest: one hour. */
    public const MAX_REST = 3600;

    /** The name of the rest timer, as the timer strip shows it. */
    public const REST_NAME = 'Rest';

    /** The sentence when another screen changed the workout first. */
    public const CHANGED = 'The workout changed on another screen. Look again and try once more.';

    private ?bool $ready = null;

    public function __construct(
        private readonly WorkoutSessions $sessions,
        private readonly ExerciseLibrary $library,
        private readonly Timers $timers,
        private readonly ChangeFeed $feed,
    ) {}

    /** True when this node has the workout tables and the live columns. */
    public function ready(): bool
    {
        return $this->ready ??= $this->sessions->ready() && Schema::hasColumn('workout_sessions', 'live_rev');
    }

    /** The row of the person's running session, or null. One indexed read. */
    public function liveRow(string $userId): ?object
    {
        if (! $this->ready()) {
            return null;
        }

        return DB::table('workout_sessions')->where('user_id', $userId)->where('state', 'running')->orderByDesc('started_at')->first();
    }

    /**
     * Starts a workout of one day of a program the person sees, or a free workout. While a workout
     * runs, no second one starts: "running" is then true and the state is the running workout.
     *
     * @return array{state: ?array, error: ?string, running: bool}
     */
    public function begin(string $userId, ?string $programId, ?string $dayId, string $name = ''): array
    {
        if (! $this->ready()) {
            return ['state' => null, 'error' => __('Workouts are not set up on this box yet.'), 'running' => false];
        }
        $out = $this->sessions->start($userId, $programId, $dayId, $name);
        if ($out['error'] !== null) {
            return ['state' => $this->state($userId), 'error' => $out['error'], 'running' => $out['error'] === __(WorkoutSessions::ONE_LIVE)];
        }
        $this->feed->record($userId, 'workout', (string) $out['id'], 'added');

        return ['state' => $this->state($userId), 'error' => null, 'running' => false];
    }

    /**
     * The live workout as every screen reads it, or null when the person has none.
     *
     * @return array<string, mixed>|null
     */
    public function state(string $userId): ?array
    {
        $row = $this->liveRow($userId);
        if ($row === null) {
            return null;
        }
        $session = $this->sessions->get($userId, (string) $row->id);
        if ($session === null) {
            return null;
        }
        $plan = $this->plan($row);
        $index = (int) $row->live_index;

        return [
            'session' => $session,
            'plan' => $plan,
            'index' => $index,
            'set' => max(1, (int) $row->live_set),
            'current' => $this->current($row, $plan, $session['sets']),
            'next_name' => $plan[$index + 1]['name'] ?? null,
            'plan_done' => $plan !== [] && $index >= count($plan),
            'paused' => $row->paused_at !== null,
            'rest' => $this->rest($row),
            'rev' => (int) $row->live_rev,
            'server_now' => now()->utc()->toIso8601String(),
        ];
    }

    /**
     * One step of the live workout. $input may hold reps, weight_kg, seconds and, for a free
     * workout, the name of the exercise. $rev is the revision the screen saw, or null (voice).
     *
     * @param  array<string, mixed>  $input
     * @return array{state: ?array, error: ?string, said: string, conflict?: bool}
     */
    public function act(string $userId, string $act, array $input = [], ?int $rev = null): array
    {
        if (! in_array($act, self::ACTS, true)) {
            return ['state' => $this->state($userId), 'error' => __('That is not a workout step.'), 'said' => ''];
        }
        $row = $this->liveRow($userId);
        if ($row === null) {
            return ['state' => null, 'error' => __('No workout is running.'), 'said' => ''];
        }
        if ($rev !== null && $rev !== (int) $row->live_rev) {
            return ['state' => $this->state($userId), 'error' => __(self::CHANGED), 'said' => '', 'conflict' => true];
        }
        if ($act === 'toggle') {
            $act = $row->paused_at !== null ? 'resume' : 'pause';
        }
        $out = match ($act) {
            'done' => $this->done($userId, $row, $input),
            'next' => $this->move($userId, $row, 1),
            'back' => $this->move($userId, $row, -1),
            'pause' => $this->pause($userId, $row),
            'resume' => $this->resume($userId, $row),
            'end' => $this->end($userId, $row),
        };
        if ($out['error'] === null) {
            $this->feed->record($userId, 'workout', (string) $row->id, 'changed');
        }

        return ['state' => $this->state($userId), 'error' => $out['error'], 'said' => $out['said']]
            + ($out['error'] === __(self::CHANGED) ? ['conflict' => true] : []);
    }

    // ── The steps ────────────────────────────────────────────────────────────────────────────

    /**
     * Records the current set, moves to the next set or exercise, and starts the rest.
     *
     * @param  array<string, mixed>  $input
     * @return array{error: ?string, said: string}
     */
    private function done(string $userId, object $row, array $input): array
    {
        if ($row->paused_at !== null) {
            return ['error' => __('The workout is paused. Resume it first.'), 'said' => ''];
        }
        $plan = $this->plan($row);
        $session = $this->sessions->get($userId, (string) $row->id);
        $current = $this->current($row, $plan, $session['sets'] ?? []);
        $index = (int) $row->live_index;
        $set = max(1, (int) $row->live_set);
        if ($plan !== [] && $index >= count($plan)) {
            return ['error' => __('Every set of the plan is done. End the workout, or go back.'), 'said' => ''];
        }
        $typed = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        $name = $typed !== '' && $plan === [] ? mb_substr($typed, 0, 120) : (string) ($current['name'] ?? '');
        if ($name === '') {
            return ['error' => __('Name the exercise first.'), 'said' => ''];
        }
        // The plan's entry is used while the person still reads it. A removed entry leaves the name.
        $exerciseId = $plan !== [] || $typed === '' ? ($current['exercise_id'] ?? null) : null;
        if ($exerciseId !== null && $this->library->row($userId, (string) $exerciseId) === null) {
            $exerciseId = null;
        }
        if ($exerciseId === null && ($found = $this->library->findByName($userId, $name)) !== null) {
            $exerciseId = (string) $found->id;
        }
        $data = ['exercise_id' => $exerciseId, 'name' => $name];
        foreach (['reps', 'weight_kg', 'seconds'] as $field) {
            $given = $input[$field] ?? null;
            $data[$field] = $given !== null && $given !== '' ? $given : ($current[$field] ?? null);
        }
        // The next place: the next set of this exercise, or the first set of the next one.
        if ($plan !== []) {
            $planned = max(1, (int) ($current['sets'] ?? 1));
            [$nextIndex, $nextSet] = $set < $planned ? [$index, $set + 1] : [$index + 1, 1];
            $last = $nextIndex >= count($plan);
        } else {
            [$nextIndex, $nextSet, $last] = [0, $set + 1, false];
        }
        try {
            DB::transaction(function () use ($row, $userId, $data, $nextIndex, $nextSet) {
                if (! $this->claim($row, ['live_index' => $nextIndex, 'live_set' => $nextSet, 'rest_ends_at' => null, 'rest_left_seconds' => null, 'rest_timer_id' => null])) {
                    throw new \DomainException(__(self::CHANGED));
                }
                $out = $this->sessions->recordSet($userId, (string) $row->id, $data);
                if ($out['error'] !== null) {
                    throw new \DomainException((string) $out['error']);
                }
            });
        } catch (\DomainException $e) {
            return ['error' => $e->getMessage(), 'said' => ''];
        }
        $this->cancelRest($userId, $row);
        $rest = $last ? 0 : self::restFor($current);
        if ($rest > 0) {
            $this->startRest($userId, (string) $row->id, $rest);
        }
        if ($last) {
            return ['error' => null, 'said' => __('That was the last set. Say end workout when you are ready.')];
        }

        return ['error' => null, 'said' => $rest > 0 ? __('Set done. Rest for :rest seconds.', ['rest' => $rest]) : __('Set done.')];
    }

    /**
     * Moves to the next exercise ($by = 1) or to the one before ($by = -1), at its first set.
     * The rest stops.
     *
     * @return array{error: ?string, said: string}
     */
    private function move(string $userId, object $row, int $by): array
    {
        $plan = $this->plan($row);
        if ($plan === []) {
            return ['error' => __('This workout has no plan to move through.'), 'said' => ''];
        }
        $index = (int) $row->live_index;
        $count = count($plan);
        if ($by > 0 && $index >= $count) {
            return ['error' => __('This is the end of the plan.'), 'said' => ''];
        }
        if ($by < 0 && $index <= 0) {
            return ['error' => __('This is the first exercise.'), 'said' => ''];
        }
        $to = $by > 0 ? $index + 1 : min($index, $count) - 1;
        if (! $this->claim($row, ['live_index' => $to, 'live_set' => 1, 'rest_ends_at' => null, 'rest_left_seconds' => null, 'rest_timer_id' => null])) {
            return ['error' => __(self::CHANGED), 'said' => ''];
        }
        $this->cancelRest($userId, $row);
        if ($to >= $count) {
            return ['error' => null, 'said' => __('That was the last exercise. Say end workout when you are ready.')];
        }

        return ['error' => null, 'said' => ($by > 0 ? 'Next: ' : 'Back to ').$plan[$to]['name'].'.'];
    }

    /** @return array{error: ?string, said: string} */
    private function pause(string $userId, object $row): array
    {
        if ($row->paused_at !== null) {
            return ['error' => __('The workout is paused already.'), 'said' => ''];
        }
        $rest = $this->rest($row);
        $restLive = $rest !== null && ! $rest['paused'] && $rest['seconds_left'] > 0;
        $set = ['paused_at' => now()];
        // A rest that still counts keeps its seconds. A rest that ran out is over.
        $set += $restLive ? ['rest_ends_at' => null, 'rest_left_seconds' => $rest['seconds_left']]
            : ['rest_ends_at' => null, 'rest_left_seconds' => null, 'rest_timer_id' => null];
        if (! $this->claim($row, $set)) {
            return ['error' => __(self::CHANGED), 'said' => ''];
        }
        if ($row->rest_timer_id !== null && Timers::ready()) {
            $restLive ? $this->timers->pause($userId, (string) $row->rest_timer_id) : $this->timers->cancel($userId, (string) $row->rest_timer_id);
        }

        return ['error' => null, 'said' => __('Paused. Say resume to go on.')];
    }

    /** @return array{error: ?string, said: string} */
    private function resume(string $userId, object $row): array
    {
        if ($row->paused_at === null) {
            return ['error' => __('The workout is not paused.'), 'said' => ''];
        }
        $set = ['paused_at' => null];
        $left = $row->rest_left_seconds !== null ? (int) $row->rest_left_seconds : 0;
        $ends = $left > 0 ? now()->utc()->addSeconds($left) : null;
        $set += ['rest_ends_at' => $ends, 'rest_left_seconds' => null];
        if (! $this->claim($row, $set)) {
            return ['error' => __(self::CHANGED), 'said' => ''];
        }
        if ($ends !== null && $row->rest_timer_id !== null && Timers::ready()) {
            $timer = $this->timers->resume($userId, (string) $row->rest_timer_id);
            // The timer keeps the one end time: the session takes the end time the timer counts to.
            if (is_array($timer) && ! empty($timer['ends_at'])) {
                DB::table('workout_sessions')->where('id', $row->id)->update(['rest_ends_at' => Carbon::parse((string) $timer['ends_at'])->utc()]);
            }
        }

        return ['error' => null, 'said' => __('Going on.')];
    }

    /** @return array{error: ?string, said: string} */
    private function end(string $userId, object $row): array
    {
        if (! $this->claim($row, ['rest_ends_at' => null, 'rest_left_seconds' => null, 'rest_timer_id' => null, 'paused_at' => null])) {
            return ['error' => __(self::CHANGED), 'said' => ''];
        }
        $this->cancelRest($userId, $row);
        $said = $this->sessions->finish($userId, (string) $row->id, 'done');
        if ($said !== null) {
            return ['error' => $said, 'said' => ''];
        }
        $count = DB::table('workout_sets')->where('session_id', $row->id)->count();

        return ['error' => null, 'said' => __('Workout ended. :count :value recorded.', ['count' => $count, 'value' => $count === 1 ? 'set' : 'sets'])];
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    /**
     * Changes the session only when nobody changed it since the row was read. The revision goes up.
     *
     * @param  array<string, mixed>  $set
     */
    private function claim(object $row, array $set): bool
    {
        return DB::table('workout_sessions')->where('id', $row->id)->where('state', 'running')->where('live_rev', (int) $row->live_rev)
            ->update($set + ['live_rev' => (int) $row->live_rev + 1, 'updated_at' => now()]) === 1;
    }

    /** Starts the rest: a server end time on the session and a timer of the person that rings at its end. */
    private function startRest(string $userId, string $sessionId, int $seconds): void
    {
        $ends = now()->utc()->addSeconds($seconds);
        $timerId = null;
        if (Timers::ready()) {
            $timer = $this->timers->start($userId, $seconds, self::REST_NAME);
            if (is_array($timer) && isset($timer['id'])) {
                $timerId = (string) $timer['id'];
                if (! empty($timer['ends_at'])) {
                    $ends = Carbon::parse((string) $timer['ends_at'])->utc();
                }
            }
        }
        DB::table('workout_sessions')->where('id', $sessionId)->update(['rest_ends_at' => $ends, 'rest_left_seconds' => null, 'rest_timer_id' => $timerId]);
    }

    /** Stops the rest timer that the row names, when there is one. */
    private function cancelRest(string $userId, object $row): void
    {
        if ($row->rest_timer_id !== null && Timers::ready()) {
            $this->timers->cancel($userId, (string) $row->rest_timer_id);
        }
    }

    /**
     * The rest as the screens read it, or null when there is none.
     *
     * @return array{ends_at: ?string, seconds_left: int, paused: bool, timer_id: ?string}|null
     */
    private function rest(object $row): ?array
    {
        $timerId = $row->rest_timer_id !== null ? (string) $row->rest_timer_id : null;
        if ($row->rest_ends_at === null) {
            return $row->rest_left_seconds !== null
                ? ['ends_at' => null, 'seconds_left' => (int) $row->rest_left_seconds, 'paused' => true, 'timer_id' => $timerId]
                : null;
        }
        $ends = Carbon::parse((string) $row->rest_ends_at, 'UTC');
        $left = max(0, (int) ceil(now()->utc()->diffInSeconds($ends, false)));

        return ['ends_at' => $ends->utc()->toIso8601String(), 'seconds_left' => $left, 'paused' => false, 'timer_id' => $timerId];
    }

    /**
     * The exercises of the session's day, in order. A free workout has no plan.
     *
     * @return list<array<string, mixed>>
     */
    private function plan(object $row): array
    {
        if ($row->day_id === null) {
            return [];
        }

        return DB::table('workout_day_exercises')->where('day_id', $row->day_id)->orderBy('position')
            ->limit(WorkoutPrograms::MAX_EXERCISES_PER_DAY)->get()->map(fn ($e) => [
                'exercise_id' => $e->exercise_id !== null ? (string) $e->exercise_id : null,
                'name' => (string) $e->exercise_name,
                'sets' => max(1, (int) $e->sets),
                'reps' => $e->reps !== null ? (int) $e->reps : null,
                'weight_kg' => $e->weight_kg !== null ? (float) $e->weight_kg : null,
                'seconds' => $e->seconds !== null ? (int) $e->seconds : null,
                'rest_seconds' => $e->rest_seconds !== null ? (int) $e->rest_seconds : null,
                'note' => (string) $e->note,
            ])->values()->all();
    }

    /**
     * The exercise now: the plan's entry at the current place, or for a free workout the exercise
     * of the last set. Null when the plan is done or a free workout has no set yet.
     *
     * @param  list<array<string, mixed>>  $plan
     * @param  list<array<string, mixed>>  $sets
     * @return array<string, mixed>|null
     */
    private function current(object $row, array $plan, array $sets): ?array
    {
        if ($plan !== []) {
            return $plan[(int) $row->live_index] ?? null;
        }
        $last = $sets === [] ? null : $sets[count($sets) - 1];

        return $last === null ? null : [
            'exercise_id' => $last['exercise_id'], 'name' => $last['name'], 'sets' => null,
            'reps' => $last['reps'], 'weight_kg' => $last['weight_kg'], 'seconds' => $last['seconds'], 'rest_seconds' => null, 'note' => '',
        ];
    }

    /** The rest after a set of this exercise, in seconds. */
    private static function restFor(?array $current): int
    {
        $rest = $current['rest_seconds'] ?? null;

        return max(0, min(self::MAX_REST, $rest === null ? self::DEFAULT_REST : (int) $rest));
    }
}
