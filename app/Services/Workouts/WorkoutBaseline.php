<?php

namespace App\Services\Workouts;

use Illuminate\Support\Facades\DB;

/**
 * What the person did the last time on each exercise of a workout: the sets with their repetitions
 * and weight, the date, and the heaviest weight of the window. The workout screen shows it beside
 * the plan, and fills the numbers of the next set from it when the plan names no weight.
 *
 * One bounded read: the person's newest sessions (WINDOW), and only the sets of the exercises asked
 * for. A set counts for an exercise by the same rule as WorkoutProgress: it names the entry, or it
 * has no entry and carries the same name.
 */
class WorkoutBaseline
{
    public const WINDOW = 60;

    private const MAX_ROWS = 3000;

    /**
     * @param  list<array<string, mixed>>  $entries  exercises with exercise_id and name
     * @return list<array{date: string, sets: list<array<string, mixed>>, best_kg: ?float}|null> in the order of $entries
     */
    public function of(string $userId, string $exceptSession, array $entries): array
    {
        if ($entries === []) {
            return [];
        }
        $sessions = DB::table('workout_sessions')->where('user_id', $userId)->where('id', '!=', $exceptSession)
            ->orderByDesc('started_at')->limit(self::WINDOW)->pluck('started_at', 'id');
        $ids = array_values(array_filter(array_column($entries, 'exercise_id')));
        $names = array_map(fn ($e) => ExerciseCatalogue::stored((string) $e['name']), $entries);
        $rows = $sessions->isEmpty() ? collect() : DB::table('workout_sets')->whereIn('session_id', $sessions->keys()->all())
            ->where(fn ($w) => $w->whereIn('exercise_id', $ids)->orWhere(fn ($o) => $o->whereNull('exercise_id')->whereIn('exercise_name', $names)))
            ->orderByDesc('done_at')->limit(self::MAX_ROWS)
            ->get(['session_id', 'exercise_id', 'exercise_name', 'set_number', 'reps', 'weight_kg', 'seconds']);
        $out = [];
        foreach (array_values($entries) as $i => $entry) {
            $own = $rows->filter(fn ($s) => $s->exercise_id !== null ? (string) $s->exercise_id === (string) ($entry['exercise_id'] ?? '') : (string) $s->exercise_name === $names[$i]);
            // The newest session that holds the exercise, by its start.
            $latest = $sessions->keys()->first(fn ($id) => $own->contains(fn ($s) => (string) $s->session_id === (string) $id));
            if ($latest === null) {
                $out[] = null;

                continue;
            }
            $weights = $own->pluck('weight_kg')->filter(fn ($v) => $v !== null)->map(fn ($v) => (float) $v);
            $out[] = [
                'date' => (string) $sessions[$latest],
                'sets' => $own->filter(fn ($s) => (string) $s->session_id === (string) $latest)->sortBy('set_number')->map(fn ($s) => [
                    'set_number' => (int) $s->set_number,
                    'reps' => $s->reps !== null ? (int) $s->reps : null,
                    'weight_kg' => $s->weight_kg !== null ? (float) $s->weight_kg : null,
                    'seconds' => $s->seconds !== null ? (int) $s->seconds : null,
                ])->values()->all(),
                'best_kg' => $weights->isEmpty() ? null : $weights->max(),
            ];
        }

        return $out;
    }

    /**
     * The repetitions and the weight the next set starts from. The plan comes first. Then the last
     * set of this exercise in this workout, then the same set of the last time.
     *
     * @param  array<string, mixed>  $entry
     * @param  list<array<string, mixed>>  $setsNow  the sets of this workout
     * @param  array<string, mixed>|null  $last
     * @return array{reps: ?int, weight_kg: ?float}
     */
    public static function fill(array $entry, array $setsNow, ?array $last): array
    {
        $mine = array_values(array_filter($setsNow, fn ($s) => ($s['exercise_id'] ?? null) !== null && ($entry['exercise_id'] ?? null) !== null
            ? $s['exercise_id'] === $entry['exercise_id'] : $s['name'] === $entry['name']));
        $before = $last['sets'] ?? [];
        $same = collect($before)->firstWhere('set_number', count($mine) + 1) ?? ($before === [] ? null : $before[count($before) - 1]);
        $out = [];
        foreach (['reps', 'weight_kg'] as $field) {
            $now = collect($mine)->pluck($field)->filter(fn ($v) => $v !== null)->last();
            $out[$field] = $entry[$field] ?? $now ?? ($same[$field] ?? null);
        }

        return $out;
    }
}
