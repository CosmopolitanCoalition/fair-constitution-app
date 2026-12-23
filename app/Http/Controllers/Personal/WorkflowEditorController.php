<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Routines\RoutineFlow;
use App\Services\Routines\RoutineHooks;
use App\Services\Routines\RoutineOwners;
use App\Services\Routines\Routines;
use App\Services\Routines\RoutineTools;
use App\Services\Routines\Steps\AskStep;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * W-0755 - the workflow editor. A person builds a routine as a chart of steps, tests it with a
 * dry run, runs it, sees each step's result on the chart, and moves it in and out as a file.
 * A role gates the changes. The page itself opens for every signed-in person.
 */
class WorkflowEditorController extends Controller
{
    public function __construct(private readonly Routines $routines) {}

    public function page(Request $r)
    {
        $uid = (string) $r->user()->id;
        $bodies = RoutineFlow::ready() ? app(RoutineOwners::class)->bodies($uid) : ['household' => [], 'organization' => [], 'names' => []];
        $owners = app(RoutineOwners::class);

        return Inertia::render('Personal/RoutineEditor', [
            'routines' => $this->routines->editorList($uid),
            'selected' => is_string($r->query('id')) && preg_match('/^[0-9a-fA-F-]{36}$/', (string) $r->query('id')) ? (string) $r->query('id') : null,
            'kinds' => array_keys(RoutineFlow::KINDS),
            'tools' => app(RoutineTools::class)->available($uid),
            // The households and organizations the person may make routines for.
            'owners' => array_values(array_merge(
                array_map(fn ($id) => ['kind' => 'household', 'id' => $id, 'name' => $bodies['names'][$id] ?? ''], array_values(array_filter($bodies['household'], fn ($id) => $owners->mayForBody($uid, 'household', $id)))),
                array_map(fn ($id) => ['kind' => 'organization', 'id' => $id, 'name' => $bodies['names'][$id] ?? ''], $bodies['organization']),
            )),
            'limits' => ['max_steps' => Routines::MAX_STEPS, 'max_wait_minutes' => RoutineFlow::maxWaitMinutes(), 'max_steps_per_run' => RoutineFlow::maxSteps(),
                'repeat_min' => Routines::REPEAT_MIN, 'repeat_max' => Routines::REPEAT_MAX, 'max_choices' => AskStep::MAX_CHOICES, 'tool_values_max' => RoutineTools::MAX_VALUES],
            'ready' => RoutineFlow::ready(),
            'timezone' => (string) ($r->user()->timezone ?: config('app.timezone')),
        ]);
    }

    /** One routine, with the result of the person's newest run of it. */
    public function show(Request $r, string $id)
    {
        $d = $this->routines->detail((string) $r->user()->id, $id);
        abort_if($d === null, 404);

        return ['routine' => $d];
    }

    public function store(Request $r)
    {
        return $this->saved($r, null);
    }

    public function update(Request $r, string $id)
    {
        return $this->saved($r, $id);
    }

    public function destroy(Request $r, string $id)
    {
        abort_unless($this->routines->delete((string) $r->user()->id, $id), 404);

        return ['routines' => $this->routines->editorList((string) $r->user()->id)];
    }

    /** Runs the routine now, as the person who pressed the button. */
    public function run(Request $r, string $id)
    {
        $uid = (string) $r->user()->id;
        $said = $this->routines->run($uid, $id, 'button');
        abort_if($said === null, 404);

        return ['said' => $said, 'routine' => $this->routines->detail($uid, $id)];
    }

    /** A test run: nothing that changes something runs, and nothing is stored. */
    public function dry(Request $r, string $id)
    {
        $d = $r->validate(['answers' => 'nullable|array|max:'.Routines::MAX_STEPS, 'answers.*' => 'nullable|string|max:60']);
        $test = $this->routines->dryRun((string) $r->user()->id, $id, array_filter($d['answers'] ?? [], fn ($v, $k) => is_string($k) && is_string($v), ARRAY_FILTER_USE_BOTH));
        abort_if($test === null, 404);

        return ['test' => $test];
    }

