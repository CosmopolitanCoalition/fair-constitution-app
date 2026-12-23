<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Personal\ChangeFeed;
use App\Services\Workouts\ExerciseLibrary;
use App\Services\Workouts\WorkoutPrograms;
use App\Services\Workouts\WorkoutSessions;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * Lane workout-model (W-0625, W-0626, W-0627): the workouts page and its reads and writes.
 *
 * Every signed-in person reads the page. A person reads the shared exercise library, their own
 * entries, their own programs, the programs other people opened to them, and their own sessions.
 * The services decide who sees what. A shared display in guest mode changes nothing.
 */
class WorkoutsController extends Controller
{
    public function __construct(
        private readonly ExerciseLibrary $library,
        private readonly WorkoutPrograms $programs,
        private readonly WorkoutSessions $sessions,
    ) {}

    public function page()
    {
        return Inertia::render('Personal/Workouts');
    }

    /** The library, the programs, the person's recent sessions and the running one. */
    public function state(Request $request): JsonResponse
    {
        $uid = (string) $request->user()->id;
        $this->library->ensureSeeded();

        return response()->json([
            'exercises' => $this->library->list($uid),
            'programs' => $this->programs->visible($uid),
            'history' => $this->sessions->history($uid),
            'running' => $this->sessions->running($uid),
            'can_change' => DisplaySession::mode($request) === null,
        ]);
    }

    // ── The exercise library ─────────────────────────────────────────────────────────────────

    public function storeExercise(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $out = $this->library->save((string) $request->user()->id, $this->exerciseInput($request));
        abort_if($out['error'] !== null, 422, (string) $out['error']);

        return response()->json(['exercise' => $this->library->get((string) $request->user()->id, (string) $out['id'])], 201);
    }

    public function updateExercise(Request $request, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $out = $this->library->save((string) $request->user()->id, $this->exerciseInput($request), $id);
        abort_if($out['error'] !== null, 422, (string) $out['error']);

        return response()->json(['exercise' => $this->library->get((string) $request->user()->id, $id)]);
    }

    public function destroyExercise(Request $request, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $said = $this->library->delete((string) $request->user()->id, $id);
        abort_if($said !== null, 422, (string) $said);

        return response()->json(['ok' => true]);
    }

    /** The person puts a public video address on an entry, or clears it. */
    public function saveLink(Request $request, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate(['url' => ['nullable', 'string', 'max:500']]);
        $uid = (string) $request->user()->id;
        $said = $this->library->setLink($uid, $id, $data['url'] ?? null);
        abort_if($said !== null, 422, (string) $said);

        return response()->json(['exercise' => $this->library->get($uid, $id)]);
    }

    // ── Programs ─────────────────────────────────────────────────────────────────────────────

    /** One program the person sees. Anybody else gets "not found". */
    public function program(Request $request, string $id): JsonResponse
    {
        $program = $this->programs->get((string) $request->user()->id, $id);
        abort_if($program === null, 404, __('That program was not found.'));

        return response()->json(['program' => $program]);
    }

    public function storeProgram(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $uid = (string) $request->user()->id;
        $out = $this->programs->save($uid, $this->programInput($request));
        abort_if($out['error'] !== null, 422, (string) $out['error']);
        $this->told([$uid], (string) $out['id'], 'added');

        return response()->json(['program' => $this->programs->get($uid, (string) $out['id'])], 201);
    }

    public function updateProgram(Request $request, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $uid = (string) $request->user()->id;
        $out = $this->programs->save($uid, $this->programInput($request), $id);
        abort_if($out['error'] !== null, 422, (string) $out['error']);
        $this->told($this->programs->screens($uid, $id), $id, 'changed');

        return response()->json(['program' => $this->programs->get($uid, $id)]);
    }

    public function destroyProgram(Request $request, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $uid = (string) $request->user()->id;
        // The people who see the program are read before the delete removes its audience.
        $screens = $this->programs->owns($uid, $id) ? $this->programs->screens($uid, $id) : [];
        $said = $this->programs->delete($uid, $id);
        abort_if($said !== null, 422, (string) $said);
        $this->told($screens, $id, 'removed');

        return response()->json(['ok' => true]);
    }

    /**
     * The owner changed who sees a program ("Who can see this"). The audience itself is saved by
     * the audience rules. This call only tells the open screens of the owner's households and of
     * the named people to load their programs again, so a member sees a shared program without
     * a reload and a member who lost sight of it no longer lists it. It changes nothing else.
     */
    public function sharedProgram(Request $request, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $uid = (string) $request->user()->id;
        abort_unless($this->programs->owns($uid, $id), 404, __('That program was not found.'));
        $this->told($this->programs->screens($uid, $id, true), $id, 'changed');

        return response()->json(['ok' => true]);
    }

    public function copyProgram(Request $request, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $uid = (string) $request->user()->id;
        $out = $this->programs->copy($uid, $id);
        abort_if($out['error'] !== null, 422, (string) $out['error']);
        $this->told([$uid], (string) $out['id'], 'added');

        return response()->json(['program' => $this->programs->get($uid, (string) $out['id'])], 201);
    }

