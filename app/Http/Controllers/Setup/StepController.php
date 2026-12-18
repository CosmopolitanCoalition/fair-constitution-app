<?php

namespace App\Http\Controllers\Setup;

use App\Http\Controllers\Controller;
use App\Services\Setup\SetupProgress;
use App\Services\Setup\Steps\StepPage;
use App\Support\SetupContext;
use App\Support\SetupRun;
use App\Support\SetupSteps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Setup flow wave V1 (W-0768): the one real save address of the setup flow, and the real page of
 * one step.
 *
 * POST /api/setup/step/{step}   the save. No auth middleware: the handler authorizes, because the
 *                               owner account step runs before any account exists.
 * GET  /setup/walk/{step}       the real page of the step (?run=again: 'Run this stage again').
 *                               No auth middleware, for the same reason.
 *
 * Both apply the step list filter for the real context first (SetupSteps::hiddenReason): a step
 * that is not asked of this person (a box step for a later person), a terminal row, a row asked
 * of nobody, a rehearsal tool row and a row of another box kind are refused before the handler
 * is asked. The handler then authorizes, and saves only the halves SetupSteps::scopes gives.
 *
 * Progress: after a save, one record per half (App\Services\Setup\SetupProgress, built by the
 * progress lane): record(string $step, string $scope, ?string $userId, string $state, ?string $summary).
 * $scope is 'box' (userId null: one row per box) or 'person' (userId of the person: one row per
 * person). A person half with nobody signed in is not recorded.
 *
 * The rehearsal never comes here; it posts to /api/setup/rehearsal/check/{step}, which runs the
 * same rules and saves nothing.
 */
class StepController extends Controller
{
    public function save(Request $request, string $step): JsonResponse
    {
        $handler = $this->handler($step);
        $ctx = SetupContext::real($request);
        if (($refused = $this->refusal($request, $step, $handler, $ctx)) !== null) {
            return response()->json(['error' => $refused], 403);
        }
        if ((SetupSteps::find($step)['repeat'] ?? 'yes') === 'once' && $handler->probe($request->user()) === 'done') {
            return response()->json(['error' => __('This is set once. It cannot change here.')], 409);
        }
        $data = $request->validate($handler->rules($request, $ctx));
        $out = $handler->save($request, $data, $ctx);

        if (class_exists(SetupProgress::class)) {
            $userId = $request->user()?->id === null ? null : (string) $request->user()->id;
            foreach (SetupSteps::scopes($step, $ctx) as $scope) {
                if ($scope === 'person' && $userId === null) {
                    continue;
                }
                $subject = $scope === 'person' ? $userId : null;
                rescue(fn () => app(SetupProgress::class)->record($step, $scope, $subject, 'done', $out['summary'] ?? null), null, false);
            }
        }

        return response()->json([
            'ok' => true,
            'next' => $out['next'] ?? null,
            'reload' => (bool) ($out['reload'] ?? false),
        ]);
    }

    public function page(Request $request, string $step): Response|RedirectResponse
    {
        // A step in the list with no page of its own opens its card. An old link to it never ends in a 404.
        if (SetupSteps::find($step) !== null && ! SetupSteps::hasPage($step)) {
            return redirect(SetupRun::CARD_PATH.$step);
        }
        $handler = $this->handler($step);
        if ($handler->component() === '') {
            abort(404);
        }
        $ctx = SetupContext::real($request);
        if ($this->refusal($request, $step, $handler, $ctx) !== null) {
            if ($request->user() === null) {
                // No account yet on this box: the setup entry. Accounts exist: sign in first.
                return redirect($ctx['role'] === 'owner' ? '/setup' : '/login');
            }
            abort(403);
        }
        $mode = $request->query('run') === 'again' ? SetupRun::AGAIN : SetupRun::REAL;
        // A step set once that is done shows its value locked: the save would answer 409.
        $once = (SetupSteps::find($step)['repeat'] ?? 'yes') === 'once';
        $locked = $once && rescue(fn () => $handler->probe($request->user()), null, false) === 'done';

        return Inertia::render($handler->component(), $handler->props($request, $ctx) + [
            'setup' => SetupRun::props($mode, $step, $ctx, ['locked' => $locked]),
        ]);
    }

    /** The handler of a step in the list. A step with no row or no handler answers 404. */
    private function handler(string $step): StepPage
    {
        $handler = SetupSteps::find($step) === null ? null : SetupSteps::handler($step);
        if ($handler === null) {
            abort(404);
        }

        return $handler;
    }

    /** The refusal text when this request may not see or save the step, or null. */
    private function refusal(Request $request, string $step, StepPage $handler, array $ctx): ?string
    {
        if (SetupSteps::hiddenReason($step, $ctx) !== null) {
            return __('This step is not asked of you on this box.');
        }
        if (! $handler->authorize($request, $ctx)) {
            return __('You cannot answer this step.');
        }

        return null;
    }
}
