<?php

namespace App\Support;

use App\Exceptions\PageAbandoned;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * W-0672 (lane page-abort): the limits of one web request and the check that stops a page whose
 * browser has left.
 *
 * The state exists only while a web request runs. BoundPageWork makes it at the start of the
 * request and removes it at the end. A queue job, the scheduler, an artisan command, a migration
 * and the ETL never pass through BoundPageWork, so for them current() is null: no limit is set on
 * their database sessions and check() does nothing.
 *
 * Limits on the database session (PostgreSQL only; other drivers are recorded, not changed):
 *  - statement_timeout: a reading page (GET, HEAD, OPTIONS) gets cga.page_abort.read_statement_ms.
 *    A request that changes data gets cga.page_abort.write_statement_ms, 0 by default, so its
 *    statements are never cut. A reading page that has written gets the write limit for every
 *    later statement. A named route in cga.page_abort.route_ms, or a route with the
 *    RaisePageLimit middleware, gets a higher number.
 *  - client_connection_check_interval: while a statement runs, the database checks that the web
 *    worker is still connected. When the worker has ended, the statement is cancelled and an open
 *    transaction is rolled back by the database.
 * The limits are set just before the first statement of the request on each connection, so a
 * request that never reads the database never opens a connection for them.
 *
 * check(), called between the steps of the heavy reading pages, stops the page when the browser
 * has left (PHP's connection_aborted(), or ClientSocketProbe, which sees the closed FastCGI
 * connection without a write), or when the page has worked longer than cga.page_abort.read_budget_ms.
 * It never stops a request that changes data, a request that has written, or a request with an
 * open transaction.
 */
final class PageAbort
{
    /** Methods that only read. Any other method is a request that changes data. */
    public const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /** Statements that change data. A request stops being stoppable after one of these runs. */
    private const WRITE_WORDS = ['insert', 'update', 'delete', 'merge', 'upsert', 'replace', 'create', 'alter', 'drop', 'truncate', 'lock', 'copy', 'grant', 'revoke', 'vacuum', 'refresh', 'call'];

    private const LISTENING = 'page_abort.listening';

    /** @var \WeakMap<Connection, true>|null the connections that already carry the before-query hook */
    private static ?\WeakMap $hooked = null;

    private readonly float $startedAt;

    private readonly bool $safe;

    private bool $wrote = false;

    private int $incidental = 0;

    private bool $closed = false;

    private int $raisedMs = 0;

    /** @var array<string, int> connection name => transaction level at the start of the request */
    private array $startLevels = [];

    /** @var array<string, int> connection name => statement limit now set on its session */
    private array $applied = [];

    /** @var array<string, int> connection name => id of the PDO session that carries the limit */
    private array $appliedPdo = [];

    /** @var array<string, array{pdo: int, st: string, cc: string}> settings before the request (console runs only) */
    private array $saved = [];

    private function __construct(private readonly Request $request)
    {
        $this->startedAt = microtime(true);
        $this->safe = in_array(strtoupper($request->getMethod()), self::SAFE_METHODS, true);
    }

