<?php

namespace App\Http\Controllers\Flows;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Voice\SpeechNotListening;
use App\Services\Flows\BoxClaim;
use App\Services\Flows\FlowActs;
use App\Services\Flows\FlowCitations;
use App\Services\Flows\Practice\PracticeCompletions;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowHosts;
use App\Services\Flows\FlowRefusal;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\FlowSpeech;
use App\Services\Node\BoxAddress;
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
 *   POST /api/flows/{flow}/next           {from, skip?}    goes on (the last step finishes the run);
 *                                                          skip: "Skip for now" on an optional step
 *   POST /api/flows/{flow}/back           {from}           one step back along the branch taken
 *   POST /api/flows/{flow}/restart                         from the first step again, answers kept
 *   POST /api/flows/{flow}/finish                          ends the run; answers {next}, and for practice {completion}
 *                                                          and {training}: the tracks whose training it completed
 *   POST /api/flows/{flow}/acts/{step}    {sealed?}        performs the act of an act step, once
 *                                                          (sealed: the step's sealed values, never kept)
 *   GET  /api/flows/{flow}/steps/{step}                    the words of an info step's read service
 *   POST /api/flows/{flow}/speak          {text | sample, voice}  the box's own voice (WAV)
 *   GET  /api/flow-runs/{run}                              one of the caller's own runs, by id
 * Every API call takes ?mode=real|practice and ?subject= (query or body); the default is real, ''.
 * A practice run rehearses its acts and reads (FlowActs, Practice/Rehearsal): nothing is saved but
 * the practice run itself and, when it finishes, the person's practice completion.
 *
 *   POST /api/flows/{flow}/handover       a run the box holds: a code to go on, on a phone; {url, seconds}
 *   POST /api/flows/{flow}/handover/take  {code}           the phone takes the run
 *   POST /api/flows/{flow}/handover/back                   the screen that offered it goes on again
 *
 * Who may call: a signed-in person, on their own runs (the holder is derived from the session,
 * never sent). A guest only when the host of the flow says the box holds the run (FlowHost::holder:
 * the first start, while the box has no account). Such a run belongs to the one device that
 * started it (BoxClaim): another device gets 423 and reads nothing.
 *
 * Lane GF7: the first start is a flow like the others (resources/flows/first-start.json, host
 * "first-start"). Its page address is /first-start (FlowHost::path); /flows/first-start opens it.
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
        $host = FlowHosts::of($def);
        // A flow with its own page address opens there (the first start: /first-start).
        $path = $host->path($def);
        if ($path !== null && '/'.trim($request->path(), '/') !== $path) {
            return redirect($path.($request->getQueryString() ? '?'.$request->getQueryString() : ''));
        }
        if (! FlowRuns::available()) {
            return redirect('/');
        }
        $holder = $host->holder($request, $def);
        if ($holder === null) {
            // The screen that handed the setup to a phone waits and connects at /pair (FirstStart\SetupScreen).
            $waits = (string) $def['id'] === 'first-start' && app(\App\Services\FirstStart\SetupScreen::class)->state($request) !== 'none';

            return redirect($waits ? '/pair' : '/login');
        }
        try {
            $row = $this->row($request, $def, $holder, false);
        } catch (FlowRefusal $e) {
            if ($e->status === 423) {
                // Another device runs this box's flow: this one reads nothing of it.
                return Inertia::render('Flows/Held', ['minutes' => BoxClaim::minutes(), 'flow' => (string) $def['id'],
                    'go_on_here' => BoxClaim::mayGoOnHere($request, $this->runs->row($def, $holder))]);
            }
            abort($e->status, $e->getMessage());
        }
        if ($request->boolean('again') && $host->again($def, $holder, $row)) {
            $row = $this->runs->restart($row, $def, $holder);
        } elseif (($to = $host->redirect($request, $def, $holder, $row)) !== null) {
            return redirect($to);
        }
        // Work row W-0866: a link may open the run at one step (`at`), for example the step where a
        // member chooses the vote. Only a step on the person's path now, in a run that is not finished.
        $at = $request->query('at');
        if (is_string($at) && preg_match(FlowRegistry::ID, $at) === 1 && $row->finished_at === null && $holder->isPerson()) {
            try {
                $row = $this->runs->moveTo($def, $row, $holder, $at);
            } catch (FlowRefusal) {
                // Not a step of this flow, or not on the path now: the run opens where it stands.
            }
        }

        return Inertia::render('Flows/Run', [
            'definition' => $this->flows->forPage($def),
            // Work row W-0889: a run on a live step opens in step with its event (FlowLive).
            'run' => app(\App\Services\Flows\FlowLive::class)->state($def, $holder->isPerson() ? $row : BoxClaim::shown($row), $holder),
            'signed_in' => $holder->isPerson(),
            'practice_built' => true,
            'citations' => (object) app(FlowCitations::class)->forFlow($def, (string) $row->subject_ref),
            'sources' => (object) app(FlowCitations::class)->sources($def),
            'completion' => $row->mode === 'practice' && $holder->isPerson()
                ? app(PracticeCompletions::class)->of((string) $holder->userId(), (string) $def['id']) : null,
        ] + $host->props($request, $def, $holder, $row));
    }

    public function state(Request $request, string $flow): JsonResponse
    {
        return $this->guard($request, $flow, fn ($def, $row, $holder) => $row, false);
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
        $d = $request->validate(['from' => ['required', 'string', 'regex:'.FlowRegistry::ID], 'skip' => ['sometimes', 'boolean']]);

        return $this->guard($request, $flow, fn ($def, $row, $holder) => $this->runs->next($def, $row, $holder, $d['from'], ! empty($d['skip'])));
    }

    public function back(Request $request, string $flow): JsonResponse
    {
        $d = $request->validate(['from' => ['required', 'string', 'regex:'.FlowRegistry::ID]]);

        return $this->guard($request, $flow, fn ($def, $row, $holder) => $this->runs->back($def, $row, $holder, $d['from']));
    }

    public function restart(Request $request, string $flow): JsonResponse
    {
        return $this->guard($request, $flow, function ($def, $row, $holder) {
            // A run the box holds starts again only when its host says so (the first start: never).
            if (! $holder->isPerson() && ! FlowHosts::of($def)->again($def, $holder, $row)) {
                throw new FlowRefusal(__('This run does not start again.'), 409);
            }

            return $this->runs->restart($row, $def, $holder);
        });
    }

    public function finish(Request $request, string $flow): JsonResponse
    {
        $next = '/';
        $completion = null;
        $training = [];

        $res = $this->guard($request, $flow, function ($def, $row, $holder) use (&$next, &$completion, &$training) {
            $done = $this->runs->finish($row, $def, $holder);
            // The page the finished flow opens: the host's answer, else the flow file's `done`.
            $next = FlowHosts::of($def)->done($def, $done, $holder) ?? (string) ($def['done'] ?? '/');
            if ($done->mode === 'practice' && $holder->isPerson()) {
                $completion = app(PracticeCompletions::class)->of((string) $holder->userId(), (string) $def['id']);
                // Ruling 2026-12-19: the tracks whose training this practice completed.
                $training = $holder->user !== null ? app(PracticeCompletions::class)->grants($holder->user, (string) $def['id']) : [];
            }

            return $done;
        });
        if ($res->getStatusCode() === 200) {
            $res->setData(['next' => $next, 'completion' => $completion, 'training' => $training] + (array) $res->getData(true));
        }

        return $res;
    }

    /** The address a phone opens to go on with this run (BoxClaim has the rules), or no address. */
    public function handover(Request $request, string $flow): JsonResponse
    {
        [$def, $holder] = $this->resolve($request, $flow);
        // Only the home-network address of the box: the code works nowhere else.
        $lan = $holder->isPerson() ? null : BoxAddress::lan();
        $code = $lan === null ? null : BoxClaim::offer($request, $this->runs->row($def, $holder));
        if ($code === null) {
            return response()->json(['url' => null, 'seconds' => null]);
        }
        $path = FlowHosts::of($def)->path($def) ?? '/flows/'.$def['id'];

        // Seconds, not a time: the clock of the screen that shows the code may be wrong.
        return response()->json(['url' => $lan.$path.'#'.$code, 'seconds' => BoxClaim::HANDOVER_MINUTES * 60])->header('Cache-Control', 'no-store');
    }

    public function takeOver(Request $request, string $flow): JsonResponse
    {
        $d = $request->validate(['code' => ['required', 'string', 'max:40']]);

        return $this->claim($request, $flow, fn (object $row) => BoxClaim::takeOver($request, $row, $d['code']));
    }

    public function goOnHere(Request $request, string $flow): JsonResponse
    {
        return $this->claim($request, $flow, fn (object $row) => BoxClaim::goOnHere($request, $row));
    }

    private function claim(Request $request, string $flow, \Closure $fn): JsonResponse
    {
        [$def, $holder] = $this->resolve($request, $flow);
        try {
            if ($holder->isPerson()) {
                throw new FlowRefusal(__('The setup of this box is on an account already.'), 409);
            }
            $fn($this->runs->row($def, $holder));
        } catch (FlowRefusal $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        return response()->json(['here' => true]);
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
            $row = $this->row($request, $def, $holder, false);

            return response()->json($this->acts->read($def, $row, $holder, $step));
        } catch (FlowRefusal $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }
    }

    public function speak(Request $request, string $flow): HttpResponse
    {
        [$def, $holder] = $this->resolve($request, $flow);
        try {
            $row = $this->row($request, $def, $holder, false);
        } catch (FlowRefusal $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }
        $d = $request->validate(FlowSpeech::rules());
        try {
            $speech = app(FlowSpeech::class);
            $wav = $speech->turn((string) $row->id, fn () => $speech->wav($d['text'] ?? null, ! empty($d['sample']), $d['voice'] ?? null, $d['lang'] ?? null));
            if ($wav === null) {
                return response()->noContent(); // a newer line came first: nobody hears this one
            }
        } catch (\App\Services\Assistant\Voice\NoBoxVoice $e) {
            // W-0839: the box has no voice for this language. The page says so and the browser's voice reads.
            return response()->json(['no_voice' => true, 'lang' => $e->lang, 'message' => $e->plain()], 409);
        } catch (SpeechNotListening $e) {
            $starting = $e->starting();
            // While the service starts, the page asks again and again: one log line, at the first failure.
            if (! $starting || $e->first) {
                report($e);
            }

            return response()->json($starting
                ? ['state' => 'starting', 'retry_seconds' => SpeechNotListening::RETRY_SECONDS,
                    'message' => __('The voice of this box is still starting. The words stay on the screen until then.')]
                : ['message' => __('The speech service of this box did not answer.')], 503);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => __('The speech service of this box did not answer.')], 503);
        }

        return response($wav, 200, ['Content-Type' => 'audio/wav', 'Cache-Control' => 'no-store']);
    }

    /** One of the caller's own runs, by id. Another holder's run is not found. */
    public function run(Request $request, string $run): JsonResponse
    {
        abort_unless(FlowRuns::available(), 409, __('This box has not run its database update yet.'));
        $user = $request->user();
        abort_if($user === null, 403, __('Sign in first.'));
        $holder = FlowHolder::person($user);
        $row = $this->runs->own($run, $holder);
        abort_if($row === null, 404);
        $def = $this->flows->get((string) $row->flow_id);
        abort_if($def === null, 404);

        return response()->json($this->runs->state($def, $row, $holder));
    }

    /** Resolves the flow and the holder, runs the change and answers the run's state. $write: the call changes the run. */
    private function guard(Request $request, string $flow, \Closure $fn, bool $write = true): JsonResponse
    {
        [$def, $holder] = $this->resolve($request, $flow);
        try {
            $row = $fn($def, $this->row($request, $def, $holder, $write), $holder);
        } catch (FlowRefusal $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        // Lane GF10: a box-held run no device has claimed shows its position only (BoxClaim::shown).
        $shown = $holder->isPerson() ? $row : BoxClaim::shown($row);

        // Work row W-0889: the poll of the page (the one read of this guard) answers the run in step
        // with its event: a live step is read again, and its stamp goes with the run (FlowLive).
        return response()->json($write ? $this->runs->state($def, $shown, $holder) : app(\App\Services\Flows\FlowLive::class)->state($def, $shown, $holder));
    }

    /** @return array{0: array, 1: FlowHolder} */
    private function resolve(Request $request, string $flow): array
    {
        abort_unless(FlowRuns::available(), 409, __('This box has not run its database update yet.'));
        $def = $this->flows->get($flow);
        abort_if($def === null, 404);
        $holder = FlowHosts::of($def)->holder($request, $def);
        abort_if($holder === null, 403, __('Sign in first.'));

        return [$def, $holder];
    }

    /**
     * The run of this request. A run the box holds before any account belongs to one device
     * (BoxClaim): another device is refused with 423, and a change by a device with no claim takes it.
     */
    private function row(Request $request, array $def, FlowHolder $holder, bool $write = true): object
    {
        $mode = (string) $request->input('mode', 'real');
        if (! in_array($mode, (array) ($def['modes'] ?? ['real']), true)) {
            throw new FlowRefusal(__('This flow has no :mode runs.', ['mode' => $mode]), 422);
        }
        $row = $this->runs->row($def, $holder, $mode, (string) $request->input('subject', ''));

        return $holder->isPerson() ? $row : BoxClaim::admit($request, $row, $write);
    }
}
