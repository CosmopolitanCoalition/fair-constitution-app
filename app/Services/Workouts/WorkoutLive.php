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
 * Workout routines (timed steps and rounds). An exercise of the plan with a time (seconds) is a
 * timed step. "start" (or "done" on a timed step that waits) starts its work timer: a server end
 * time on the session. At that end time the set is recorded with no press, the rest starts, and
 * when the rest ends before another timed step that step starts by itself. So a list of timed
 * steps runs by the clock alone: work, rest, work. Every change is counted from the stored end
 * time, never from the moment a screen asked, so a slow screen does not shift the plan. The node
 * settles these changes on each read and each step (settle()); no background job is needed.
 * A rest before a timed step is not a ringing timer: the screens speak the change instead.
 * A day with rounds repeats its list of exercises: the place counts on through the rounds.
 *
 * A workout is the person's own. Every read and every step names the person, so nobody else reads
 * or changes it. Steps return ['state' => ..., 'error' => ?string, 'said' => string].
 */
class WorkoutLive
{
    public const ACTS = ['done', 'start', 'next', 'back', 'pause', 'resume', 'toggle', 'end', 'partner'];

    /** The rest after a set when the plan gives no rest time. */
    public const DEFAULT_REST = 60;

    /** The longest rest: one hour. */
    public const MAX_REST = 3600;

    /** The name of the rest timer, as the timer strip shows it. */
    public const REST_NAME = 'Rest';

    /** The sentence when another screen changed the workout first. */
    public const CHANGED = 'The workout changed on another screen. Look again and try once more.';

    /** The longest timed step: one day, the bound of the plan's time field. */
    public const MAX_WORK = 86400;

    /** The most changes by the clock that one read settles. A later read settles the rest. */
    private const MAX_SETTLE = 64;

    /** Only a true answer is kept: a node that gets its tables later is seen at the next ask. */
    private bool $ready = false;

    private bool $workReady = false;

    private bool $partnerReady = false;

    public function __construct(
        private readonly WorkoutSessions $sessions,
        private readonly WorkoutBaseline $baseline,
        private readonly ExerciseLibrary $library,
        private readonly Timers $timers,
        private readonly ChangeFeed $feed,
    ) {}

    /** True when this node has the workout tables and the live columns. */
    public function ready(): bool
    {
        return $this->ready = $this->ready || ($this->sessions->ready() && Schema::hasColumn('workout_sessions', 'live_rev'));
    }

    /** True when this node has the columns of the timed step. Without them a timed step waits for "done" as before. */
    public function workReady(): bool
    {
        return $this->workReady = $this->workReady || ($this->ready() && Schema::hasColumn('workout_sessions', 'work_ends_at'));
    }

    /** True when this node has the columns of the second player. Without them a workout has one player. */
    public function partnerReady(): bool
    {
        return $this->partnerReady = $this->partnerReady || ($this->ready() && Schema::hasColumn('workout_sessions', 'partner_name'));
    }

    /** The name of the guest who takes turns in this workout, or null. */
    private function guest(object $row): ?string
    {
        $name = $this->partnerReady() ? trim((string) ($row->partner_name ?? '')) : '';

        return $name === '' ? null : $name;
    }

    /** @return list<array<string, mixed>> the sets of the guest */
    private static function guestSets(object $row): array
    {
        $sets = json_decode((string) ($row->partner_sets ?? ''), true);

        return is_array($sets) ? array_values(array_filter($sets, 'is_array')) : [];
    }

