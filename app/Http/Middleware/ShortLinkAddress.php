<?php

namespace App\Http\Middleware;

use App\Support\ShortLinks;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lane qr-short-links (W-0698): the address of a shareable page takes the short code or the old
 * long id. Used as ShortLinkAddress::class.':<kind>,<route parameter>' on the page route.
 *
 * - A short code is turned into the row id before the route binds its model, so the page's own
 *   controller runs as before and keeps every permission check. An unknown code is 404.
 * - An old long id on a GET is sent on to the short address when the row has a code. A row
 *   without a code yet opens at the long address as before.
 *
 * bootstrap/app.php places this middleware before SubstituteBindings.
 */
class ShortLinkAddress
{
    public function handle(Request $request, Closure $next, string $kind, string $param): Response
    {
        $route = $request->route();
        $raw = $route?->parameter($param);
        if (! is_string($raw) || ! isset(ShortLinks::KINDS[$kind])) {
            return $next($request);
        }

        if (ShortLinks::isCode($raw)) {
            $id = ShortLinks::idFor($kind, $raw);
            abort_if($id === null, 404);
            $route->setParameter($param, $id);

            return $next($request);
        }

        if (ShortLinks::isUuid($raw) && ($request->isMethod('GET') || $request->isMethod('HEAD'))) {
            $code = ShortLinks::codeFor($kind, $raw);
            if ($code !== null) {
                return redirect($this->swap($request, $raw, $code), 301);
            }
        }

        return $next($request);
    }

    /** The same address with the long id replaced by the short code. The query stays. */
    private function swap(Request $request, string $id, string $code): string
    {
        $segments = explode('/', trim($request->path(), '/'));
        foreach ($segments as $i => $segment) {
            if (strcasecmp($segment, $id) === 0) {
                $segments[$i] = $code;
                break;
            }
        }
        $query = $request->getQueryString();

        return '/'.implode('/', $segments).($query !== null && $query !== '' ? '?'.$query : '');
    }
}
