<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RaisePageLimit;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Support\ClientSocketProbe;
use App\Support\PageAbort;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Lane page-abort (W-0672): a web page stops its database work when it takes too long or its
 * browser has left. Runs on the sqlite fixture connection. A statement timeout is a PostgreSQL
 * setting, so the timeout itself is shown by the driver's own error (SQLSTATE 57014) thrown from
 * a route; the number set on the session is shown through PageAbort::applied().
 */
class PageAbortTest extends TestCase
{
    /** Steps a test route finished before it stopped. */
    public static int $steps = 0;

    /** @var list<string> what a job or command saw: 'none' when no web limit was in force */
    public static array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$steps = 0;
        self::$seen = [];
        Schema::dropIfExists('page_stop_events');
        (require base_path('database/migrations/2027_01_05_190000_create_page_stop_events.php'))->up();
        Schema::dropIfExists('pgb_items');
        Schema::create('pgb_items', function ($t) {
            $t->increments('id');
            $t->string('label');
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        config([
            'cga.page_abort.enabled' => true,
            'cga.page_abort.read_statement_ms' => 60000,
            'cga.page_abort.write_statement_ms' => 0,
            'cga.page_abort.read_budget_ms' => 180000,
            'cga.page_abort.route_ms' => ['pgb.named' => 90000],
        ]);

        $this->defineRoutes();
    }

    private function defineRoutes(): void
    {
        // A reading page whose statement ran past its limit: PostgreSQL's own cancel error.
        Route::get('/_pgb/slow', function () {
            $driver = new \PDOException('SQLSTATE[57014]: Query canceled: 7 ERROR:  canceling statement due to statement timeout');
            $driver->errorInfo = ['57014', 7, 'ERROR:  canceling statement due to statement timeout'];
            throw new QueryException('pgsql', 'select pg_sleep(600)', [], $driver);
        })->name('pgb.slow');

        // A heavy page: many steps, each one a query, checked between steps.
        $loop = function () {
            foreach (range(1, 20) as $i) {
                if ($i === 3 && request()->boolean('close')) {
                    PageAbort::current()?->markClosed();
                }
                if ($i === 2 && request()->boolean('write')) {
                    DB::table('pgb_items')->insert(['label' => 'written']);
                }
                if (request()->boolean('slow')) {
                    usleep(3000);
                }
                PageAbort::check();
                DB::select('select 1');
                self::$steps++;
            }

            return response()->json(['steps' => self::$steps]);
        };
        Route::get('/_pgb/loop', $loop)->name('pgb.loop');
        Route::post('/_pgb/loop', $loop)->name('pgb.loop.write');
        Route::get('/_pgb/loop-in-transaction', function () use ($loop) {
            return DB::transaction(fn () => $loop());
        })->name('pgb.loop.transaction');

        // The limits in force for this request.
        $limits = function () {
            DB::select('select 1');
            $state = PageAbort::current();

            return response()->json([
                'statement_ms' => $state?->statementMs(),
                'budget_ms' => $state?->budgetMs(),
                'applied' => $state?->applied(),
            ]);
        };
        Route::get('/_pgb/limits', $limits)->name('pgb.limits');
        Route::post('/_pgb/limits', $limits)->name('pgb.limits.write');
        Route::get('/_pgb/raised', $limits)->middleware(RaisePageLimit::class.':300')->name('pgb.raised');
        Route::get('/_pgb/named', $limits)->name('pgb.named');
        Route::get('/_pgb/write-then-limits', function () use ($limits) {
            DB::table('pgb_items')->insert(['label' => 'stamp']);

            return $limits();
        })->name('pgb.write_then_limits');

        // A page that opens a transaction and never closes it.
        Route::get('/_pgb/left-open', function () {
            DB::beginTransaction();
            DB::table('pgb_items')->insert(['label' => 'never committed']);

            return response()->json(['ok' => true]);
        })->name('pgb.left_open');
    }

    public function test_a_statement_past_its_limit_gives_the_plain_page_and_a_record_with_the_route(): void
    {
        $this->get('/_pgb/slow')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '30')
            ->assertSee('This page took too long')
            ->assertSee('Try again');

        $row = DB::table('page_stop_events')->first();
        $this->assertNotNull($row, 'The stop is recorded.');
        $this->assertSame('statement_timeout', $row->kind);
        $this->assertSame('pgb.slow', $row->route_name);
        $this->assertSame('GET', $row->method);
        $this->assertSame('/_pgb/slow', $row->path);
        $this->assertSame(60000, (int) $row->limit_ms);
    }

