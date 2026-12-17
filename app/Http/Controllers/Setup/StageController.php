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
 * A step the person is not asked answers 403. A step with a handler page renders that page in the
 * mode 'again'. Setup/StageCard shows instead for a step with no page, for a step whose handler
 * probe answers 'running' (a Resume link to /setup/walk/<step>, so no second copy starts), and for
 * a step set once that is done (its value, the line that it cannot change here, and a link to the
 * page that owns it). A long step shows 'Resume' or 'Check for newer data' as a link to the page
 * that owns the task; this page never starts a task.
 *
 * GET /setup/stage/all is the overview (design S9.12): every stage and every step that shows for
 * the person, with its state, done and skipped steps included. The Settings tile 'Setup' opens it,
 * and the ends of each stage lead back to it, so every stage stays reachable after the Finish
 * setting up card closes.
 */
class StageController extends Controller
{
    /** The id of the overview page. No stage and no step has this id. */
    public const OVERVIEW_ID = 'all';

    public const OVERVIEW_URL = '/setup/stage/'.self::OVERVIEW_ID;

    public function __construct(private readonly SetupProgress $progress) {}

    public function page(Request $request, string $id): Response|RedirectResponse
    {
        $ctx = SetupContext::real($request);

        if ($id === self::OVERVIEW_ID) {
            $card = $this->progress->card($ctx, $request->user());

            return Inertia::render('Setup/StageCard', [
                'overview' => [
                    'built' => true,
                    'continue' => $card['continue'],
                    'stages' => $card['stages'],
                ],
            ]);
        }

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

        $hasPage = $handler !== null && $handler->component() !== '';
        if ($hasPage && ! $handler->authorize($request, $ctx)) {
            abort(403);
        }
        $probe = $handler === null ? null : rescue(fn () => $handler->probe($user), null, false);
        $now = in_array($probe, ['done', 'running', 'not_started'], true) ? $probe : $state;
        $locked = $repeat === 'once' && $now === 'done';

        // The page of the handler opens in the mode 'again', except for a task that runs now (the
        // card offers Resume, so no second copy starts) and a step set once that is done (the card
        // shows its value and a link to the page that owns it).
        if ($hasPage && $now !== 'running' && ! $locked) {
            return Inertia::render($handler->component(), $handler->props($request, $ctx) + [
                'setup' => SetupRun::props(SetupRun::AGAIN, $id, $ctx, [
                    'next_url' => $next,
                    'back_url' => $back,
                    'locked' => false,
                ]),
            ]);
        }

        $stored = $this->summary($id, $user, $halves);
        // The page that owns the step: the real page of its handler.
        $ownerUrl = $hasPage ? SetupRun::STEP_PATH.$id : null;

        return Inertia::render('Setup/StageCard', [
            'step' => [
                'id' => $id,
                'stage' => (string) ($row['stage'] ?? ''),
                'kind' => (string) ($row['kind'] ?? 'offered'),
                'repeat' => $repeat,
                'state' => $hasPage ? $now : $state,
                'summary' => $stored,
                'locked' => $hasPage ? $locked : ($repeat === 'once' && $state === 'done'),
                'markable' => in_array((string) ($row['kind'] ?? ''), ['offered', 'deeper'], true),
                // Resume and 'Check for newer data' open the page that owns the task. A step with no
                // page of its own has none, so this card never offers a link that starts a task.
                'task_url' => $ownerUrl,
                'owner_url' => $ownerUrl,
            ],
            'mark_url' => '/api/setup/steps/'.$id.'/state',
            'next_url' => $next,
            'back_url' => $back,
            'done_url' => SetupRun::DONE_URL,
            'overview_url' => self::OVERVIEW_URL,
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
     * stage both go to the overview, which lists every stage.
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
                : self::OVERVIEW_URL;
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
