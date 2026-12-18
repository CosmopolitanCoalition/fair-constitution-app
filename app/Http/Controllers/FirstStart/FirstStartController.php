<?php

namespace App\Http\Controllers\FirstStart;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Voice\SpeechStyle;
use App\Services\Assistant\Voice\Synthesizer;
use App\Services\Assistant\Voice\WavFile;
use App\Services\Assistant\Voice\WyomingSpeech;
use App\Services\FirstStart\FirstStart;
use App\Services\FirstStart\FirstStartContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Lane S1: the first start, a full-screen flow outside the app shell.
 *
 *   GET  /first-start                     the page (Pages/FirstStart/Flow.vue); ?again=1 starts it again
 *   GET  /api/first-start                 the run: mode, at, answers, finished
 *   PUT  /api/first-start/answer          {step, answer}  keeps the answer of a step with no handler
 *   PUT  /api/first-start/position        {at}            keeps the step on screen
 *   POST /api/first-start/finish          ends the run; answers {next}
 *   GET  /api/first-start/steps/{step}    the data of a step with a handler
 *   PUT  /api/first-start/steps/{step}    makes the choice real and keeps the answer
 *   POST /api/first-start/speak           {text | sample, voice}  the box's own voice says it (WAV)
 *
 * Who may call: before any account, any visitor of the box (mode box); after that, signed-in people
 * only. A guest on a box that has an owner gets 403 from the API and the sign-in page from /first-start.
 */
class FirstStartController extends Controller
{
    public function __construct(private readonly FirstStart $flow) {}

    public function page(Request $request): Response|RedirectResponse
    {
        if (! FirstStart::available()) {
            return redirect('/setup');
        }
        $ctx = FirstStart::context($request);
        if ($ctx === null) {
            return redirect('/login');
        }
        $again = $request->boolean('again');
        if ($again && $ctx->user !== null) {
            $this->flow->restart($ctx);
        }
        $run = $this->flow->run($ctx);
        if ($run['finished'] && ! $again) {
            return redirect($ctx->mode === FirstStart::MODE_BOX ? '/setup' : FirstStart::homeFor($run['answers']));
        }

        return Inertia::render('FirstStart/Flow', [
            'run' => $this->shape($run),
            'signed_in' => $ctx->user !== null,
            'box_name' => $this->boxName(),
        ]);
    }

    public function state(Request $request): JsonResponse
    {
        return response()->json($this->shape($this->flow->run($this->ctx($request))));
    }

    public function answer(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $d = $request->validate([
            'step' => ['required', 'string', 'regex:'.FirstStart::STEP_ID],
            'answer' => ['present', 'array'],
        ]);
        if (isset(FirstStart::HANDLERS[$d['step']])) {
            return response()->json(['message' => 'This step saves through its own address: /api/first-start/steps/'.$d['step'].'.'], 422);
        }
        try {
            $run = $this->flow->saveAnswer($ctx, $d['step'], $d['answer']);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->shape($run));
    }

    public function position(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $d = $request->validate(['at' => ['required', 'string', 'regex:'.FirstStart::STEP_ID]]);

        return response()->json($this->shape($this->flow->moveTo($ctx, $d['at'])));
    }

    public function finish(Request $request): JsonResponse
    {
        return response()->json(['next' => $this->flow->finish($this->ctx($request))]);
    }

    public function stepData(Request $request, string $step): JsonResponse
    {
        $ctx = $this->ctx($request);
        $handler = FirstStart::handler($step);
        abort_if($handler === null, 404);

        return response()->json($handler->data($ctx));
    }

    public function stepSave(Request $request, string $step): JsonResponse
    {
        $ctx = $this->ctx($request);
        $handler = FirstStart::handler($step);
        abort_if($handler === null, 404);
        $values = $request->validate($handler->rules($ctx));
        $answer = $handler->apply($ctx, $values);
        $run = $this->flow->saveAnswer($ctx, $step, $answer);

        return response()->json(['answer' => $answer, 'run' => $this->shape($run)]);
    }

    /**
     * The box's own voice says a caption of the flow, or the voice sample. The browser plays the WAV;
     * when this answers 503 (no speech service on this box) the browser speaks with its own voice.
     */
    public function speak(Request $request): HttpResponse
    {
        $this->ctx($request);
        $d = $request->validate([
            'text' => ['required_without:sample', 'nullable', 'string', 'max:400'],
            'sample' => ['sometimes', 'boolean'],
            'voice' => ['nullable', Rule::in(SpeechStyle::voiceNames())],
        ]);
        $voice = $d['voice'] ?? null;
        try {
            if (! empty($d['sample'])) {
                $wav = app(SpeechStyle::class)->hear($voice);
            } else {
                $tts = app()->bound(Synthesizer::class) ? app(Synthesizer::class) : new WyomingSpeech;
                $text = trim((string) $d['text']);
                $out = $voice !== null && method_exists($tts, 'synthesizeVoice') ? $tts->synthesizeVoice($text, $voice) : $tts->synthesize($text);
                $wav = WavFile::bytes((string) $out['pcm'], (int) $out['rate'], (int) $out['width'], (int) $out['channels']);
            }
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'The speech service of this box did not answer.'], 503);
        }

        return response($wav, 200, ['Content-Type' => 'audio/wav', 'Cache-Control' => 'no-store']);
    }

    private function ctx(Request $request): FirstStartContext
    {
        abort_unless(FirstStart::available(), 409, 'This box has not run its database update yet.');
        $ctx = FirstStart::context($request);
        abort_if($ctx === null, 403, 'Sign in first.');

        return $ctx;
    }

    /** The answers go out as an object, so an empty run is {} and never []. */
    private function shape(array $run): array
    {
        $run['answers'] = (object) $run['answers'];

        return $run;
    }

    private function boxName(): ?string
    {
        $settings = \App\Services\Node\FirstRun::peek();

        return $settings !== null && \App\Services\Node\FirstRun::named($settings) ? (string) $settings->instance_name : null;
    }
}