    public function test_a_json_caller_gets_the_same_answer_as_json(): void
    {
        $this->getJson('/_pgb/slow')
            ->assertStatus(503)
            ->assertJson(['too_long' => true, 'retry' => true]);
        $this->assertSame(1, DB::table('page_stop_events')->where('kind', 'statement_timeout')->count());
    }

    public function test_the_check_stops_a_loop_when_the_connection_is_marked_closed(): void
    {
        $this->get('/_pgb/loop?close=1')->assertStatus(503)->assertSee('This page took too long');

        $this->assertSame(2, self::$steps, 'The loop stopped at the first check after the browser left.');
        $row = DB::table('page_stop_events')->first();
        $this->assertSame('client_gone', $row->kind);
        $this->assertSame('pgb.loop', $row->route_name);
    }

    /**
     * W-0672 done-when: the browser leaves while the page still reads the database. PHP has
     * written nothing, so connection_aborted() stays 0. The probe sees the closed FastCGI
     * connection and the page's remaining statements do not run.
     */
    public function test_the_page_stops_its_database_work_when_the_web_server_closed_the_connection(): void
    {
        $this->app->instance(ClientSocketProbe::class, new class extends ClientSocketProbe
        {
            public function gone(): bool
            {
                // The web server closes the connection after the page's second step.
                return PageAbortTest::$steps >= 2;
            }
        });
        $statements = 0;
        DB::listen(function ($q) use (&$statements) {
            if ($q->sql === 'select 1') {
                $statements++;
            }
        });

        $this->get('/_pgb/loop')->assertStatus(503);

        $this->assertSame(2, self::$steps, 'No step ran after the connection closed.');
        $this->assertSame(2, $statements, 'The 18 remaining database statements never ran.');
        $this->assertSame('client_gone', DB::table('page_stop_events')->value('kind'));
    }

    public function test_the_probe_reads_a_closed_fastcgi_connection_from_the_tcp_table(): void
    {
        $header = '  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode';
        $listen = '   0: 00000000:2328 00000000:0000 0A 00000000:00000000 00:00000000 00000000    33        0 1001 1 0 100 0 0 10 0';
        $open = '   1: 0300120A:2328 0400120A:9C40 01 00000000:00000000 00:00000000 00000000    33        0 1002 1 0 20 4 30 10 -1';
        $closed = '   1: 0300120A:2328 0400120A:9C40 08 00000000:00000000 00:00000000 00000000    33        0 1002 1 0 20 4 30 10 -1';
        $database = '   2: 0300120A:B2F0 0500120A:1538 08 00000000:00000000 00:00000000 00000000    33        0 1003 1 0 20 4 30 10 -1';
        $other = '   3: 0300120A:2328 0600120A:9C41 08 00000000:00000000 00:00000000 00000000    33        0 2002 1 0 20 4 30 10 -1';

        // The worker's connection to nginx is open: go on.
        $this->assertFalse(ClientSocketProbe::closedFrom(['1001', '1002', '1003'], ["$header\n$listen\n$open"]));
        // nginx closed it: stop.
        $this->assertTrue(ClientSocketProbe::closedFrom(['1001', '1002'], ["$header\n$listen\n$closed"]));
        // A closed database connection is not the browser: go on.
        $this->assertFalse(ClientSocketProbe::closedFrom(['1001', '1002', '1003'], ["$header\n$listen\n$open\n$database"]));
        // Another worker's closed connection on the same port is not this page: go on.
        $this->assertFalse(ClientSocketProbe::closedFrom(['1001', '1002'], ["$header\n$listen\n$open\n$other"]));
        // No listening socket among this process's sockets (a unix-socket pool): not known, go on.
        $this->assertFalse(ClientSocketProbe::closedFrom(['1002'], ["$header\n$closed"]));
    }