    /** Makes the state of this web request, hooks the open connections and the query events. */
    public static function begin(Request $request): self
    {
        $state = new self($request);
        app()->instance(self::class, $state);

        foreach (DB::getConnections() as $connection) {
            $state->startLevels[$connection->getName()] = $connection->transactionLevel();
            self::hook($connection);
        }

        if (! app()->bound(self::LISTENING)) {
            app()->instance(self::LISTENING, true);
            Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
                self::hook($event->connection);
            });
            Event::listen(QueryExecuted::class, function (QueryExecuted $event): void {
                self::current()?->noteQuery($event->sql);
            });
            Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event): void {
                // A rolled-back transaction also undoes a setting made inside it. Set it again on the next statement.
                self::current()?->forgetApplied($event->connection->getName());
            });
        }

        return $state;
    }

    /** The state of the web request now running, or null outside a web request. */
    public static function current(): ?self
    {
        return app()->bound(self::class) ? app(self::class) : null;
    }

    /**
     * Stops the page when its browser has left or its time is up. Does nothing outside a web
     * request, in a request that changes data, after a write, or inside an open transaction.
     *
     * @throws PageAbandoned
     */
    public static function check(): void
    {
        $state = self::current();
        if ($state === null) {
            return;
        }
        $reason = $state->stopReason();
        if ($reason !== null) {
            throw new PageAbandoned($reason, $state->elapsedMs(), $state->budgetMs());
        }
    }

    /**
     * Runs a small bookkeeping write (a view stamp, a priority mark) without making the page
     * unstoppable. Use it only for a single write the page may safely abandon after it is done.
     */
    public static function incidental(callable $write): mixed
    {
        $state = self::current();
        if ($state === null) {
            return $write();
        }
        $state->incidental++;
        try {
            return $write();
        } finally {
            $state->incidental--;
        }
    }

    /** Raises the statement limit of this request (RaisePageLimit). A lower number never lowers it. */
    public function raise(int $ms): void
    {
        $this->raisedMs = max($this->raisedMs, $ms);
    }

    /** Marks the browser connection as closed. The PHP server marks it through connection_aborted(). */
    public function markClosed(): void
    {
        $this->closed = true;
    }

    public function isSafe(): bool
    {
        return $this->safe;
    }

    public function hasWritten(): bool
    {
        return $this->wrote;
    }

    public function request(): Request
    {
        return $this->request;
    }

    /** @return array<string, int> connection name => statement limit set on its session */
    public function applied(): array
    {
        return $this->applied;
    }

    public function elapsedMs(): int
    {
        return (int) round((microtime(true) - $this->startedAt) * 1000);
    }

    /** The statement limit in force for this request, in milliseconds. 0 = no limit. */
    public function statementMs(): int
    {
        if (! $this->safe || $this->wrote) {
            // A reading page that has started to write keeps the write limit for its later statements.
            return max(0, (int) config('cga.page_abort.write_statement_ms', 0));
        }
        $base = max(0, (int) config('cga.page_abort.read_statement_ms', 60000));
        if ($base === 0) {
            return 0;
        }

        return max($base, $this->routeMs(), $this->raisedMs);
    }

    /** The whole time a reading page may work, in milliseconds. 0 = no limit. */
    public function budgetMs(): int
    {
        $budget = max(0, (int) config('cga.page_abort.read_budget_ms', 180000));
        if ($budget === 0) {
            return 0;
        }

        return max($budget, $this->statementMs());
    }

    /** Why the page should stop now: 'client_gone', 'page_budget', or null to go on. */
    public function stopReason(): ?string
    {
        if (! $this->safe || $this->wrote || $this->transactionOpen()) {
            return null;
        }
        if (! $this->closed && (connection_aborted() === 1 || app(ClientSocketProbe::class)->gone())) {
            // PHP sees the browser leave only on a write. The probe reads the closed FastCGI
            // connection from the kernel, so a page that is still reading stops too.
            $this->closed = true;
        }
        if ($this->closed) {
            return 'client_gone';
        }
        $budget = $this->budgetMs();
        if ($budget > 0 && $this->elapsedMs() > $budget) {
            return 'page_budget';
        }

        return null;
    }

    /** Rolls back every transaction the request opened and left open. Returns how many were rolled back. */
    public function rollBackOpen(): int
    {
        $count = 0;
        foreach (DB::getConnections() as $connection) {
            $start = $this->startLevels[$connection->getName()] ?? 0;
            try {
                while ($connection->transactionLevel() > $start) {
                    $connection->rollBack();
                    $count++;
                }
            } catch (\Throwable) {
                // A broken connection is rolled back by the database when it closes.
            }
        }

        return $count;
    }

    /** Puts back the session settings (console runs only) and removes the state. */
    public function finish(): void
    {
        foreach ($this->saved as $name => $before) {
            try {
                $connection = DB::connection($name);
                $pdo = $connection->getPdo();
                if (! $pdo instanceof \PDO || spl_object_id($pdo) !== $before['pdo']) {
                    continue;
                }
                $pdo->query("SELECT set_config('statement_timeout', ".$pdo->quote($before['st']).', false)');
                if ($before['cc'] !== '') {
                    $pdo->query("SELECT set_config('client_connection_check_interval', ".$pdo->quote($before['cc']).', false)');
                }
            } catch (\Throwable) {
                // The session closes with the process.
            }
        }
        if (self::current() === $this) {
            app()->forgetInstance(self::class);
        }
    }

    /**
     * Sets the limits of this request on one connection, once per connection and limit.
     * Called by the before-query hook, so the session is open at this point anyway.
     */
    public function applyTo(Connection $connection): void
    {
        $name = $connection->getName();
        $ms = $this->statementMs();
        if ($connection->getDriverName() !== 'pgsql') {
            // Only PostgreSQL has these session settings. The number is recorded for the tests.
            $this->applied[$name] = $ms;

            return;
        }

        try {
            $pdo = $connection->getPdo();
            if (! $pdo instanceof \PDO) {
                return;
            }
            if (array_key_exists($name, $this->applied) && $this->applied[$name] === $ms && ($this->appliedPdo[$name] ?? null) === spl_object_id($pdo)) {
                return;
            }
            if (app()->runningInConsole() && ! isset($this->saved[$name])) {
                // A console process keeps its session after the request. Keep the old values to put back.
                $row = $pdo->query("SELECT current_setting('statement_timeout') AS st, COALESCE((SELECT setting FROM pg_settings WHERE name = 'client_connection_check_interval'), '') AS cc")->fetch(\PDO::FETCH_ASSOC);
                $this->saved[$name] = ['pdo' => spl_object_id($pdo), 'st' => (string) ($row['st'] ?? '0'), 'cc' => (string) ($row['cc'] ?? '')];
            }

            $values = [];
            $check = max(0, (int) config('cga.page_abort.client_check_ms', 5000));
            $values['client_connection_check_interval'] = $check.'ms';
            if ($ms > 0) {
                // A limit of 0 leaves the session's own limit in place; it never removes one.
                $values['statement_timeout'] = $ms.'ms';
            }
            $cases = '';
            foreach ($values as $setting => $value) {
                $cases .= ' WHEN '.$pdo->quote($setting).' THEN '.$pdo->quote($value);
            }
            $names = implode(', ', array_map(fn (string $s) => $pdo->quote($s), array_keys($values)));
            // pg_settings holds only the settings this server knows, so an older server skips the
            // connection check without an error that would break an open transaction.
            $pdo->query("SELECT set_config(name, CASE name{$cases} END, false) FROM pg_settings WHERE name IN ({$names})");
            if ($ms === 0 && ($this->applied[$name] ?? 0) > 0 && ($this->appliedPdo[$name] ?? null) === spl_object_id($pdo)) {
                // This session carries the reading limit of this request and the request now writes:
                // back to the session's own limit, so the write is not cut.
                $pdo->query('RESET statement_timeout');
            }
            $this->applied[$name] = $ms;
            // A reconnect (lost connection, DB::reconnect) gives a new session without the limits.
            $this->appliedPdo[$name] = spl_object_id($pdo);
        } catch (\Throwable) {
            // The statement still runs. The server-side limits (php-fpm, nginx) still apply.
        }
    }

    /** Records that a statement changed data, unless it ran inside incidental(). */
    public function noteQuery(string $sql): void
    {
        if ($this->wrote || $this->incidental > 0) {
            return;
        }
        if (self::isWrite($sql)) {
            $this->wrote = true;
        }
    }

    public function forgetApplied(string $name): void
    {
        unset($this->applied[$name]);
    }

    /** True when a statement changes data: its first word, or a WITH that holds a data-changing part. */
    public static function isWrite(string $sql): bool
    {
        $text = ltrim($sql, " \t\n\r(");
        if (! preg_match('/^([a-z]+)/i', $text, $m)) {
            return false;
        }
        $first = strtolower($m[1]);
        if (in_array($first, self::WRITE_WORDS, true)) {
            return true;
        }
        if ($first === 'with') {
            return (bool) preg_match('/\b(insert\s+into|delete\s+from|update\s+\S+\s+set)\b/i', $text);
        }
        if ($first === 'select') {
            return (bool) preg_match('/\bfor\s+(update|no\s+key\s+update|share|key\s+share)\b/i', $text);
        }

        return false;
    }

    private function transactionOpen(): bool
    {
        foreach (DB::getConnections() as $connection) {
            if ($connection->transactionLevel() > ($this->startLevels[$connection->getName()] ?? 0)) {
                return true;
            }
        }

        return false;
    }

    private function routeMs(): int
    {
        $name = $this->request->route()?->getName();
        if (! is_string($name) || $name === '') {
            return 0;
        }
        $map = config('cga.page_abort.route_ms', []);

        return is_array($map) ? max(0, (int) ($map[$name] ?? 0)) : 0;
    }

    /** Adds the before-query hook to a connection once. The hook does nothing outside a web request. */
    private static function hook(Connection $connection): void
    {
        self::$hooked ??= new \WeakMap();
        if (isset(self::$hooked[$connection])) {
            return;
        }
        self::$hooked[$connection] = true;
        $connection->beforeExecuting(function ($query, $bindings, $conn): void {
            if ($conn instanceof Connection) {
                self::current()?->applyTo($conn);
            }
        });
    }
}
