<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Workouts\WorkoutLive;
use App\Services\Workouts\WorkoutProgress;
use App\Services\Workouts\WorkoutPrograms;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * Lane workout-mode (W-0628, W-0630): workout mode for the TV and the phone, and the progress of
 * one exercise.
 *
 * Every signed-in person reads the pages. The live workout and the progress are the person's own:
 * the services read and change only the signed-in person's rows. A shared display in guest mode or
 * a locked display changes nothing.
 */
class WorkoutModeController extends Controller
{
    public function __construct(
        private readonly WorkoutLive $live,
        private readonly WorkoutProgress $progress,
        private readonly WorkoutPrograms $programs,
    ) {}

    public function page()
    {
        return Inertia::render('Personal/WorkoutMode');
    }

    /** The live workout of the signed-in person, and the programs they can start. */
    public function state(Request $request): JsonResponse
    {
        $uid = (string) $request->user()->id;

        return response()->json([
            'ready' => $this->live->ready(),
            'live' => $this->live->state($uid),
            'programs' => $this->programs->visible($uid),
            'can_change' => DisplaySession::mode($request) === null,
            'server_now' => now()->utc()->toIso8601String(),
        ])->header('Cache-Control', 'no-store');
    }

    /** Starts a workout. While one runs, the answer is 409 with the running workout to resume or end. */
    public function start(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate([
            'program_id' => ['nullable', 'uuid'],
            'day_id' => ['nullable', 'uuid'],
            'name' => ['nullable', 'string', 'max:80'],
        ]);
        $out = $this->live->begin((string) $request->user()->id, $data['program_id'] ?? null, $data['day_id'] ?? null, (string) ($data['name'] ?? ''));
        if ($out['error'] !== null) {
            return response()->json(['message' => $out['error'], 'running' => $out['running'], 'live' => $out['state']], $out['running'] ? 409 : 422);
        }

        return response()->json(['live' => $out['state']], 201);
    }

    /** One step of the live workout: done, next, back, pause, resume, toggle or end. */
    public function act(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate([
            'act' => ['required', 'string', 'in:'.implode(',', WorkoutLive::ACTS)],
            'rev' => ['nullable', 'integer', 'min:0'],
            'name' => ['nullable', 'string', 'max:120'],
            'reps' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'weight_kg' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'partner' => ['nullable', 'string', 'max:40'],
        ]);
        $input = array_intersect_key($data, array_flip(['name', 'reps', 'weight_kg', 'seconds', 'partner']));
        $out = $this->live->act((string) $request->user()->id, $data['act'], $input, isset($data['rev']) ? (int) $data['rev'] : null);
        if ($out['error'] !== null) {
            return response()->json(['message' => $out['error'], 'live' => $out['state']], ! empty($out['conflict']) ? 409 : 422);
        }

        return response()->json(['live' => $out['state'], 'said' => $out['said']]);
    }

    /** The page of one exercise: its progress by date. */
    public function exercise(string $id)
    {
        return Inertia::render('Personal/WorkoutExercise', ['exercise_id' => $id]);
    }

    /** The person's progress on one exercise in a recent window of sessions. */
    public function progress(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['sessions' => ['nullable', 'integer', 'min:1', 'max:'.WorkoutProgress::MAX_WINDOW]]);
        abort_unless(Str::isUuid($id), 404);
        $out = $this->progress->of((string) $request->user()->id, $id, (int) ($data['sessions'] ?? WorkoutProgress::WINDOW));
        abort_if($out === null, 404, __('That exercise was not found.'));

        return response()->json($out);
    }
}