    /** The routine as a file of the stored shape. */
    public function export(Request $r, string $id)
    {
        $file = $this->routines->export((string) $r->user()->id, $id);
        abort_if($file === null, 404);
        $name = preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $file['name'])) ?: 'routine';

        return response()->json($file, 200, ['Content-Disposition' => 'attachment; filename="routine-'.trim((string) $name, '-').'.json"'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    /** Reads a routine file and saves it as a new routine of the person, switched off until they switch it on. */
    public function import(Request $r)
    {
        $d = $r->validate(['file' => 'nullable|file|max:64', 'text' => 'nullable|string|max:'.RoutineFlow::MAX_FILE_BYTES]);
        $text = isset($d['file']) ? (string) file_get_contents($d['file']->getRealPath()) : (string) ($d['text'] ?? '');
        $parsed = RoutineFlow::parse($text);
        abort_if(is_string($parsed), 422, is_string($parsed) ? $parsed : '');
        $saved = $this->routines->store((string) $r->user()->id, null, $parsed);
        abort_if(is_string($saved), 422, is_string($saved) ? $saved : '');

        return ['id' => $saved['id'], 'routine' => $this->routines->detail((string) $r->user()->id, $saved['id']), 'routines' => $this->routines->editorList((string) $r->user()->id)];
    }

    /** Makes a new hook address. The secret in it is shown once. */
    public function hook(Request $r, string $id)
    {
        $made = app(RoutineHooks::class)->make((string) $r->user()->id, $id);
        abort_if(is_string($made), 422, is_string($made) ? $made : '');

        return ['hook' => ['url' => url($made['path']), 'hint' => $made['hint']]];
    }

    public function unhook(Request $r, string $id)
    {
        abort_unless(app(RoutineHooks::class)->remove((string) $r->user()->id, $id), 404);

        return ['hook' => null];
    }

    /** The person picks one choice of the question their run waits at. */
    public function answer(Request $r, string $run)
    {
        $d = $r->validate(['choice' => 'required|string|max:60']);

        return ['answered' => $this->routines->answer((string) $r->user()->id, $run, (string) $d['choice'])];
    }

    /** An incoming call to a hook address. No session: the secret in the address is the key. */
    public function incoming(Request $r, string $secret)
    {
        // Lane sec-signin (W-0655): unknown hook addresses are counted per address. A hold answers like an unknown address.
        $tries = app(\App\Services\Auth\SecretTries::class);
        if ($tries->held('hook_secret', null, $r)) {
            return response()->json(['accepted' => false], 404);
        }
        $state = app(RoutineHooks::class)->receive($secret, (string) $r->getContent());
        if ($state === 'unknown') {
            $tries->fail('hook_secret', null, $r);
        }

        return match ($state) {
            'started' => response()->json(['accepted' => true], 202),
            'refused' => response()->json(['accepted' => false, 'message' => __('The body must be a small JSON object of plain values.')], 422),
            default => response()->json(['accepted' => false], 404),
        };
    }

    private function saved(Request $r, ?string $id)
    {
        $d = $r->validate([
            'name' => 'required|string|max:80', 'phrase' => 'nullable|string|max:80',
            'steps' => 'required|array|min:1|max:'.Routines::MAX_STEPS,
            'run_at' => ['nullable', 'string', 'regex:/^([01][0-9]|2[0-3]):[0-5][0-9]$/'],
            'days' => 'nullable|array|max:7', 'days.*' => 'integer|between:1,7', 'enabled' => 'nullable|boolean',
            'repeat_minutes' => 'nullable|integer|between:'.Routines::REPEAT_MIN.','.Routines::REPEAT_MAX,
            'owner_kind' => 'nullable|string|in:'.implode(',', RoutineOwners::KINDS), 'owner_id' => 'nullable|uuid',
        ]);
        // The steps are checked by the engine, field by field, with the same rules as an imported file.
        $saved = $this->routines->store((string) $r->user()->id, $id, ['days' => $d['days'] ?? [], 'enabled' => $d['enabled'] ?? true, 'steps' => $r->input('steps')] + $d);
        abort_if(is_string($saved), 422, is_string($saved) ? $saved : '');

        return ['id' => $saved['id'], 'routine' => $this->routines->detail((string) $r->user()->id, $saved['id']), 'routines' => $this->routines->editorList((string) $r->user()->id)];
    }
}
