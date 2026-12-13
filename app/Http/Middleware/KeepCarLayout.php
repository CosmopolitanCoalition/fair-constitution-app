<?php

namespace App\Http\Middleware;

use App\Services\Devices\DeviceDisplay;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a screen paired with the car layout on its short set of pages (W-0549).
 *
 * Only the opening of a page is checked. A page outside the set goes back to the car home page.
 * Data calls, pictures and sound are not touched: the pages of the set need them. This is a
 * layout rule for a driver, not a permission rule. The session has the rights of the person who
 * paired the screen, as on every paired screen.
 */
class KeepCarLayout
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! DeviceDisplay::isCar($request)) {
            return $next($request);
        }
        // Every page of this session gets the car frame instead of the usual shell.
        Inertia::share('car', fn () => DeviceDisplay::carProps());

        if ($this->opensPage($request) && ! $request->is(...DeviceDisplay::carPatterns())) {
            return redirect('/car');
        }

        return $next($request);
    }

    /** True when the browser asks for a page to show, not for data or a file inside a page. */
    private function opensPage(Request $request): bool
    {
        if (! $request->isMethod('GET')) {
            return false;
        }
        if ($request->headers->has('X-Inertia')) {
            return true;
        }
        $for = $request->headers->get('Sec-Fetch-Dest');
        if ($for !== null) {
            return $for === 'document';
        }

        return ! $request->expectsJson() && str_contains((string) $request->headers->get('Accept'), 'text/html');
    }
}
