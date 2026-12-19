<?php

namespace App\Http\Middleware;

use App\Services\Education\SeatedMemberTrainingService;
use App\Services\Education\TrainingStart;
use App\Services\RoleService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Operator ruling 2026-12-19 (rubric flow-office-offer): "if they attempt to go into the module
 * and do the things, it'll just start the initial training there right away."
 *
 * On the pages that open the tools of an office (route parameter: the track of the office), a
 * person who holds a role of that track and has not completed its training is sent to the
 * training: the guided flow the track's lesson names, in practice mode (TrainingStart).
 *
 * Once for each sign-in session and track: the second visit opens the page, so a person can
 * still read it (a role gates acts, never the page). The first act is still refused by the act
 * gate, and that refusal carries the same link. A person with no role of the track, a guest, a
 * track with no published lesson and a request that is not a page visit pass unchanged.
 */
class StartOfficeTraining
{
    public function handle(Request $request, Closure $next, string $track): Response
    {
        $user = $request->user();
        if ($user === null || ! $request->isMethod('GET') || $request->expectsJson() && ! $request->header('X-Inertia')) {
            return $next($request);
        }
        $key = 'office_training_started.'.$track;
        if ($request->hasSession() && $request->session()->has($key)) {
            return $next($request);
        }
        try {
            $owed = app(SeatedMemberTrainingService::class)->owedTracks($user, app(RoleService::class)->rolesFor($user));
        } catch (\Throwable $e) {
            report($e); // A failed read never closes the page.

            return $next($request);
        }
        if (! in_array($track, $owed, true)) {
            return $next($request);
        }
        if ($request->hasSession()) {
            $request->session()->put($key, true);
        }

        return redirect(app(TrainingStart::class)->href($user, $track))
            ->with('status', __('This office has a short training. Complete it to use the tools of the office.'));
    }
}