    public function test_the_probe_reads_the_sockets_of_the_process_and_only_under_php_fpm(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Needs symbolic links.');
        }
        $root = sys_get_temp_dir().'/pgb_proc_'.bin2hex(random_bytes(4));
        mkdir($root.'/self/fd', 0777, true);
        mkdir($root.'/self/net', 0777, true);
        symlink('socket:[1001]', $root.'/self/fd/0');
        symlink('socket:[1002]', $root.'/self/fd/4');
        symlink('/dev/null', $root.'/self/fd/1');
        file_put_contents($root.'/self/net/tcp', implode("\n", [
            '  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode',
            '   0: 00000000:2328 00000000:0000 0A 00000000:00000000 00:00000000 00000000    33        0 1001 1 0 100 0 0 10 0',
            '   1: 0300120A:2328 0400120A:9C40 08 00000000:00000000 00:00000000 00000000    33        0 1002 1 0 20 4 30 10 -1',
        ]));
        try {
            $this->assertTrue((new ClientSocketProbe($root, 'fpm-fcgi'))->gone());
            $this->assertFalse((new ClientSocketProbe($root, 'cli'))->gone(), 'Outside php-fpm the probe never stops a page.');
            $this->assertFalse((new ClientSocketProbe($root.'/missing', 'fpm-fcgi'))->gone());
        } finally {
            foreach (['fd/0', 'fd/4', 'fd/1', 'net/tcp'] as $f) {
                @unlink($root.'/self/'.$f);
            }
            @rmdir($root.'/self/fd');
            @rmdir($root.'/self/net');
            @rmdir($root.'/self');
            @rmdir($root);
        }
    }

    public function test_the_check_lets_a_page_with_its_browser_run_to_the_end(): void
    {
        $this->getJson('/_pgb/loop')->assertOk()->assertJson(['steps' => 20]);
        $this->assertSame(0, DB::table('page_stop_events')->count());
    }

    public function test_a_request_that_changes_data_is_never_cut_by_the_check(): void
    {
        $this->postJson('/_pgb/loop?close=1')->assertOk()->assertJson(['steps' => 20]);
        $this->assertSame(0, DB::table('page_stop_events')->count());
    }

    public function test_a_reading_page_that_has_started_to_write_is_not_cut(): void
    {
        $this->getJson('/_pgb/loop?write=1&close=1')->assertOk()->assertJson(['steps' => 20]);
        $this->assertSame(1, DB::table('pgb_items')->count());
    }

    public function test_a_page_inside_a_transaction_is_not_cut(): void
    {
        $this->getJson('/_pgb/loop-in-transaction?close=1')->assertOk()->assertJson(['steps' => 20]);
    }

    public function test_the_page_budget_stops_a_slow_reading_page(): void
    {
        config(['cga.page_abort.read_budget_ms' => 1, 'cga.page_abort.read_statement_ms' => 1]);

        $this->get('/_pgb/loop?slow=1')->assertStatus(503);

        $this->assertLessThan(20, self::$steps);
        $this->assertSame('page_budget', DB::table('page_stop_events')->value('kind'));
    }

    public function test_a_reading_page_gets_the_default_limit_and_a_write_gets_none(): void
    {
        $read = $this->getJson('/_pgb/limits')->assertOk()->json();
        $this->assertSame(60000, $read['statement_ms']);
        $this->assertSame(180000, $read['budget_ms']);
        $this->assertSame(60000, $read['applied'][DB::connection()->getName()], 'The limit is set on the session before the first statement.');

        $write = $this->postJson('/_pgb/limits')->assertOk()->json();
        $this->assertSame(0, $write['statement_ms'], 'A write is never cut by a statement limit by default.');
    }

    public function test_a_reading_page_that_has_written_gets_the_write_limit_after(): void
    {
        $after = $this->getJson('/_pgb/write-then-limits')->assertOk()->json();
        $this->assertSame(0, $after['statement_ms'], 'The statements after a write are not cut.');
        $this->assertSame(0, $after['applied'][DB::connection()->getName()]);
    }

    public function test_a_raised_route_number_is_honoured(): void
    {
        $raised = $this->getJson('/_pgb/raised')->assertOk()->json();
        $this->assertSame(300000, $raised['statement_ms']);
        $this->assertSame(300000, $raised['budget_ms'], 'The whole-page time is never below the statement limit.');
        $this->assertSame(300000, $raised['applied'][DB::connection()->getName()]);

        $named = $this->getJson('/_pgb/named')->assertOk()->json();
        $this->assertSame(90000, $named['statement_ms'], 'A route named in cga.page_abort.route_ms gets its number.');

        $plain = $this->getJson('/_pgb/limits')->assertOk()->json();
        $this->assertSame(60000, $plain['statement_ms'], 'Other routes keep the default.');
    }

    public function test_the_layers_of_the_district_map_get_the_raised_number(): void
    {
        $shipped = (require base_path('config/cga.php'))['page_abort']['route_ms'];
        config(['cga.page_abort.route_ms' => $shipped]);

        $layers = [
            'legislatures.revealed.geojson' => 'api/legislatures/{legislature_id}/revealed.geojson',
            'district-shapes.page' => 'api/district-shapes',
            'jurisdictions.children.geojson' => null,
        ];
        foreach ($layers as $name => $uri) {
            $real = Route::getRoutes()->getByName($name);
            $this->assertNotNull($real, "{$name} is the name of a real route.");
            if ($uri !== null) {
                $this->assertSame($uri, $real->uri());
            }

            // A probe page with the same route name shows the limit in force for that name.
            Route::get("/_pgb/layer/{$name}", function () {
                DB::select('select 1');

                return response()->json([
                    'name' => request()->route()->getName(),
                    'statement_ms' => PageAbort::current()?->statementMs(),
                ]);
            })->name($name);
            $seen = $this->getJson("/_pgb/layer/{$name}")->assertOk()->json();
            $this->assertSame($name, $seen['name']);
            $this->assertSame($shipped[$name], $seen['statement_ms']);
            $this->assertGreaterThan(60000, $seen['statement_ms'], "{$name} runs longer than an ordinary page.");
        }
    }

    public function test_a_transaction_left_open_is_rolled_back_when_the_request_ends(): void
    {
        $this->getJson('/_pgb/left-open')->assertOk();

        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(0, DB::table('pgb_items')->count(), 'The uncommitted insert is rolled back.');
    }

    public function test_a_queue_job_and_an_artisan_command_get_no_limit(): void
    {
        // A web request first, so the connection already carries the before-query hook.
        $this->getJson('/_pgb/limits')->assertOk();
        $this->assertNull(PageAbort::current(), 'The state ends with the request.');

        PageAbortProbeJob::dispatchSync();

        $this->app->make(ConsoleKernel::class)->registerCommand(new ClosureCommand('pgb:probe', function () {
            DB::select('select 1');
            PageAbortTest::$seen[] = PageAbort::current() === null ? 'none' : 'set';
        }));
        Artisan::call('pgb:probe');

        $this->assertSame(['none', 'none'], self::$seen);
        PageAbort::check();   // Outside a web request the check does nothing.
        $this->assertTrue(true);
    }

    public function test_the_write_reader_tells_writes_from_reads(): void
    {
        $this->assertTrue(PageAbort::isWrite('insert into t values (1)'));
        $this->assertTrue(PageAbort::isWrite('  UPDATE t SET a = 1'));
        $this->assertTrue(PageAbort::isWrite('with x as (delete from t returning *) select * from x'));
        $this->assertTrue(PageAbort::isWrite('select * from t where id = 1 for update'));
        $this->assertFalse(PageAbort::isWrite('select * from updates'));
        $this->assertFalse(PageAbort::isWrite('with x as (select 1) select * from x'));
        $this->assertFalse(PageAbort::isWrite('SET statement_timeout = 100'));
    }
}

/** A queued job that records whether a web limit was in force while it ran. */
class PageAbortProbeJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function handle(): void
    {
        DB::select('select 1');
        PageAbortTest::$seen[] = PageAbort::current() === null ? 'none' : 'set';
    }
}
