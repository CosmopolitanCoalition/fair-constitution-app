<?php

namespace App\Http\Middleware;

use App\Services\Node\NodeKits;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * W-0533 - refuses the pages of a kit the node operator switched off.
 * A page visit gets a plain "this is switched off on this node" page. A data call gets a
 * JSON answer. Both carry status 403. Paths no kit owns pass without a database read.
 * On a page that needs a sign-in, the sign-in check runs first: a guest is sent to sign in.
 */
class EnforceNodeKits
{
    public function __construct(private readonly NodeKits $kits) {}

    public function handle(Request $request, Closure $next): Response
    {
        $path = '/'.trim($request->path(), '/');
        if (NodeKits::kitForPath($path) === null) {
            return $next($request);
        }

        $kit = $this->kits->blocks($path);
        if ($kit === null) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => __('This is switched off on this box.'), 'kit' => $kit], 403);
        }

        return Inertia::render('Node/KitOff', ['kit' => $kit])->toResponse($request)->setStatusCode(403);
    }
}
