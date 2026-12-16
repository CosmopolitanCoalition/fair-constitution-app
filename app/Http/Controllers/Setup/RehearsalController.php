<?php

namespace App\Http\Controllers\Setup;

use App\Http\Controllers\Controller;
use App\Support\DisplaySession;
use App\Support\SetupContext;
use App\Support\SetupSteps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Setup flow wave V1 (W-0767): the rehearsal of the setup flow. This is the stub of the
 * foundation; the rehearsal lane replaces it with the full page.
 *
 * Routes (middleware auth and SetupRehearsal):
 *   GET  /setup/rehearsal/{step?}               the page, for the owner signed in fully
 *   POST /api/setup/rehearsal/check/{step}      the same validation as the real save, no write
 */
class RehearsalController extends Controller
{
    public function page(Request $request, ?string $step = null): Response
    {
        abort_unless(DisplaySession::operator($request), 403);
        $ctx = SetupContext::rehearsal($request);
        if ($step !== null && SetupSteps::find($step) === null) {
            abort(404);
        }

        return Inertia::render('Setup/Rehearsal', [
            'rehearsal' => [
                'step' => $step ?? SetupSteps::first($ctx),
                'steps' => SetupSteps::visible($ctx),
            ],
        ]);
    }

    public function check(Request $request, string $step): JsonResponse
    {
        abort_unless(DisplaySession::operator($request), 403);
        $handler = SetupSteps::handler($step);
        if ($handler === null) {
            abort(404);
        }
        $ctx = SetupContext::rehearsal($request);
        $request->validate($handler->rules($request, $ctx));

        return response()->json(['ok' => true, 'rehearsal' => true]);
    }
}
