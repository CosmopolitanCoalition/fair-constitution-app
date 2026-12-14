<?php

namespace App\Services\Workouts;

use Illuminate\Support\Facades\DB;

/**
 * Lane workout-mode (W-0630): the progress of one person on one exercise.
 *
 * The read is bounded to a recent window: the person's newest sessions (30 at first). "More"
 * widens the window by 30 sessions, up to 300. The sets are read only inside those sessions,
 * through the session index, so no large table is scanned.
 *
 * Only the person's own sets are read. A set counts for the exercise when it names the entry, or
 * when it has no entry and carries the same name (a set whose entry was removed).
 */
class WorkoutProgress
{
    public const WINDOW = 30;

    public const STEP = 30;

    public const MAX_WINDOW = 300;

    /** The most sets one read gives. */
    private const MAX_ROWS = 3000;

    public function __construct(
        private readonly ExerciseLibrary $library,
        private readonly WorkoutSessions $sessions,
    ) {}

    /**
     * The exercise, and one point for each session in the window that holds sets of it: the date,
     * the heaviest weight, the total repetitions and the sets. Points are oldest first.
     * Null when the person does not read this exercise.
     *
     * @return array<string, mixed>|null
     */
    public function of(string $userId, string $exerciseId, int $window = self::WINDOW): ?array
    {
        if (! $this->sessions->ready()) {
            return null;
        }
        $entry = $this->library->row($userId, $exerciseId);
        if ($entry === null) {
            return null;
        }
        $window = max(1, min(self::MAX_WINDOW, $window));
        $rows = DB::table('workout_sessions')->where('user_id', $userId)->orderByDesc('started_at')->limit($window + 1)
            ->get(['id', 'started_at', 'day_name', 'program_name']);
        $more = $rows->count() > $window && $window < self::MAX_WINDOW;
        $rows = $rows->take($window);
        $ids = $rows->pluck('id')->map(fn ($v) => (string) $v)->all();
        $name = (string) $entry->name;
        $sets = $ids === [] ? collect() : DB::table('workout_sets')->whereIn('session_id', $ids)
            ->where(fn ($w) => $w->where('exercise_id', $exerciseId)->orWhere(fn ($o) => $o->whereNull('exercise_id')->where('exercise_name', $name)))
            ->orderBy('done_at')->limit(self::MAX_ROWS)->get(['session_id', 'set_number', 'reps', 'weight_kg', 'seconds', 'done_at'])
            ->groupBy('session_id');
        $points = [];
        foreach ($rows->reverse() as $s) {
            $own = $sets[(string) $s->id] ?? null;
            if ($own === null || $own->isEmpty()) {
                continue;
            }
            $weights = $own->pluck('weight_kg')->filter(fn ($v) => $v !== null)->map(fn ($v) => (float) $v);
            $points[] = [
                'session_id' => (string) $s->id,
                'date' => (string) $s->started_at,
                'day_name' => (string) $s->day_name,
                'program_name' => (string) $s->program_name,
                'top_weight_kg' => $weights->isEmpty() ? null : $weights->max(),
                'total_reps' => (int) $own->sum(fn ($x) => (int) ($x->reps ?? 0)),
                'sets' => $own->map(fn ($x) => [
                    'set_number' => (int) $x->set_number,
                    'reps' => $x->reps !== null ? (int) $x->reps : null,
                    'weight_kg' => $x->weight_kg !== null ? (float) $x->weight_kg : null,
                    'seconds' => $x->seconds !== null ? (int) $x->seconds : null,
                ])->values()->all(),
            ];
        }

        return [
            'exercise' => $this->library->get($userId, $exerciseId),
            'points' => $points,
            'window' => $window,
            'more' => $more,
            'next_window' => $more ? min(self::MAX_WINDOW, $window + self::STEP) : null,
        ];
    }
}