    /**
     * Two players: a guest takes turns with the person, or an empty name goes back to one player.
     * The guest has no account. Their sets are kept with this workout only.
     *
     * @param  array<string, mixed>  $input
     * @return array{error: ?string, said: string}
     */
    private function partner(object $row, array $input): array
    {
        if (! $this->partnerReady()) {
            return ['error' => __('Two players are not set up on this box yet.'), 'said' => ''];
        }
        $name = mb_substr(trim(is_string($input['partner'] ?? null) ? $input['partner'] : ''), 0, 40);
        if (! $this->claim($row, ['partner_name' => $name === '' ? null : $name, 'live_turn' => 0])) {
            return ['error' => __(self::CHANGED), 'said' => ''];
        }

        return ['error' => null, 'said' => $name === '' ? __('One player.') : __('Two players. You go first, then :name.', ['name' => $name])];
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
        $row = $this->settle($userId);
        if ($row === null) {
            return null;
        }
        $session = $this->sessions->get($userId, (string) $row->id);
        if ($session === null) {
            return null;
        }
        $plan = $this->plan($row);
        $rounds = $this->rounds($row);
        $index = (int) $row->live_index;
        $steps = count($plan) * $rounds;
        $current = $this->current($row, $plan, $session['sets'], $rounds);
        // What the person did the last time on each exercise, and the numbers the next set starts from.
        $last = $this->baseline->of($userId, (string) $row->id, $plan !== [] ? $plan : array_filter([$current]));
        foreach ($plan as $i => $entry) {
            $plan[$i]['last'] = $last[$i];
        }
        if ($current !== null) {
            $was = $last[$plan !== [] ? $index % count($plan) : 0];
            $current += ['last' => $was, 'fill' => WorkoutBaseline::fill($current, $session['sets'], $was)];
        }
        $guest = $this->guest($row);
        $guestSets = $guest === null ? [] : self::guestSets($row);
        if ($guest !== null && (int) $row->live_turn === 1 && $current !== null) {
            // The guest starts from their own last set of this exercise, else from the plan.
            $own = collect($guestSets)->last(fn ($s) => ($s['name'] ?? '') === $current['name']);
            $current['fill'] = ['reps' => $own['reps'] ?? $current['reps'] ?? null, 'weight_kg' => $own ? ($own['weight_kg'] ?? null) : ($current['weight_kg'] ?? null)];
        }

        return [
            'session' => $session,
            'plan' => $plan,
            'index' => $index,
            'set' => max(1, (int) $row->live_set),
            'current' => $current,
            'next_name' => self::entry($plan, $rounds, $index + 1)['name'] ?? null,
            'plan_done' => $plan !== [] && $index >= $steps,
            'steps' => $steps,
            'round' => $plan === [] ? 1 : min($rounds, intdiv($index, count($plan)) + 1),
            'rounds' => $rounds,
            'timed' => $plan !== [] && $this->workReady() && self::timed($current) > 0,
            'work' => $this->work($row, $current),
            'paused' => $row->paused_at !== null,
            'rest' => $this->rest($row),
            'partner' => $guest === null ? null : ['name' => $guest, 'turn' => (int) $row->live_turn === 1, 'sets' => $guestSets],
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
        $row = $this->settle($userId);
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
            'start' => $this->start($userId, $row),
            'next' => $this->move($userId, $row, 1),
            'back' => $this->move($userId, $row, -1),
            'pause' => $this->pause($userId, $row),
            'resume' => $this->resume($userId, $row),
            'end' => $this->end($userId, $row),
            'partner' => $this->partner($row, $input),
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
        // A timed step that waits is started by the same press: the clock then says when it is done.
        if ($this->waits($row)) {
            return $this->start($userId, $row);
        }
        // A press during the work ends the step early. The seconds done so far are recorded.
        if ($this->workReady() && $row->work_ends_at !== null && ($input['seconds'] ?? null) === null) {
            $entry = self::entry($this->plan($row), $this->rounds($row), (int) $row->live_index);
            $left = max(0, (int) ceil(now()->utc()->diffInSeconds(Carbon::parse((string) $row->work_ends_at, 'UTC'), false)));
            $input['seconds'] = max(0, self::timed($entry) - $left);
        }

        return $this->advance($userId, $row, $input, null);
    }

    /**
     * Starts the work timer of a timed step that waits: a server end time on the session.
     *
     * @return array{error: ?string, said: string}
     */
    private function start(string $userId, object $row): array
    {
        if ($row->paused_at !== null) {
            return ['error' => __('The workout is paused. Resume it first.'), 'said' => ''];
        }
        if (! $this->waits($row)) {
            return ['error' => $this->workReady() && $row->work_ends_at !== null ? __('The timer of this step runs already.') : __('This step has no time. Say done when the set is finished.'), 'said' => ''];
        }
        $entry = self::entry($this->plan($row), $this->rounds($row), (int) $row->live_index);
        $seconds = self::timed($entry);
        if (! $this->claim($row, ['work_ends_at' => now()->utc()->addSeconds($seconds)] + $this->cleared())) {
            return ['error' => __(self::CHANGED), 'said' => ''];
        }
        $this->cancelRest($userId, $row);

        return ['error' => null, 'said' => trans_choice('{1} Go. :name for :seconds second.|[2,*] Go. :name for :seconds seconds.', (int) $seconds, ['name' => $entry['name'], 'seconds' => $seconds])];
    }

    /**
     * Records the current set and moves to the next place. $at is null for a press (the moment is
     * now) or the end time of the work timer when the clock ended the step. The rest, and a timed
     * step that follows with no rest, count from that moment.
     *
     * @param  array<string, mixed>  $input
     * @return array{error: ?string, said: string}
     */
    private function advance(string $userId, object $row, array $input, ?Carbon $at): array
    {
        $plan = $this->plan($row);
        $rounds = $this->rounds($row);
        $steps = count($plan) * $rounds;
        $session = $this->sessions->get($userId, (string) $row->id);
        $current = $this->current($row, $plan, $session['sets'] ?? [], $rounds);
        $index = (int) $row->live_index;
        $set = max(1, (int) $row->live_set);
        if ($plan !== [] && $index >= $steps) {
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
        // A spoken "done" names no numbers: it records the ones the screen shows for this set.
        $fill = $current === null || $typed !== '' ? [] : WorkoutBaseline::fill($current, $session['sets'] ?? [], $this->baseline->of($userId, (string) $row->id, [$current])[0]);
        foreach (['reps', 'weight_kg', 'seconds'] as $field) {
            $given = $input[$field] ?? null;
            $data[$field] = $given !== null && $given !== '' ? $given : ($fill[$field] ?? $current[$field] ?? null);
        }
        // A screen that sends the weight as empty shows "no weight", so none is recorded.
        if (array_key_exists('weight_kg', $input) && ($input['weight_kg'] === null || $input['weight_kg'] === '')) {
            $data['weight_kg'] = null;
        }
        // Two players. The person's set is recorded and the place stays: the guest does the same set next.
        $guest = $this->guest($row);
        if ($guest !== null && (int) $row->live_turn === 0) {
            try {
                DB::transaction(function () use ($row, $userId, $data) {
                    if (! $this->claim($row, ['live_turn' => 1] + $this->cleared())) {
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

            return ['error' => null, 'said' => __('Set done. Now :name.', ['name' => $guest])];
        }
        // The next place: the next set of this exercise, or the first set of the next one.
        if ($plan !== []) {
            $planned = max(1, (int) ($current['sets'] ?? 1));
            [$nextIndex, $nextSet] = $set < $planned ? [$index, $set + 1] : [$index + 1, 1];
            $last = $nextIndex >= $steps;
        } else {
            [$nextIndex, $nextSet, $last] = [0, $set + 1, false];
        }
        if ($guest !== null) {
            // The set of the guest. It is kept with this workout and is no set of the person. The guest starts
            // from their own last set of this exercise when the screen sends no numbers.
            $own = collect(self::guestSets($row))->last(fn ($s) => ($s['name'] ?? '') === $name) ?? [];
            foreach (['reps', 'weight_kg'] as $field) {
                $given = $input[$field] ?? null;
                $data[$field] = $given !== null && $given !== '' ? $given : ($own[$field] ?? ($own === [] ? ($current[$field] ?? null) : null));
            }
            $sets = array_slice([...self::guestSets($row), ['name' => $name, 'reps' => $data['reps'], 'weight_kg' => $data['weight_kg'], 'seconds' => $data['seconds']]], -400);
            if (! $this->claim($row, ['live_index' => $nextIndex, 'live_set' => $nextSet, 'live_turn' => 0, 'partner_sets' => json_encode($sets)] + $this->cleared())) {
                return ['error' => __(self::CHANGED), 'said' => ''];
            }
            $this->cancelRest($userId, $row);

            // Each player rests while the other one works, so no rest clock starts and no timed step starts by itself.
            return ['error' => null, 'said' => $last ? __('That was the last set. Say end workout when you are ready.') : __('Set done. Your turn.')];
        }
        try {
            DB::transaction(function () use ($row, $userId, $data, $nextIndex, $nextSet) {
                if (! $this->claim($row, ['live_index' => $nextIndex, 'live_set' => $nextSet] + $this->cleared())) {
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
        // The step that comes next. A timed one starts by the clock, so the rest before it does not ring.
        $nextTimed = $last || ! $this->workReady() ? 0 : self::timed(self::entry($plan, $rounds, $nextIndex));
        if ($rest > 0) {
            $this->startRest($userId, (string) $row->id, $rest, $at, $nextTimed === 0);
        } elseif ($nextTimed > 0) {
            DB::table('workout_sessions')->where('id', $row->id)->update(['work_ends_at' => ($at ?? now())->copy()->utc()->addSeconds($nextTimed), 'work_left_seconds' => null]);
        }
        if ($last) {
            return ['error' => null, 'said' => __('That was the last set. Say end workout when you are ready.')];
        }

        return ['error' => null, 'said' => $rest > 0 ? trans_choice('{1} Set done. Rest for :rest second.|[2,*] Set done. Rest for :rest seconds.', (int) $rest, ['rest' => $rest]) : __('Set done.')];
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
        $rounds = $this->rounds($row);
        $count = count($plan) * $rounds;
        if ($by > 0 && $index >= $count) {
            return ['error' => __('This is the end of the plan.'), 'said' => ''];
        }
        if ($by < 0 && $index <= 0) {
            return ['error' => __('This is the first exercise.'), 'said' => ''];
        }
        $to = $by > 0 ? $index + 1 : min($index, $count) - 1;
        if (! $this->claim($row, ['live_index' => $to, 'live_set' => 1] + ($this->partnerReady() ? ['live_turn' => 0] : []) + $this->cleared())) {
            return ['error' => __(self::CHANGED), 'said' => ''];
        }
        $this->cancelRest($userId, $row);
        if ($to >= $count) {
            return ['error' => null, 'said' => __('That was the last exercise. Say end workout when you are ready.')];
        }

        return ['error' => null, 'said' => $by > 0
            ? __('Next: :name.', ['name' => self::entry($plan, $rounds, $to)['name']])
            : __('Back to :name.', ['name' => self::entry($plan, $rounds, $to)['name']])];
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
        // A work timer that still counts keeps its seconds as well.
        if ($this->workReady() && $row->work_ends_at !== null) {
            $workLeft = max(1, (int) ceil(now()->utc()->diffInSeconds(Carbon::parse((string) $row->work_ends_at, 'UTC'), false)));
            $set += ['work_ends_at' => null, 'work_left_seconds' => $workLeft];
        }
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
        if ($this->workReady() && $row->work_left_seconds !== null) {
            $set += ['work_ends_at' => now()->utc()->addSeconds(max(1, (int) $row->work_left_seconds)), 'work_left_seconds' => null];
        }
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
        if (! $this->claim($row, $this->cleared() + ['paused_at' => null])) {
            return ['error' => __(self::CHANGED), 'said' => ''];
        }
        $this->cancelRest($userId, $row);
        $said = $this->sessions->finish($userId, (string) $row->id, 'done');
        if ($said !== null) {
            return ['error' => $said, 'said' => ''];
        }
        $count = DB::table('workout_sets')->where('session_id', $row->id)->count();

        return ['error' => null, 'said' => trans_choice('{1} Workout ended. :count set recorded.|[2,*] Workout ended. :count sets recorded.', $count, ['count' => $count])];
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

    /**
     * Starts the rest: a server end time on the session and, with $ring, a timer of the person that
     * rings at its end. $from is the moment the rest starts (the end of a work timer), or null for now.
     * A rest before a timed step takes no ringing timer: the step starts by the clock.
     */
    private function startRest(string $userId, string $sessionId, int $seconds, ?Carbon $from = null, bool $ring = true): void
    {
        $ends = ($from ?? now())->copy()->utc()->addSeconds($seconds);
        $timerId = null;
        $left = $from === null ? $seconds : (int) ceil(now()->utc()->diffInSeconds($ends, false));
        if ($ring && $left > 0 && Timers::ready()) {
            $timer = $this->timers->start($userId, $left, self::REST_NAME);
            if (is_array($timer) && isset($timer['id'])) {
                $timerId = (string) $timer['id'];
                if ($from === null && ! empty($timer['ends_at'])) {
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

    /** The fields a change of place empties: the rest and, where the node has them, the work timer. */
    private function cleared(): array
    {
        return ['rest_ends_at' => null, 'rest_left_seconds' => null, 'rest_timer_id' => null]
            + ($this->workReady() ? ['work_ends_at' => null, 'work_left_seconds' => null] : []);
    }

    /** True when the place now is a timed step whose work timer has not started. */
    private function waits(object $row): bool
    {
        if (! $this->workReady() || $row->work_ends_at !== null || $row->work_left_seconds !== null) {
            return false;
        }

        return self::timed(self::entry($this->plan($row), $this->rounds($row), (int) $row->live_index)) > 0;
    }

    /** True when the person's live workout stands on a timed step that waits for its start. */
    public function waitsForStart(string $userId): bool
    {
        $row = $this->settle($userId);

        return $row !== null && $row->paused_at === null && $this->waits($row);
    }

    /**
     * Makes every change the clock already decided: a work timer that ended records its set and
     * starts the rest (or the next timed step); a rest that ended before a timed step starts that
     * step. Each change counts from the stored end time, so the plan keeps its times however late
     * the read comes. Returns the row as it stands now.
     */
    private function settle(string $userId): ?object
    {
        $row = $this->liveRow($userId);
        for ($i = 0; $i < self::MAX_SETTLE; $i++) {
            if ($row === null || ! $this->workReady() || $row->paused_at !== null) {
                return $row;
            }
            $now = now()->utc();
            if ($row->work_ends_at !== null) {
                $ends = Carbon::parse((string) $row->work_ends_at, 'UTC');
                if ($ends->greaterThan($now)) {
                    return $row;
                }
                $out = $this->advance($userId, $row, [], $ends);
                if ($out['error'] !== null && $out['error'] !== __(self::CHANGED)) {
                    // The set cannot be recorded (the workout is full, for example): the clock stops here.
                    $this->claim($row, ['work_ends_at' => null, 'work_left_seconds' => null]);
                }
            } elseif ($row->rest_ends_at !== null) {
                $ends = Carbon::parse((string) $row->rest_ends_at, 'UTC');
                $seconds = self::timed(self::entry($this->plan($row), $this->rounds($row), (int) $row->live_index));
                if ($ends->greaterThan($now) || $seconds === 0) {
                    return $row;
                }
                if ($this->claim($row, ['work_ends_at' => $ends->copy()->addSeconds($seconds)] + $this->cleared())) {
                    $this->cancelRest($userId, $row);
                }
            } else {
                return $row;
            }
            $this->feed->record($userId, 'workout', (string) $row->id, 'changed');
            $row = $this->liveRow($userId);
        }

        return $row;
    }

    /**
     * The work timer as the screens read it, or null when none runs.
     *
     * @return array{ends_at: ?string, seconds_left: int, paused: bool, seconds: int}|null
     */
    private function work(object $row, ?array $current): ?array
    {
        if (! $this->workReady()) {
            return null;
        }
        $total = self::timed($current);
        if ($row->work_ends_at === null) {
            return $row->work_left_seconds !== null
                ? ['ends_at' => null, 'seconds_left' => (int) $row->work_left_seconds, 'paused' => true, 'seconds' => $total]
                : null;
        }
        $ends = Carbon::parse((string) $row->work_ends_at, 'UTC');

        return ['ends_at' => $ends->utc()->toIso8601String(), 'seconds_left' => max(0, (int) ceil(now()->utc()->diffInSeconds($ends, false))), 'paused' => false, 'seconds' => $total];
    }

    /** The seconds of a timed step, or 0 for a step with no time. */
    private static function timed(?array $entry): int
    {
        return max(0, min(self::MAX_WORK, (int) ($entry['seconds'] ?? 0)));
    }

    /** The rounds of the session's day. A free workout has one. One indexed read. */
    private function rounds(object $row): int
    {
        if ($row->day_id === null) {
            return 1;
        }

        return WorkoutPrograms::roundsOf(DB::table('workout_program_days')->where('id', $row->day_id)->first());
    }

    /**
     * The step at a place of the plan with its rounds: the list of the day repeats, so place
     * count($plan) is the first exercise of round two. Null past the last round.
     *
     * @param  list<array<string, mixed>>  $plan
     * @return array<string, mixed>|null
     */
    private static function entry(array $plan, int $rounds, int $index): ?array
    {
        $n = count($plan);
        if ($n === 0 || $index < 0 || $index >= $n * $rounds) {
            return null;
        }

        return $plan[$index % $n] + ['round' => intdiv($index, $n) + 1];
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

        $rows = DB::table('workout_day_exercises')->where('day_id', $row->day_id)->orderBy('position')
            ->limit(WorkoutPrograms::MAX_EXERCISES_PER_DAY)->get();
        $entries = $this->entries($rows->pluck('exercise_id')->all());

        return $rows->map(fn ($e) => self::guide($entries[(string) $e->exercise_id] ?? null) + [
                'exercise_id' => $e->exercise_id !== null ? (string) $e->exercise_id : null,
                'name' => ExerciseCatalogue::shown((string) $e->exercise_name),
                'sets' => max(1, (int) $e->sets),
                'reps' => $e->reps !== null ? (int) $e->reps : null,
                'weight_kg' => $e->weight_kg !== null ? (float) $e->weight_kg : null,
                'seconds' => $e->seconds !== null ? (int) $e->seconds : null,
                'rest_seconds' => $e->rest_seconds !== null ? (int) $e->rest_seconds : null,
                'note' => (string) $e->note,
            ])->values()->all();
    }

    /**
     * The library rows of these exercises. The plan already names them, so a removed one is read too.
     *
     * @param  list<string|null>  $ids
     * @return array<string, object>
     */
    private function entries(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? [] : DB::table('workout_exercises')->whereIn('id', $ids)->get(['id', 'user_id', 'slug', 'muscles', 'description'])->keyBy('id')->all();
    }

    /**
     * How the exercise is done and the muscles it works, for the map and the moving figure.
     *
     * @return array{slug: ?string, how: string, muscles: array{main: list<string>, help: list<string>}}
     */
    private static function guide(?object $e): array
    {
        $how = (string) ($e->description ?? '');

        return ['slug' => $e?->slug, 'how' => $e !== null && $e->user_id === null && $how !== '' ? (string) __($how) : $how,
            'muscles' => ExerciseMuscles::of($e?->slug, (string) ($e->muscles ?? ''))];
    }

    /**
     * The exercise now: the plan's entry at the current place, or for a free workout the exercise
     * of the last set. Null when the plan is done or a free workout has no set yet.
     *
     * @param  list<array<string, mixed>>  $plan
     * @param  list<array<string, mixed>>  $sets
     * @return array<string, mixed>|null
     */
    private function current(object $row, array $plan, array $sets, int $rounds = 1): ?array
    {
        if ($plan !== []) {
            return self::entry($plan, $rounds, (int) $row->live_index);
        }
        $last = $sets === [] ? null : $sets[count($sets) - 1];

        return $last === null ? null : self::guide($this->entries([$last['exercise_id']])[(string) $last['exercise_id']] ?? null) + [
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
