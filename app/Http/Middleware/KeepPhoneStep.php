<?php

namespace App\Http\Middleware;

use App\Services\Integrations\PhoneSteps;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Work row W-1108. Keeps a phone that was signed in by the code on a screen inside its one step.
 *
 * Such a session carries the step (PhoneSteps::SESSION). It reaches the guide of that one connection
 * and the pages of the step (PhoneSteps::allows). Every other address goes back to the page of the
 * step. When the time of the step is over the phone is signed out. A session with no step passes at
 * once, so nothing changes for any other device.
 */
class KeepPhoneStep
{
    public function handle(Request $request, Closure $next): Response
    {
        $step = PhoneSteps::ofSession($request);
        if ($step === null) {
            return $next($request);
        }
        if ((int) $step['until'] < now()->getTimestamp() || $request->user() === null) {
            app(PhoneSteps::class)->close((string) $step['id'], (string) ($request->user()?->id ?? ''));
            Auth::guard('web')->logoutCurrentDevice(); // the person stays signed in on the other devices
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $this->refuse($request, __('The time of this step is over. Scan the code on the screen again.'), '/phone-step/over');
        }
        if (PhoneSteps::allows($request, $step)) {
            return $next($request);
        }

        return $this->refuse($request, __('This phone is signed in for one step only. Use the screen for anything else.'), '/phone-step');
    }

    /** A page request goes to the page of the step. Anything else gets a plain refusal. */
    private function refuse(Request $request, string $message, string $to): Response
    {
        if ($request->header('X-Inertia')) {
            return response('', 409, ['X-Inertia-Location' => $to]);
        }
        if ($request->isMethodSafe() && ! $request->expectsJson() && ! $request->ajax()) {
            return redirect($to);
        }

        return response()->json(['message' => $message], 403);
    }
}
