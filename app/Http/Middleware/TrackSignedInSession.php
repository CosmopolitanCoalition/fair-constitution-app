<?php

namespace App\Http\Middleware;

use App\Services\Auth\SessionRegistry;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the list of signed-in sessions current, and ends a session the person signed out from
 * another device. The check is one cache read. A failure of the registry never blocks a request.
 */
class TrackSignedInSession
{
    public function __construct(private readonly SessionRegistry $registry) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! Auth::guard('web')->check()) {
            return $next($request);
        }
        try {
            $ended = $this->registry->revoked(SessionRegistry::hash($request));
        } catch (\Throwable) {
            $ended = false;
        }
        if ($ended) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson() ? response()->json(['message' => 'Unauthenticated.'], 401) : redirect('/login');
        }
        try {
            // A self-contained "last seen" stamp. It must not make a reading page unstoppable
            // (lane page-abort, W-0672: PageAbort::check() skips a request that has written).
            \App\Support\PageAbort::incidental(fn () => $this->registry->touch($request, (string) Auth::guard('web')->id()));
        } catch (\Throwable) {
            // The table is absent on a box that has not migrated yet. The request goes on.
        }

        return $next($request);
    }
}
