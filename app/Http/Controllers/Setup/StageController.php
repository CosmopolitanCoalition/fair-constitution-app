<?php

namespace App\Http\Controllers\Setup;

use App\Http\Controllers\Controller;
use App\Services\Setup\SetupProgress;
use App\Support\SetupContext;
use App\Support\SetupRun;
use App\Support\SetupSteps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Setup flow wave V1: 'Run this stage again' (W-0775, design step R10), GET /setup/stage/{id}.
 *
 * The id is a stage id or a step id. A stage id sends the person to the first step of the stage
 * that shows for them. A step id opens the step with the current real values. The page stays open
 * after setup (the route is not under the setup lock and this controller never sends a finished
 * box home).
 *
 * A step the person is not asked answers 403. A step with a handler renders the page of the
 * handler in the mode 'again'; a step that is set once and done is locked. A step with no handler
 * renders Setup/StageCard: the title, the text, the state, and for a step set once its value and
 * the line that it cannot change here. A long step shows 'Resume' or 'Check for newer data' as a
 * link to the page that owns the task; this page never starts a task.
 */
class StageController extends Controller
{
    public function __construct(private readonly SetupProgress $progress) {}

    public function page(Request $request, string $id): Response|RedirectResponse
    {
        $ctx = SetupContext::real($request);

        if (in_array($id, SetupSteps::stages(), true)) {
            $first = $this->firstOfStage($id, $ctx);
            if ($first === null) {
                abort(404);
            }

            return redirect('/setup/stage/'.$first);
        }

        $row = SetupSteps::find($id);
        if ($row === null) {
            abort(404);
        }
        if (SetupSteps::hiddenReason($id, $ctx) !== null) {
            abort(403);
        }

        $user = $request->user();
        $halves = SetupSteps::scopes($id, $ctx);
        $state = $this->progress->state($id, $user, $halves);
        $repeat = (string) ($row['repeat'] ?? 'yes');
        [$next, $back] = $this->neighbours($id, $ctx);
        $handler = SetupSteps::handler($id);

        if ($handler !== null && $handler->component() !== '') {
            if (! $handler->authorize($request, $ctx)) {
                abort(403);
            }
            $probe = rescue(fn () => $handler->probe($user), null, false) ?? $state;
            $locked = $repeat === 'once' && $probe === 'done';

            return Inertia::render($handler->component(), $handler->props($request, $ctx) + [
                'setup' => SetupRun::props(SetupRun::AGAIN, $id, $ctx, [
                    'next_url' => $next,
                    'back_url' => $back,
                    'locked' => $locked,
                ]),
            ]);
        }

        $stored = $this->summary($id, $user, $halves);

        return Inertia::render('Setup/StageCard', [
            'step' => [
                'id' => $id,
                'stage' => (string) ($row['stage'] ?? ''),
                'kind' => (string) ($row['kind'] ?? 'offered'),
                'repeat' => $repeat,
                'state' => $state,
                'summary' => $stored,
                'locked' => $repeat === 'once' && $state === 'done',
                'markable' => in_array((string) ($row['kind'] ?? ''), ['offered', 'deeper'], true),
                // The page that owns a long task. Only a step with a real page has one today.
                'task_url' => $repeat === 'long' && $handler !== null && $handler->component() !== '' ? SetupRun::STEP_PATH.$id : null,
            ],
            'mark_url' => '/api/setup/steps/'.$id.'/state',
            'next_url' => $next,
            'back_url' => $back,
            'done_url' => SetupRun::DONE_URL,
        ]);
    }

    /** The first step of a stage that shows in this context, in the setup walk. */
    private function firstOfStage(string $stage, array $ctx): ?string
    {
        foreach (SetupSteps::visible($ctx, 'setup') as $id) {
            if ((SetupSteps::find($id)['stage'] ?? null) === $stage) {
                return $id;
            }
        }

        return SetupSteps::first($ctx, $stage);
    }

    /**
     * The next and the previous step of the same stage, as stage page addresses. At the ends of the
     * stage both go home.
     *
     * @return array{0: string, 1: string}
     */
    private function neighbours(string $id, array $ctx): array
    {
        $stage = SetupSteps::find($id)['stage'] ?? null;
        $out = [];
        foreach ([SetupSteps::next($id, $ctx), SetupSteps::back($id, $ctx)] as $other) {
            $out[] = $other !== null && (SetupSteps::find($other)['stage'] ?? null) === $stage
                ? '/setup/stage/'.$other
                : SetupRun::DONE_URL;
        }

        return $out;
    }

    /** The stored summary of a step for this person (no secret), or null. */
    private function summary(string $id, $user, array $halves): ?string
    {
        foreach ($this->progress->rows($user) as $row) {
            if ($row['step_id'] === $id && in_array($row['scope'], $halves, true) && $row['summary'] !== null) {
                return $row['summary'];
            }
        }

        return null;
    }
}