    /** The program as a JSON file to save. It carries names and numbers, and no id. */
    public function exportProgram(Request $request, string $id): JsonResponse
    {
        $doc = $this->programs->export((string) $request->user()->id, $id);
        abort_if($doc === null, 404, __('That program was not found.'));
        $file = (Str::slug((string) $doc['program']['name']) ?: 'program').'.workout.json';

        return response()->json($doc, 200, ['Content-Disposition' => 'attachment; filename="'.$file.'"'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Reads an exported file and makes a new private program for the person. */
    public function importProgram(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        // The size limit is in kilobytes: 64 KB, the same bound the service checks.
        $request->validate(['file' => ['required', 'file', 'max:64']]);
        $uid = (string) $request->user()->id;
        $text = (string) $request->file('file')->get();
        $out = $this->programs->import($uid, $text);
        abort_if($out['error'] !== null, 422, (string) $out['error']);
        $this->told([$uid], (string) $out['id'], 'added');

        return response()->json(['program' => $this->programs->get($uid, (string) $out['id'])], 201);
    }

    // ── Sessions ─────────────────────────────────────────────────────────────────────────────

    /** Starts a session of one day of a program the person sees, or a free session. */
    public function startSession(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate([
            'program_id' => ['nullable', 'uuid'],
            'day_id' => ['nullable', 'uuid'],
            'name' => ['nullable', 'string', 'max:80'],
        ]);
        $uid = (string) $request->user()->id;
        $out = $this->sessions->start($uid, $data['program_id'] ?? null, $data['day_id'] ?? null, (string) ($data['name'] ?? ''));
        abort_if($out['error'] !== null, 422, (string) $out['error']);
        // Lane workout-mode (W-0628): workout mode on the other screens follows this change.
        app(ChangeFeed::class)->record($uid, 'workout', (string) $out['id'], 'added');

        return response()->json(['session' => $this->sessions->get($uid, (string) $out['id'])], 201);
    }

    public function session(Request $request, string $id): JsonResponse
    {
        $session = $this->sessions->get((string) $request->user()->id, $id);
        abort_if($session === null, 404, __('That workout was not found.'));

        return response()->json(['session' => $session]);
    }

    public function recordSet(Request $request, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate([
            'exercise_id' => ['nullable', 'uuid'],
            'name' => ['nullable', 'string', 'max:120'],
            'reps' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'weight_kg' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
        ]);
        $uid = (string) $request->user()->id;
        $out = $this->sessions->recordSet($uid, $id, $data);
        abort_if($out['error'] !== null, 422, (string) $out['error']);
        app(ChangeFeed::class)->record($uid, 'workout', $id, 'changed');

        return response()->json(['session' => $this->sessions->get($uid, $id)], 201);
    }

    public function finishSession(Request $request, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate(['state' => ['nullable', 'in:done,stopped']]);
        $uid = (string) $request->user()->id;
        $said = $this->sessions->finish($uid, $id, (string) ($data['state'] ?? 'done'));
        abort_if($said !== null, 422, (string) $said);
        app(ChangeFeed::class)->record($uid, 'workout', $id, 'changed');

        return response()->json(['session' => $this->sessions->get($uid, $id)]);
    }

    public function destroySession(Request $request, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $said = $this->sessions->delete((string) $request->user()->id, $id);
        abort_if($said !== null, 404, (string) $said);
        app(ChangeFeed::class)->record((string) $request->user()->id, 'workout', $id, 'removed');

        return response()->json(['ok' => true]);
    }

    /**
     * W-0627: the workouts pages on the other open screens of these people load again. The feed
     * row holds the kind, the program id and the act, and no content.
     *
     * @param  list<string>  $userIds
     */
    private function told(array $userIds, string $programId, string $act): void
    {
        app(ChangeFeed::class)->recordFor($userIds, 'workout', $programId, $act);
    }

    // ── Input ────────────────────────────────────────────────────────────────────────────────

    private function exerciseInput(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'muscles' => ['nullable', 'string', 'max:200'],
            'equipment' => ['nullable', 'string', 'max:120'],
            'measure' => ['nullable', 'in:'.implode(',', ExerciseLibrary::MEASURES)],
            'description' => ['nullable', 'string', 'max:600'],
        ]);
    }

    /** The first check of a program. The service checks every field inside the days. */
    private function programInput(Request $request): array
    {
        $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:600'],
            'days' => ['required', 'array', 'min:1', 'max:'.WorkoutPrograms::MAX_DAYS],
            'days.*' => ['array'],
            'days.*.name' => ['nullable', 'string', 'max:80'],
            'days.*.exercises' => ['nullable', 'array', 'max:'.WorkoutPrograms::MAX_EXERCISES_PER_DAY],
        ]);

        return $request->only(['name', 'description', 'days']);
    }
}
