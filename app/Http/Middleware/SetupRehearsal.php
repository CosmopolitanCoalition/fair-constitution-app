<?php

namespace App\Http\Middleware;

use App\Support\SetupRun;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Setup flow wave V1 (W-0767): the rehearsal switch.
 *
 * Marks the request as a rehearsal (the request attribute setup_run = rehearsal) and watches every
 * statement the request sends to the database. A statement that writes (insert, update, delete,
 * replace, truncate, alter, drop, create) goes to SetupRun::noteWrite. The tables sessions, cache
 * and cache_locks are left out: other middleware writes them on any request.
 *
 * Under the tests and any console run (runningInConsole) a write throws a RuntimeException, so a
 * test fails on it. A web request writes one warning 'setup.rehearsal.write' to the log.
 * In the rehearsal no code calls StepPage::save; that is the structural rule. This listener is
 * the pin.
 */
class SetupRehearsal
{
    public const WRITE_VERBS = ['insert', 'update', 'delete', 'replace', 'truncate', 'alter', 'drop', 'create'];

    public const IGNORED_TABLES = ['sessions', 'cache', 'cache_locks'];

    /** The container key that remembers that the listener is registered. */
    private const LISTENING = 'setup.rehearsal.listening';

    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(SetupRun::ATTRIBUTE, SetupRun::REHEARSAL);
        self::listen();
        SetupRun::begin();
        try {
            return $next($request);
        } finally {
            SetupRun::end();
        }
    }

    /** True when the statement writes to a table that is not left out. */
    public static function isWrite(string $sql): bool
    {
        $text = strtolower(ltrim($sql));
        $verb = strtok($text, " \t\r\n(");
        if (! in_array($verb, self::WRITE_VERBS, true)) {
            return false;
        }
        $tables = implode('|', array_map(fn ($t) => preg_quote($t, '/'), self::IGNORED_TABLES));

        return ! preg_match('/^(?:insert\s+(?:or\s+\w+\s+)?into|update|delete\s+from|replace\s+into)\s+[`"\[]?('.$tables.')[`"\]]?(?:\s|\(|$)/', $text);
    }

    private static function listen(): void
    {
        $app = app();
        if ($app->bound(self::LISTENING)) {
            return;
        }
        $app->instance(self::LISTENING, true);
        DB::listen(function (QueryExecuted $query): void {
            if (! SetupRun::active() || ! self::isWrite($query->sql)) {
                return;
            }
            SetupRun::noteWrite($query->sql);
            // The test run and any console run throw. runningUnitTests() alone is not enough: the
            // app container exports APP_ENV=local, and phpunit.xml does not force APP_ENV=testing, so
            // there it is false. A real rehearsal request comes through PHP-FPM, never the console.
            if (app()->runningUnitTests() || app()->runningInConsole()) {
                throw new \RuntimeException(__('The setup rehearsal wrote to the database: :sql', ['sql' => $query->sql]));
            }
            Log::warning('setup.rehearsal.write', ['sql' => $query->sql]);
        });
    }
}
