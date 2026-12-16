<?php

namespace App\Http\Controllers\Setup;

use App\Http\Controllers\Controller;
use App\Services\Setup\SetupProgress;
use App\Support\SetupContext;
use App\Support\SetupSteps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Setup flow wave V1 (W-0768): the one real save address of the setup flow.
 *
 * POST /api/setup/step/{step}. No auth middleware: the handler authorizes, because the owner
 * account step runs before any account exists. The rehearsal never comes here; it posts to
 * /api/setup/rehearsal/check/{step}, which runs the same rules and saves nothing.
 */
class StepController extends Controller
{
    public function save(Request $request, string $step): JsonResponse
    {
        $row = SetupSteps::find($step);
        $handler = $row === null ? null : SetupSteps::handler($step);
        if ($row === null || $handler === null) {
            abort(404);
        }
        $ctx = SetupContext::real($request);
        if (! $handler->authorize($request, $ctx)) {
            abort(403);
        }
        if (($row['repeat'] ?? 'yes') === 'once' && $handler->probe($request->user()) === 'done') {
            return response()->json(['error' => __('This is set once. It cannot change here.')], 409);
        }
        $data = $request->validate($handler->rules($request, $ctx));
        $out = $handler->save($request, $data, $ctx);

        if (class_exists(SetupProgress::class)) {
            $userId = $request->user()?->id === null ? null : (string) $request->user()->id;
            rescue(fn () => app(SetupProgress::class)->record($step, $userId, 'done', $out['summary'] ?? null), null, false);
        }

        return response()->json([
            'ok' => true,
            'next' => $out['next'] ?? null,
            'reload' => (bool) ($out['reload'] ?? false),
        ]);
    }
}
