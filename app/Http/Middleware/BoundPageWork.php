<?php

namespace App\Http\Middleware;

use App\Support\PageAbort;
use App\Support\PageTooLong;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * W-0672 (lane page-abort): bounds the database work of every web request.
 *
 * Runs first for every HTTP request (global middleware). It never runs for a queue job, the
 * scheduler, an artisan command, a migration or the ETL, because those do not pass through the
 * HTTP kernel. For one request it:
 *  1. makes the request's PageAbort state, which sets the statement limit and the connection
 *     check on each database session just before its first statement;
 *  2. after the page has run, rolls back any transaction the request opened and left open;
 *  3. when a statement ran past its limit, or PageAbort::check() stopped the page, answers with
 *     the plain "this page took too long" page and records the stop with its route;
 *  4. puts the session settings back when the process outlives the request (tests, console).
 */
class BoundPageWork
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('cga.page_abort.enabled', true)) {
            return $next($request);
        }

        $state = PageAbort::begin($request);
        $response = null;
        $thrown = null;

        try {
            try {
                $response = $next($request);
            } catch (\Throwable $e) {
                $thrown = $e;
            }

            $rolledBack = $state->rollBackOpen();
            if ($rolledBack > 0) {
                Log::warning('A web request ended with an open transaction. It was rolled back.', [
                    'path' => '/'.ltrim($request->path(), '/'),
                    'method' => $request->getMethod(),
                    'transactions' => $rolledBack,
                ]);
            }

            // The router turns an exception into a response and keeps the exception on it.
            $cause = $thrown ?? ($response->exception ?? null);
            $kind = PageTooLong::kindOf($cause instanceof \Throwable ? $cause : null);
            if ($kind !== null) {
                return PageTooLong::respond($request, $state, $kind);
            }
            if ($thrown !== null) {
                throw $thrown;
            }

            return $response;
        } finally {
            $state->finish();
        }
    }
}
