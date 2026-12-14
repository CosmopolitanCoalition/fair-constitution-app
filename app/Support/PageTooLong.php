<?php

namespace App\Support;

use App\Exceptions\PageAbandoned;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * W-0672 (lane page-abort): the plain "this page took too long" answer and its record.
 *
 * kindOf() names why a request stopped:
 *  - 'statement_timeout' a database statement ran past the request's limit (SQLSTATE 57014),
 *  - 'client_gone'       the browser left and PageAbort::check() stopped the page,
 *  - 'page_budget'       the page worked past its whole time and PageAbort::check() stopped it.
 * Every stop is written to page_stop_events with the route, and to the log.
 */
final class PageTooLong
{
    /** PostgreSQL's code for a cancelled statement (a statement timeout or a cancel request). */
    public const CANCELLED = '57014';

    public static function kindOf(?\Throwable $e): ?string
    {
        for ($depth = 0; $e !== null && $depth < 5; $depth++, $e = $e->getPrevious()) {
            if ($e instanceof PageAbandoned) {
                return $e->reason;
            }
            if (self::isCancelledStatement($e)) {
                return 'statement_timeout';
            }
        }

        return null;
    }

    public static function isCancelledStatement(\Throwable $e): bool
    {
        if (! $e instanceof QueryException && ! $e instanceof \PDOException) {
            return false;
        }
        $state = is_array($e->errorInfo ?? null) ? (string) ($e->errorInfo[0] ?? '') : '';

        return $state === self::CANCELLED
            || (string) $e->getCode() === self::CANCELLED
            || str_contains($e->getMessage(), 'canceling statement due to statement timeout');
    }

    /** Records the stop, then answers with the plain page (or JSON for a JSON caller). */
    public static function respond(Request $request, PageAbort $state, string $kind): Response
    {
        self::record($request, $state, $kind);

        $message = __('This page took too long to load, so it stopped.');
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'too_long' => true,
                'retry' => true,
            ], 503, ['Retry-After' => '30']);
        }

        // A write is not repeated by a link. Its "try again" goes back to the page before, on this
        // site only: the Referer header is the caller's to set.
        $again = $request->fullUrl();
        if (! $state->isSafe()) {
            $home = url('/');
            $previous = url()->previous($home);
            $again = ($previous === $home || str_starts_with($previous, rtrim($home, '/').'/')) ? $previous : $home;
        }
        $html = '<!DOCTYPE html><html lang="'.e(str_replace('_', '-', app()->getLocale())).'"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1">'
            .'<title>'.e(__('This page took too long')).'</title>'
            .'<style>body{font-family:system-ui,sans-serif;max-width:36rem;margin:4rem auto;padding:0 1rem;line-height:1.5}'
            .'a.button{display:inline-block;padding:.6rem 1.2rem;border:1px solid currentColor;border-radius:.4rem;text-decoration:none}</style>'
            .'</head><body><main>'
            .'<h1>'.e(__('This page took too long')).'</h1>'
            .'<p>'.e($message).'</p>'
            .'<p>'.e(__('Nothing you saved was lost. Please try again in a moment.')).'</p>'
            .'<p><a class="button" href="'.e($again).'" target="_top">'.e(__('Try again')).'</a></p>'
            .'</main></body></html>';

        return response($html, 503, ['Content-Type' => 'text/html; charset=UTF-8', 'Retry-After' => '30']);
    }

    /** One row in page_stop_events and one log line. A failure to record never changes the answer. */
    public static function record(Request $request, PageAbort $state, string $kind): void
    {
        $route = $request->route();
        $routeName = is_object($route) && method_exists($route, 'getName') ? $route->getName() : null;
        $userId = null;
        try {
            $guard = auth()->guard();
            $userId = $guard->hasUser() ? (string) $guard->id() : null;
        } catch (\Throwable) {
            // A request with no session has no person to name.
        }
        $row = [
            'id' => (string) Str::uuid(),
            'kind' => $kind,
            'route_name' => $routeName !== null ? Str::limit((string) $routeName, 250, '') : null,
            'method' => strtoupper($request->getMethod()),
            'path' => Str::limit('/'.ltrim($request->path(), '/'), 500, ''),
            'user_id' => $userId,
            'limit_ms' => $kind === 'statement_timeout' ? $state->statementMs() : $state->budgetMs(),
            'elapsed_ms' => $state->elapsedMs(),
            'created_at' => now(),
        ];

        Log::warning('A page stopped before it finished.', $row);

        try {
            if (Schema::hasTable('page_stop_events')) {
                DB::table('page_stop_events')->insert($row);
            }
        } catch (\Throwable) {
            // The log line above holds the same facts.
        }
    }
}
