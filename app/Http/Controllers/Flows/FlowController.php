<?php

namespace App\Http\Controllers\Flows;

use App\Http\Controllers\Controller;
use App\Services\FirstStart\FirstStart;
use App\Services\Flows\FlowActs;
use App\Services\Flows\FlowCitations;
use App\Services\Flows\Practice\PracticeCompletions;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowRefusal;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\FlowSpeech;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Lane GF1: one page and one API for every guided flow (resources/flows/<id>.json).
 *
 *   GET  /flows/{flow}                    the page (Pages/Flows/Run.vue); ?mode=practice, ?subject=, ?again=1
 *   GET  /api/flows/{flow}                the run: at, answers, acts, path, finished
 *   PUT  /api/flows/{flow}/answer         {step, answer}   keeps the answer of a choice, input or own step
 *   PUT  /api/flows/{flow}/position       {at}             keeps the step on screen
 *   POST /api/flows/{flow}/next           {from}           goes on (the last step finishes the run)
 *   POST /api/flows/{flow}/back           {from}           one step back along the branch taken
 *   POST /api/flows/{flow}/restart                         from the first step again, answers kept
 *   POST /api/flows/{flow}/finish                          ends the run; answers {next}, and {completion} for practice
 *   POST /api/flows/{flow}/acts/{step}    {sealed?}        performs the act of an act step, once
 *                                                          (sealed: the step's sealed values, never kept)
 *   GET  /api/flows/{flow}/steps/{step}                    the words of an info step's read service
 *   POST /api/flows/{flow}/speak          {text | sample, voice}  the box's own voice (WAV)
 *   GET  /api/flow-runs/{run}                              one of the caller's own runs, by id
 * Every API call takes ?mode=real|practice and ?subject= (query or body); the default is real, ''.
 * A practice run rehearses its acts and reads (FlowActs, Practice/Rehearsal): nothing is saved but
 * the practice run itself and, when it finishes, the person's practice completion.
 *
 * Who may call: a signed-in person, on their own runs (the holder is derived from the session,
 * never sent). A guest only for a flow whose holders name the box, while the box has no account.
 * The first start keeps its own page and API (/first-start); /flows/first-start opens it.
 */
class FlowController extends Controller
{
    public function __construct(
        private readonly FlowRegistry $flows,
        private readonly FlowRuns $runs,
        private readonly FlowActs $acts,
    ) {}

    public function page(Request $request, string $flow): Response|RedirectResponse
    {
        $def = $this->flows->get($flow);
        abort_if($def === null, 404);
        if (($def['runs'] ?? FlowRuns::TABLE) === 'first_start_runs') {
            return redirect(FirstStart::PATH);
        }
        if (! FlowRuns::available()) {
            return redirect('/');
        }
        $holder = $this->holder($request, $def);
        if ($holder === null) {
            return redirect('/login');
        }
        try {
            $row = $this->row($request, $def, $holder);
        } catch (FlowRefusal $e) {
            abort($e->status, $e->getMessage());
        }
        if ($request->boolean('again') && $row->finished_at !== null) {
            $row = $this->runs->restart($row);
        }

        return Inertia::render('Flows/Run', [
            'definition' => $this->flows->forPage($def),
            'run' => $this->runs->state($def, $row, $holder),
            'signed_in' => $holder->isPerson(),
            'practice_built' => true,
            'citations' => (object) app(FlowCitations::class)->forFlow($def, (string) $row->subject_ref),
            'completion' => $row->mode === 'practice' && $holder->isPerson()
                ? app(PracticeCompletions::class)->of((string) $holder->userId(), (string) $def['id']) : null,
        ]);
    }

    public function state(Request $request, string $flow): JsonResponse
    {
        return $this->guard($request, $flow, fn ($def, $row, $holder) => $row);
    }

    public function answer(Request $request, string $flow): JsonResponse
    {
        $d = $request->validate(['step' => ['required', 'string', 'regex:'.FlowRegistry::ID], 'answer' => ['present', 'array']]);

        return $this->guard($request, $flow, fn ($def, $row, $holder) => $this->runs->answer($def, $row, $holder, $d['step'], $d['answer']));
    }

    public function position(Request $request, string $flow): JsonResponse
    {
        $d = $request->validate(['at' => ['required', 'string', 'regex:'.FlowRegistry::ID]]);

        return $this->guard($request, $flow, fn ($def, $row, $holder) => $this->runs->moveTo($def, $row, $holder, $d['at']));
    }

    public function next(Request $request, string $flow): JsonResponse
    {
        $d = $request->validate(['from' => ['required', 'string', 'regex:'.FlowRegistry::ID]]);

        return $this->guard($request, $flow, fn ($def, $row, $holder) => $this->runs->next($def, $row, $holder, $d['from']));
    }

    public function back(Request $request, string $flow): JsonResponse
    {
        $d = $request->validate(['from' => ['required', 'string', 'regex:'.FlowRegistry::ID]]);

        return $this->guard($request, $flow, fn ($def, $row, $holder) => $this->runs->back($def, $row, $holder, $d['from']));
    }

    public function restart(Request $request, string $flow): JsonResponse
    {
        return $this->guard($request, $flow, fn ($def, $row, $holder) => $this->runs->restart($row));
    }

    public function finish(Request $request, string $flow): JsonResponse
    {
        $next = '/';
        $completion = null;

        $res = $this->guard($request, $flow, function ($def, $row, $holder) use (&$next, &$completion) {
            $next = (string) ($def['done'] ?? '/');
            $done = $this->runs->finish($row, $def, $holder);
            if ($done->mode === 'practice' && $holder->isPerson()) {
                $completion = app(PracticeCompletions::class)->of((string) $holder->userId(), (string) $def['id']);
            }

            return $done;
        });
        if ($res->getStatusCode() === 200) {
            $res->setData(['next' => $next, 'completion' => $completion] + (array) $res->getData(true));
        }

        return $res;
    }

    public function act(Request $request, string $flow, string $step): JsonResponse
    {
        $out = null;
        // Lane GF3-B: the sealed values of a step (a ballot's rankings) come with this request only
        // and are never kept (FlowActs::sealedValues).
        $sealed = $request->input('sealed');
        $res = $this->guard($request, $flow, function ($def, $row, $holder) use ($step, &$out, $sealed) {
            $out = $this->acts->perform($def, $row, $holder, $step, is_array($sealed) ? $sealed : null);

            return $this->runs->fresh($row);
        });
        if ($res->getStatusCode() === 200 && $out !== null) {
            $res->setData(['act' => $out['record'], 'again' => $out['again']] + (isset($out['receipt']) ? ['receipt' => $out['receipt']] : [])
                + (array) $res->getData(true));
        }

        return $res;
    }

    public function stepData(Request $request, string $flow, string $step): JsonResponse
    {
        [$def, $holder] = $this->resolve($request, $flow);
        try {
            $row = $this->row($request, $def, $holder);

            return response()->json($this->acts->read($def, $row, $holder, $step));
        } catch (FlowRefusal $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }
    }

    public function speak(Request $request, string $flow): HttpResponse
    {
        $this->resolve($request, $flow);
        $d = $request->validate(FlowSpeech::rules());
        try {
            $wav = app(FlowSpeech::class)->wav($d['text'] ?? null, ! empty($d['sample']), $d['voice'] ?? null);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'The speech service of this box did not answer.'], 503);
        }

        return response($wav, 200, ['Content-Type' => 'audio/wav', 'Cache-Control' => 'no-store']);
    }

    /** One of the caller's own runs, by id. Another holder's run is not found. */
    public function run(Request $request, string $run): JsonResponse
    {
        abort_unless(FlowRuns::available(), 409, 'This box has not run its database update yet.');
        $user = $request->user();
        abort_if($user === null, 403, 'Sign in first.');
        $holder = FlowHolder::person($user);
        $row = $this->runs->own($run, $holder);
        abort_if($row === null, 404);
        $def = $this->flows->get((string) $row->flow_id);
        abort_if($def === null, 404);

        return response()->json($this->runs->state($def, $row, $holder));
    }

    /** Resolves the flow and the holder, runs the change and answers the run's state. */
    private function guard(Request $request, string $flow, \Closure $fn): JsonResponse
    {
        [$def, $holder] = $this->resolve($request, $flow);
        try {
            $row = $fn($def, $this->row($request, $def, $holder), $holder);
        } catch (FlowRefusal $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        return response()->json($this->runs->state($def, $row, $holder));
    }

    /** @return array{0: array, 1: FlowHolder} */
    private function resolve(Request $request, string $flow): array
    {
        abort_unless(FlowRuns::available(), 409, 'This box has not run its database update yet.');
        $def = $this->flows->get($flow);
        abort_if($def === null, 404);
        abort_if(($def['runs'] ?? FlowRuns::TABLE) !== FlowRuns::TABLE, 404, 'This flow keeps its own runs.');
        $holder = $this->holder($request, $def);
        abort_if($holder === null, 403, 'Sign in first.');

        return [$def, $holder];
    }

    private function row(Request $request, array $def, FlowHolder $holder): object
    {
        $mode = (string) $request->input('mode', 'real');
        if (! in_array($mode, (array) ($def['modes'] ?? ['real']), true)) {
            throw new FlowRefusal('This flow has no '.$mode.' runs.', 422);
        }

        return $this->runs->row($def, $holder, $mode, (string) $request->input('subject', ''));
    }

    private function holder(Request $request, array $def): ?FlowHolder
    {
        $holders = (array) ($def['holders'] ?? []);
        $user = $request->user();
        if ($user !== null) {
            return in_array('person', $holders, true) ? FlowHolder::person($user) : null;
        }

        return in_array('box', $holders, true) && FirstStart::boxOpen() ? FlowHolder::box() : null;
    }
}
