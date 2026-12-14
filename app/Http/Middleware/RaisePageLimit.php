<?php

namespace App\Http\Middleware;

use App\Support\PageAbort;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * W-0672 (lane page-abort): raises the statement limit of one route that needs more time.
 * Use it as RaisePageLimit::class.':300' on a route (seconds). A route can also be raised by
 * name in cga.page_abort.route_ms. A lower number never lowers the limit, and a request that
 * changes data keeps its own limit (none by default).
 */
class RaisePageLimit
{
    public function handle(Request $request, Closure $next, string $seconds = '0'): Response
    {
        PageAbort::current()?->raise(max(0, (int) $seconds) * 1000);

        return $next($request);
    }
}
