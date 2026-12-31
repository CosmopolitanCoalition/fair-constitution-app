<?php

namespace Tests\Unit;

use App\Console\Commands\ClockTickCommand;
use App\Console\Commands\ClockWorkCommand;
use App\Support\Clock\ClockGuard;
use App\Support\Clock\PresenceEventMutex;
use App\Support\Clock\ProcessPresence;
use Illuminate\Console\OutputStyle;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The clock of the box (clock:work, clock:tick, the presence guard). DB-free.
 *
 * The fault it closes (Voyager 2026-12-16): a new run started every minute while earlier runs
 * still lived, 332 processes stacked, the box swapped until it stopped answering.
 *
 * The process table is a folder (/proc). Most tests give the guard a folder of their own, so
 * "a process is alive" and "a process is gone" are exact and the tests run on any system.
 */
class ClockTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        ClockGuard::register();
        $this->dir = sys_get_temp_dir().'/fc-clock-'.getmypid().'-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/proc/self', 0777, true);
        file_put_contents($this->dir.'/proc/self/stat', $this->stat(getmypid(), '1000'));
        $this->process(getmypid(), '1000', "php\0vendor/bin/phpunit\0");
    }

    protected function tearDown(): void
    {
        $this->remove($this->dir);
        parent::tearDown();
    }

    // ── the process table ────────────────────────────────────────────────

    public function test_a_command_line_gives_the_name_of_its_artisan_command(): void
    {
        $this->assertSame('timers:fire', ProcessPresence::identityOfCommandLine("/usr/local/bin/php\0artisan\0timers:fire\0"));
        $this->assertSame('node:relay-config --refresh', ProcessPresence::identityOfCommandLine("php\0artisan\0node:relay-config\0--refresh\0"));
        // A branch of the tick carries its name as one title string.
        $this->assertSame('messages:deliver', ProcessPresence::identityOfCommandLine("php artisan messages:deliver\0\0\0"));
        // The shell that started a command is not the command.
        $this->assertNull(ProcessPresence::identityOfCommandLine("sh\0-c\0('/usr/local/bin/php' 'artisan' timers:fire > '/dev/null' 2>&1 ; '/usr/local/bin/php' 'artisan' schedule:finish \"x\" \"$?\") > '/dev/null' 2>&1 &\0"));
        $this->assertNull(ProcessPresence::identityOfCommandLine("/sbin/docker-init\0--\0/usr/local/bin/fc-entrypoint.sh\0php\0artisan\0clock:work\0"));

        $this->assertSame('timers:fire', ProcessPresence::identityOfEventCommand("'/usr/local/bin/php' 'artisan' timers:fire"));
        $this->assertSame('account:upkeep --seconds=60', ProcessPresence::identityOfEventCommand("'/usr/local/bin/php' 'artisan' account:upkeep --seconds=60"));
        $this->assertSame('db:warm-hot --if-restarted --unless-busy', ProcessPresence::identityOfEventCommand('"C:\\php\\php.exe" "artisan" db:warm-hot --if-restarted --unless-busy'));
        $this->assertNull(ProcessPresence::identityOfEventCommand(null));
    }

    public function test_a_live_process_is_seen_and_a_dead_one_is_not(): void
    {
        $presence = new ProcessPresence($this->dir.'/proc');
        $this->assertTrue($presence->available());

        $this->process(501, '7777', "/usr/local/bin/php\0artisan\0autoscale:pump\0");
        $this->assertTrue($presence->alive(501, '7777'));
        $this->assertSame([501], $presence->running('autoscale:pump'));
        // The same process ID with another start time is another process.
        $this->assertFalse($presence->alive(501, '1234'));
        // A dead entry that waits for its parent is not alive.
        $this->process(502, '8888', "/usr/local/bin/php\0artisan\0sim:pump\0", 'Z');
        $this->assertFalse($presence->alive(502, '8888'));
        $this->assertSame([], $presence->running('sim:pump'));

        $this->remove($this->dir.'/proc/501');
        $this->assertFalse($presence->alive(501, '7777'));
        $this->assertSame([], $presence->running('autoscale:pump'));

        $this->assertFalse((new ProcessPresence($this->dir.'/no-such-folder'))->available());
    }

    public function test_the_real_process_table_sees_a_real_process_live_and_die(): void
    {
        $presence = new ProcessPresence;
        if (! $presence->available()) {
            // No /proc on this system: the guard says so and callers keep their expiry rule.
            $this->assertFalse($presence->alive(getmypid()));

            return;
        }
        $this->assertTrue($presence->alive(getmypid(), $presence->startOf(getmypid())));

        $child = new Process([PHP_BINARY, '-r', 'sleep(60);']);
        $child->start();
        $pid = (int) $child->getPid();
        $start = $presence->startOf($pid);
        $this->assertNotNull($start);
        $this->assertTrue($presence->alive($pid, $start));

        $this->kill($child);
        $this->assertFalse($presence->alive($pid, $start));
    }

    // ── the presence guard of an entry ───────────────────────────────────

    public function test_a_live_holder_blocks_a_second_copy_and_a_dead_holder_does_not(): void
    {
        [$schedule, $mutex] = $this->schedule();
        $event = $schedule->command('autoscale:pump')->everyMinute()->withoutOverlapping(2)->runInBackground();
        ClockGuard::apply($schedule, $mutex);

        $this->assertFalse($mutex->exists($event));
        $this->assertTrue($mutex->create($event), 'The first copy starts.');
        $this->assertTrue($mutex->exists($event), 'The holder (this process) is alive.');
        $this->assertFalse($mutex->create($event), 'No second copy while the holder lives.');

        // The holder is killed and frees nothing. The next start goes ahead at once.
        $this->remove($this->dir.'/proc/'.getmypid());
        $this->assertFalse($mutex->exists($event));
        $this->process(getmypid(), '2000', "php\0vendor/bin/phpunit\0");
        file_put_contents($this->dir.'/proc/self/stat', $this->stat(getmypid(), '2000'));
        $this->assertTrue($mutex->create($event), 'A killed holder never blocks the next start.');
    }

    public function test_a_running_command_blocks_its_next_copy_however_long_it_runs(): void
    {
        [$schedule, $mutex] = $this->schedule();
        $event = $schedule->command('autoscale:pump')->everyMinute()->withoutOverlapping(2)->runInBackground();
        $other = $schedule->command('sim:pump')->everyMinute()->withoutOverlapping(2)->runInBackground();
        ClockGuard::apply($schedule, $mutex);

        // The run that started the pump took the guard and ended. The pump itself lives on.
        $this->assertTrue($mutex->create($event));
        $this->remove($this->dir.'/proc/'.getmypid());
        $this->process(getmypid(), '3000', "php\0vendor/bin/phpunit\0");
        file_put_contents($this->dir.'/proc/self/stat', $this->stat(getmypid(), '3000'));
        $this->process(640, '5555', "/usr/local/bin/php\0artisan\0autoscale:pump\0");

        $this->assertFalse($mutex->create($event));
        // The old lock ended after 2 minutes. An hour later the pump still lives: still no second copy.
        Carbon::setTestNow(Carbon::now()->addHour());
        $this->assertTrue($mutex->exists($event));
        $this->assertFalse($mutex->create($event));
        $this->assertTrue($mutex->create($other), 'Another command is not blocked.');
        Carbon::setTestNow();

        // The pump is killed. Nothing ran schedule:finish for it. The next start goes ahead.
        $this->remove($this->dir.'/proc/640');
        $this->assertFalse($mutex->exists($event));
        $this->assertTrue($mutex->create($event));
    }

    public function test_a_holder_on_another_box_keeps_the_guard_until_it_is_freed(): void
    {
        [$schedule, $mutex] = $this->schedule();
        $event = $schedule->command('backup:people')->hourly()->withoutOverlapping(50);
        ClockGuard::apply($schedule, $mutex);

        cache()->store('array')->put('clock-holder:'.sha1($event->mutexName()), ['box' => 'another-box', 'pid' => 4, 'start' => '1'], 600);
        $this->assertTrue($mutex->exists($event));
        $this->assertFalse($mutex->create($event));
        $mutex->forget($event);
        $this->assertTrue($mutex->create($event));
    }

    // ── one live tick ────────────────────────────────────────────────────

    public function test_a_new_minute_starts_no_run_while_the_earlier_run_lives(): void
    {
        $clock = $this->clockWork($out);
        $t = Carbon::create(2026, 12, 16, 22, 46, 0);

        $this->assertNull($clock->step($t));
        $this->assertCount(1, $clock->started, 'The first minute starts a run.');
        $this->assertTrue($clock->tickLives());

        // The same minute, looked at again: nothing new.
        $clock->step($t->copy()->addSeconds(30));
        $this->assertCount(1, $clock->started);

        // Two more minutes pass. The first run still lives. No second run starts.
        $clock->step($t->copy()->addMinute());
        $clock->step($t->copy()->addMinutes(2));
        $this->assertCount(1, $clock->started, 'A live run blocks the next start.');
        $text = $out->fetch();
        $this->assertSame(2, substr_count($text, 'The clock did not start the'), 'One line for each minute that was not started.');
        $this->assertStringContainsString('The clock did not start the 22:47 run. The 22:46 run still lives (process '.$clock->started[0]->getPid().', 60 seconds).', $text);

        // The run is killed. It leaves nothing behind: the next minute starts a run.
        $this->kill($clock->started[0]);
        $clock->step($t->copy()->addMinutes(3));
        $this->assertCount(2, $clock->started, 'A dead run does not block the next start.');
        $this->assertStringNotContainsString('did not start', $out->fetch());
        // The two minutes that got no run are not lost: the new run is told the oldest of them.
        $first = $t->getTimestamp();
        $this->assertSame([[$first, $first], [$first + 180, $first + 60]], $clock->minutes, 'Each run gets its minute and the oldest minute that did not start.');

        // A run that ends by itself: the same.
        $this->kill($clock->started[1]);
        $clock->step($t->copy()->addMinutes(4));
        $this->assertCount(3, $clock->started);
        $this->assertSame([$first + 240, $first + 240], $clock->minutes[2], 'With no missed minute the run gets its own minute only.');
        foreach ($clock->started as $p) {
            $p->stop(0, 9);
        }
    }

    public function test_a_program_stopped_for_memory_is_named_and_the_clock_keeps_running(): void
    {
        $clock = $this->clockWork($out);
        $clock->kills = 0;
        $clock->prime();
        $t = Carbon::create(2026, 12, 16, 22, 46, 0);
        $this->assertNull($clock->step($t));
        $this->kill($clock->started[0]);
        $clock->kills = 2;
        // The clock does not end: its end would stop every engine pump of the container.
        $this->assertNull($clock->step($t->copy()->addMinute()));
        $this->assertStringContainsString('The kernel stopped 2 of the programs of the clock for memory in the last minute. The clock keeps running.', $out->fetch());
        $this->assertCount(2, $clock->started, 'The next run starts.');
        $this->kill($clock->started[1]);
        // The same count again is not a new event.
        $this->assertNull($clock->step($t->copy()->addMinutes(2)));
        $this->assertStringNotContainsString('for memory', $out->fetch());
        foreach ($clock->started as $p) {
            $p->stop(0, 9);
        }
    }

    // ── the tick ─────────────────────────────────────────────────────────

    public function test_the_tick_runs_every_small_entry_and_one_failure_or_slow_entry_does_not_stop_the_others(): void
    {
        [$schedule, $mutex] = $this->schedule(new ProcessPresence);
        $dir = $this->dir;
        $schedule->call(fn () => file_put_contents($dir.'/a', 'a'))->name('entry-a')->everyMinute();
        $schedule->call(function () {
            throw new \RuntimeException('entry b fails');
        })->name('entry-b')->everyMinute();
        $schedule->call(function () use ($dir) {
            usleep(1500 * 1000);
            file_put_contents($dir.'/slow', 'slow');
        })->name('entry-slow')->everyMinute();
        $schedule->call(fn () => file_put_contents($dir.'/c', 'c'))->name('entry-c')->everyMinute();
        $schedule->call(fn () => file_put_contents($dir.'/skipped', 'x'))->name('entry-skipped')->everyMinute()->skip(fn () => true);
        ClockGuard::apply($schedule, $mutex);
        $this->app->instance(Schedule::class, $schedule);

        $forks = function_exists('pcntl_fork') && (new ProcessPresence)->available();
        // Where PHP cannot fork, the entries run one after the other inside the tick time.
        $tick = $this->tick($forks ? 0.8 : 30.0);
        $out = new BufferedOutput;

        $t0 = microtime(true);
        $this->assertSame(0, $tick->run(new ArrayInput([]), $out));
        $took = microtime(true) - $t0;
        $text = $out->fetch();

        $this->assertFileExists($dir.'/a');
        $this->assertFileExists($dir.'/c', 'The entry after the failed one and the slow one ran.');
        $this->assertFileDoesNotExist($dir.'/skipped');
        $this->assertStringContainsString('[entry-b] ended with an error', $text);
        if ($forks) {
            $this->assertLessThan(1.4, $took, 'The tick did not wait for the slow entry.');
            $this->assertFileDoesNotExist($dir.'/slow');
            $this->assertStringContainsString('still run after their share of the minute: entry-slow', $text);
            // The slow entry keeps its own process and ends its work.
            $until = microtime(true) + 10;
            while (! is_file($dir.'/slow') && microtime(true) < $until) {
                usleep(50 * 1000);
            }
        }
        $this->assertFileExists($dir.'/slow');
    }

    public function test_the_tick_runs_the_entries_of_the_minute_it_is_given_and_of_the_minutes_that_did_not_start(): void
    {
        [$schedule, $mutex] = $this->schedule(new ProcessPresence);
        $dir = $this->dir;
        $schedule->call(fn () => file_put_contents($dir.'/nightly', 'x', FILE_APPEND))->name('entry-nightly')->dailyAt('02:10');
        $schedule->call(fn () => file_put_contents($dir.'/half', 'x', FILE_APPEND))->name('entry-half')->hourlyAt(30);
        $schedule->call(fn () => file_put_contents($dir.'/each', 'x', FILE_APPEND))->name('entry-each')->everyMinute();
        ClockGuard::apply($schedule, $mutex);
        $this->app->instance(Schedule::class, $schedule);
        $zone = (string) config('app.timezone', 'UTC');
        $at = fn (int $h, int $m) => (string) Carbon::create(2026, 12, 17, $h, $m, 0, $zone)->getTimestamp();

        // The clock names 02:12 as the minute. "Now" is another time: the tick does not read it.
        $out = new BufferedOutput;
        $this->assertSame(0, $this->tick(30.0)->run(new ArrayInput(['--minute' => $at(2, 12)]), $out));
        $this->assertFileExists($dir.'/each');
        $this->assertFileDoesNotExist($dir.'/nightly', 'An entry of 02:10 does not run in the 02:12 run when 02:10 had its own run.');
        $this->assertStringContainsString('2026-12-17 02:12 clock tick', $out->fetch());

        // 02:10 and 02:11 did not start (the run of 02:09 still lived). The 02:12 run is told so.
        $out = new BufferedOutput;
        $this->assertSame(0, $this->tick(30.0)->run(new ArrayInput(['--minute' => $at(2, 12), '--since' => $at(2, 10)]), $out));
        $this->assertSame('x', file_get_contents($dir.'/nightly'), 'The entry of the minute that did not start runs, one time.');
        $this->assertSame('xx', file_get_contents($dir.'/each'), 'An entry of every minute runs one time for the three minutes.');
        $this->assertFileDoesNotExist($dir.'/half');
        $this->assertStringContainsString('These clock entries were due in a minute that did not run them. They run now: entry-nightly.', $out->fetch());

        // A minute just after the missed one is not in the window.
        $out = new BufferedOutput;
        $this->tick(30.0)->run(new ArrayInput(['--minute' => $at(2, 12), '--since' => $at(2, 11)]), $out);
        $this->assertSame('x', file_get_contents($dir.'/nightly'));
    }

    public function test_an_artisan_entry_of_the_small_lane_runs_with_its_hooks(): void
    {
        [$schedule, $mutex] = $this->schedule(new ProcessPresence);
        $dir = $this->dir;
        $kernel = $this->app->make(\Illuminate\Contracts\Console\Kernel::class);
        $kernel->registerCommand(Artisan::command('clock-test:touch', function () use ($dir) {
            file_put_contents($dir.'/command', 'ran');

            return 0;
        }));
        $kernel->registerCommand(Artisan::command('clock-test:fail', function () {
            return 3;
        }));
        $schedule->command('clock-test:touch')->everyMinute()
            ->before(fn () => file_put_contents($dir.'/before', is_file($dir.'/command') ? 'late' : 'first'))
            ->onSuccess(fn () => file_put_contents($dir.'/success', 'x'))
            ->onFailure(fn () => file_put_contents($dir.'/wrong', 'x'));
        $schedule->command('clock-test:fail')->everyMinute()
            ->onSuccess(fn () => file_put_contents($dir.'/wrong', 'x'))
            ->onFailure(fn () => file_put_contents($dir.'/failure', 'x'));
        ClockGuard::apply($schedule, $mutex);
        $this->app->instance(Schedule::class, $schedule);

        $out = new BufferedOutput;
        $this->assertSame(0, $this->tick(30.0)->run(new ArrayInput([]), $out));
        $text = $out->fetch();

        $this->assertSame('ran', file_get_contents($dir.'/command'), 'The artisan command of the entry ran.');
        $this->assertSame('first', file_get_contents($dir.'/before'), 'The before hook ran, before the command.');
        $this->assertFileExists($dir.'/success');
        $this->assertFileExists($dir.'/failure', 'The failure hook of a failed command ran.');
        $this->assertFileDoesNotExist($dir.'/wrong');
        $this->assertStringContainsString('[clock-test:fail] ended with an error (code 3)', $text);
        $this->assertStringContainsString('1 small entries done, 1 with an error', $text);
    }

    public function test_an_entry_with_a_process_of_its_own_starts_first_and_is_never_waited_for(): void
    {
        if (! (new ProcessPresence)->available()) {
            $this->markTestSkipped('This test needs a shell and /proc.');
        }
        [$schedule, $mutex] = $this->schedule(new ProcessPresence);
        $dir = $this->dir;
        // The small entry is first in the file. The entry with a process of its own still starts first.
        $schedule->call(function () use ($dir) {
            usleep(400 * 1000);
            file_put_contents($dir.'/small', is_file($dir.'/own-started') ? 'after' : 'before');
        })->name('entry-small')->everyMinute();
        $schedule->exec("sh -c 'touch {$dir}/own-started; sleep 2; touch {$dir}/own-done'")->everyMinute()->ownProcess();
        ClockGuard::apply($schedule, $mutex);
        $this->app->instance(Schedule::class, $schedule);

        $out = new BufferedOutput;
        $t0 = microtime(true);
        $this->assertSame(0, $this->tick(30.0)->run(new ArrayInput([]), $out));
        $took = microtime(true) - $t0;

        $this->assertStringContainsString('1 own processes started, 1 small entries done', $out->fetch());
        $this->assertSame('after', file_get_contents($dir.'/small'), 'The process of its own started before the small lane.');
        $this->assertLessThan(1.8, $took, 'The tick did not wait for the process of its own.');
        $this->assertFileDoesNotExist($dir.'/own-done');
        $until = microtime(true) + 10;
        while (! is_file($dir.'/own-done') && microtime(true) < $until) {
            usleep(50 * 1000);
        }
        $this->assertFileExists($dir.'/own-done', 'The process of its own went on after the tick ended.');
    }

    public function test_a_branch_shows_its_entry_in_the_real_process_table_and_blocks_the_next_copy(): void
    {
        $presence = new ProcessPresence;
        if (! function_exists('pcntl_fork') || ! $presence->available()) {
            $this->markTestSkipped('This test needs fork and /proc.');
        }
        [$schedule, $mutex] = $this->schedule($presence);
        $dir = $this->dir;
        $event = $schedule->call(function () use ($dir) {
            file_put_contents($dir.'/runs', 'x', FILE_APPEND);
            sleep(3);
        })->name('entry-long')->everyMinute();
        ClockGuard::apply($schedule, $mutex);
        $this->app->instance(Schedule::class, $schedule);
        $name = PresenceEventMutex::identity($event);

        // The first tick leaves the long entry behind as a branch.
        $out = new BufferedOutput;
        $this->tick(0.3)->run(new ArrayInput([]), $out);
        $this->assertStringContainsString('still run after their share of the minute: entry-long', $out->fetch());
        $until = microtime(true) + 3;
        while ($presence->running($name) === [] && microtime(true) < $until) {
            usleep(20 * 1000);
        }
        $this->assertCount(1, $presence->running($name), 'The real process table shows the branch under the name of its entry.');
        $this->assertTrue($mutex->exists($event), 'The live branch holds the entry.');

        // The next tick starts no second copy.
        $out = new BufferedOutput;
        $this->tick(0.3)->run(new ArrayInput([]), $out);
        $this->assertSame('x', file_get_contents($dir.'/runs'), 'No second copy ran while the first lived.');
        $this->assertCount(1, $presence->running($name));

        // The branch ends. The entry is free again.
        $until = microtime(true) + 10;
        while ($presence->running($name) !== [] && microtime(true) < $until) {
            usleep(50 * 1000);
            if (function_exists('pcntl_waitpid')) {
                pcntl_waitpid(-1, $status, WNOHANG);
            }
        }
        $this->assertSame([], $presence->running($name));
        $this->assertFalse($mutex->exists($event));
    }

    public function test_an_entry_that_gets_no_branch_does_not_run_inside_the_tick(): void
    {
        if (! function_exists('pcntl_fork') || ! (new ProcessPresence)->available()) {
            $this->markTestSkipped('This test needs fork and /proc.');
        }
        [$schedule, $mutex] = $this->schedule(new ProcessPresence);
        $dir = $this->dir;
        $schedule->call(fn () => file_put_contents($dir.'/callback', 'x', FILE_APPEND))->name('entry-callback')->everyMinute();
        $schedule->call(fn () => file_put_contents($dir.'/nightly', 'x', FILE_APPEND))->name('entry-nightly')->dailyAt('02:10');
        $schedule->command('inspire')->everyMinute();
        ClockGuard::apply($schedule, $mutex);
        $this->app->instance(Schedule::class, $schedule);
        $zone = (string) config('app.timezone', 'UTC');
        $minute = Carbon::create(2026, 12, 17, 2, 10, 0, $zone)->getTimestamp();

        // The kernel refuses every fork (it does so when memory is short).
        $tick = $this->tick(30.0);
        $tick->forkFails = true;
        $out = new BufferedOutput;
        $t0 = microtime(true);
        $this->assertSame(0, $tick->run(new ArrayInput(['--minute' => (string) $minute]), $out));
        $text = $out->fetch();
        $this->assertLessThan(5.0, microtime(true) - $t0);
        $this->assertFileDoesNotExist($dir.'/callback', 'A callback does not run inside the tick process.');
        $this->assertStringContainsString('The clock could not make a branch for [inspire]. It runs as a process of its own.', $text);
        $this->assertStringContainsString('The clock did not start these entries in this minute: entry-callback, entry-nightly.', $text);
        $this->assertStringContainsString('2 not started', $text);

        // The next tick (a later minute, forks work again) runs the owed entries first, the
        // entry of one minute of the day included.
        $out = new BufferedOutput;
        $this->assertSame(0, $this->tick(30.0)->run(new ArrayInput(['--minute' => (string) ($minute + 60)]), $out));
        $this->assertStringContainsString('They run now: entry-callback, entry-nightly.', $out->fetch());
        $this->assertSame('x', file_get_contents($dir.'/callback'));
        $this->assertSame('x', file_get_contents($dir.'/nightly'), 'An owed entry of one minute of the day is not lost.');

        // Nothing is owed after that.
        $out = new BufferedOutput;
        $this->tick(30.0)->run(new ArrayInput(['--minute' => (string) ($minute + 120)]), $out);
        $this->assertSame('x', file_get_contents($dir.'/nightly'));
        $this->assertStringContainsString('0 not started', $out->fetch());
    }

    public function test_the_small_lane_starts_a_branch_only_while_the_memory_of_the_container_has_room(): void
    {
        $presence = new ProcessPresence($this->dir.'/proc');
        $tick = $this->tick(0.4);
        $pumps = ['all' => ['autoscale:pump', 'sim:pump'], 'on' => ['autoscale:pump', 'sim:pump']];
        $this->process(601, '1', "php\0artisan\0clock:work\0");
        $this->process(602, '1', "php\0artisan\0clock:tick\0--minute=1\0--since=1\0");
        $this->process(603, '1', "php\0artisan\0autoscale:pump\0");
        $this->process(604, '1', "php artisan timers:fire\0\0");

        // One branch lives: a second one is always allowed, whatever the limit holds.
        $tick->slots = 1;
        $this->assertTrue($tick->hasRoom($presence, $pumps));

        // Two branches live. Five processes, and one place is kept for the pump that is switched
        // on and does not run now (sim:pump): six. A third branch needs a seventh place.
        $this->process(605, '1', "php artisan backup:files\0\0");
        $tick->slots = 6;
        $this->assertFalse($tick->hasRoom($presence, $pumps), 'The small lane does not take the place of a pump.');
        $tick->slots = 7;
        $this->assertTrue($tick->hasRoom($presence, $pumps));
        // With the pump switched off, its place is free.
        $tick->slots = 6;
        $this->assertTrue($tick->hasRoom($presence, ['all' => ['autoscale:pump', 'sim:pump'], 'on' => ['autoscale:pump']]));
        // A pump that runs while it is switched off is still a pump and not a branch.
        $this->process(606, '1', "php\0artisan\0sim:pump\0");
        $tick->slots = 7;
        $this->assertTrue($tick->hasRoom($presence, ['all' => ['autoscale:pump', 'sim:pump'], 'on' => ['autoscale:pump']]));
        $tick->slots = 6;
        $this->assertFalse($tick->hasRoom($presence, ['all' => ['autoscale:pump', 'sim:pump'], 'on' => ['autoscale:pump']]));
        $this->remove($this->dir.'/proc/606');
        // No memory size can be read: no bound.
        $tick->slots = null;
        $this->assertTrue($tick->hasRoom($presence, $pumps));

        // The whole tick: with no room the entries are not started, they are owed and named.
        if (! function_exists('pcntl_fork')) {
            return;
        }
        $this->app->instance(ProcessPresence::class, $presence);
        [$schedule, $mutex] = $this->schedule($presence);
        $dir = $this->dir;
        $schedule->call(fn () => file_put_contents($dir.'/a', 'a'))->name('entry-a')->everyMinute();
        ClockGuard::apply($schedule, $mutex);
        $this->app->instance(Schedule::class, $schedule);
        $tick = $this->tick(0.4);
        $tick->slots = 5;
        $out = new BufferedOutput;
        $this->assertSame(0, $tick->run(new ArrayInput([]), $out));
        $this->assertFileDoesNotExist($dir.'/a');
        $this->assertStringContainsString('The clock did not start these entries in this minute: entry-a.', $out->fetch());

        // A branch ended: there is room, and the owed entry runs first.
        $this->remove($this->dir.'/proc/605');
        $tick = $this->tick(5.0);
        $tick->slots = 5;
        $out = new BufferedOutput;
        $this->assertSame(0, $tick->run(new ArrayInput([]), $out));
        $this->assertFileExists($dir.'/a');
    }

    public function test_the_number_of_processes_comes_from_the_memory_limit(): void
    {
        $tick = new class extends ClockTickCommand
        {
            public ?int $limit = 832;

            protected function memoryLimitMb(): ?int
            {
                return $this->limit;
            }

            public function count(): ?int
            {
                return $this->slots();
            }
        };
        // The installer need of six pumps: 64 + 12 x 64 = 832 MB holds 12 processes.
        $this->assertSame(12, $tick->count());
        $tick->limit = 192;
        $this->assertSame(2, $tick->count());
        $tick->limit = 32;
        $this->assertSame(1, $tick->count());
        $tick->limit = null;
        $this->assertNull($tick->count());
        putenv('CGA_CLOCK_PROCESSES=9');
        try {
            $this->assertSame(9, $tick->count());
        } finally {
            putenv('CGA_CLOCK_PROCESSES');
        }
    }

    // ── the real schedule ────────────────────────────────────────────────

    public function test_every_entry_of_the_schedule_resolves_and_carries_the_presence_guard(): void
    {
        $events = app(Schedule::class)->events();
        $this->assertGreaterThanOrEqual(60, count($events), 'routes/console.php holds the schedule.');

        $own = [];
        foreach ($events as $event) {
            $this->assertInstanceOf(PresenceEventMutex::class, $event->mutex, $event->getSummaryForDisplay());
            $this->assertTrue($event->withoutOverlapping, $event->getSummaryForDisplay().' is guarded against a second copy.');
            $this->assertNotSame('', PresenceEventMutex::identity($event));
            $event->nextRunDate();
            if (ClockGuard::isOwnProcess($event)) {
                $own[] = ProcessPresence::identityOfEventCommand($event->command);
                $this->assertTrue($event->runInBackground);
            } else {
                // A branch of the tick cannot redirect the output of its entry.
                $this->assertSame($event->getDefaultOutput(), $event->output, $event->getSummaryForDisplay().' redirects its output: it needs ->ownProcess().');
            }
        }
        sort($own);
        $this->assertSame(
            ['autoscale:progress-snapshot', 'autoscale:pump', 'geodata:chain-download', 'geodata:pump', 'provision:pump', 'sim:pump'],
            $own,
            'The engine pumps, and only they, keep a PHP process of their own.',
        );

        $this->assertSame(0, Artisan::call('schedule:list'));
        $this->assertArrayHasKey('clock:work', Artisan::all());
        $this->assertArrayHasKey('clock:tick', Artisan::all());
    }

    public function test_the_container_command_is_the_clock(): void
    {
        foreach (['docker-compose.yml', 'docker-compose.light.yml'] as $file) {
            $text = (string) file_get_contents(base_path($file));
            $this->assertStringContainsString('clock:work', $text, $file);
            $this->assertStringNotContainsString('schedule:work', $text, $file);
        }
    }

    public function test_no_part_without_a_memory_limit_reads_the_one_swap_override(): void
    {
        // Docker refuses a swap bound on a part with no memory limit. A part whose limit is 0
        // by default (the map-data part) must not read CGA_MEMSWAP.
        foreach (['docker-compose.yml', 'docker-compose.public.yml', 'docker-compose.voice-assistant.yml'] as $file) {
            $lines = preg_split('/\R/', (string) file_get_contents(base_path($file))) ?: [];
            $limit = null;
            $bounds = 0;
            foreach ($lines as $line) {
                if (preg_match('/^\s+mem_limit:\s*(\S+)/', $line, $m) === 1) {
                    $limit = $m[1];
                } elseif (preg_match('/^\s+memswap_limit:\s*(\S+)/', $line, $m) === 1) {
                    $bounds++;
                    $this->assertNotNull($limit, $file.': a swap bound with no memory limit before it.');
                    if (preg_match('/:-0\}$/', (string) $limit) === 1) {
                        $this->assertStringNotContainsString('CGA_MEMSWAP', $m[1], $file.': '.$limit.' can be 0, so its swap bound must not read CGA_MEMSWAP.');
                    }
                    $limit = null;
                }
            }
            $this->assertGreaterThan(0, $bounds, $file);
        }
        $this->assertStringContainsString('memswap_limit: ${ETL_MEMSWAP_LIMIT:-${ETL_MEM_LIMIT:-0}}', (string) file_get_contents(base_path('docker-compose.yml')));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @return array{0: Schedule, 1: PresenceEventMutex} */
    public function test_the_clock_rests_after_a_run_that_needed_much_processor_time_and_drops_no_minute(): void
    {
        $clock = $this->clockWork($out);
        $at = Carbon::createFromTimestamp(1_800_000_000 - 1_800_000_000 % 60);
        $minute = fn (int $n) => $at->copy()->addMinutes($n);
        $clock->step($minute(0));
        $this->kill($clock->started[0]);
        $clock->spent = 30.0; // 30 seconds of one core: the next run starts 120 seconds after this one.
        $clock->step($minute(1));
        $this->assertCount(1, $clock->started);
        $clock->step($minute(2));
        $this->assertSame([$minute(2)->getTimestamp(), $minute(1)->getTimestamp()], $clock->minutes[1], 'The minute of the rest goes to the next run.');

        // A run of a normal box needs a few seconds: a run each minute, as before.
        $this->kill($clock->started[1]);
        $clock->spent += 5.0;
        $clock->step($minute(3));
        $this->assertCount(3, $clock->started);
        $this->kill($clock->started[2]);
        $this->assertSame(300, $clock->restSeconds(1000.0));

        // The work of a branch that lived longer than its run counts for the rest after the next run.
        $clock->spent += 10.0;
        $clock->step($minute(4));
        $this->assertCount(4, $clock->started);
        $clock->spent += 20.0;
        $this->kill($clock->started[3]);
        $clock->step($minute(5));
        $this->assertCount(4, $clock->started);
        $clock->step($minute(6));
        $this->assertCount(5, $clock->started);
        $this->kill($clock->started[4]);
    }

    public function test_a_film_on_the_screen_holds_a_heavy_run_for_half_an_hour_at_the_most(): void
    {
        $clock = $this->clockWork($out);
        $at = Carbon::createFromTimestamp(1_800_000_000 - 1_800_000_000 % 60);
        $minute = fn (int $n) => $at->copy()->addMinutes($n);
        $clock->film = true;
        $clock->step($minute(0));
        $this->assertCount(1, $clock->started, 'A box whose runs are light runs on during a film.');
        $this->kill($clock->started[0]);
        $clock->spent = 30.0;
        foreach (range(1, 29) as $n) {
            $clock->step($minute($n));
        }
        $this->assertCount(1, $clock->started);
        $clock->step($minute(30));
        $this->assertSame([$minute(30)->getTimestamp(), $minute(1)->getTimestamp()], $clock->minutes[1]);
        $this->kill($clock->started[1]);
        $clock->spent += 30.0;
        $clock->step($minute(33));
        $this->assertCount(2, $clock->started);
        $clock->film = false;
        $clock->step($minute(34));
        $this->assertCount(3, $clock->started, 'The film stopped: the clock runs.');
        $this->kill($clock->started[2]);
    }

    private function schedule(?ProcessPresence $presence = null): array
    {
        $mutex = new PresenceEventMutex(app('cache'), $presence ?? new ProcessPresence($this->dir.'/proc'), 'array');

        return [new Schedule, $mutex];
    }

    /** A tick for the tests: its time, its room and its fork can be set. */
    private function tick(float $seconds)
    {
        $tick = new class extends ClockTickCommand
        {
            public float $seconds = 0.8;

            /** false: the real number. */
            public int|null|false $slots = false;

            public bool $forkFails = false;

            protected function tickEnds(Carbon $startedAt): float
            {
                return microtime(true) + $this->seconds;
            }

            protected function slots(): ?int
            {
                return $this->slots === false ? parent::slots() : $this->slots;
            }

            protected function fork(): int
            {
                return $this->forkFails ? -1 : parent::fork();
            }

            public function hasRoom(ProcessPresence $presence, array $pumps): bool
            {
                return $this->room($presence, $pumps);
            }

            protected function closeConnections(): void {}

            protected function endBranch(int $code): never
            {
                // A branch of the test process must not run the shutdown of the test runner.
                pcntl_exec('/bin/sh', ['-c', 'exit '.$code]);
                exit($code);
            }
        };
        $tick->seconds = $seconds;
        $tick->setLaravel($this->app);

        return $tick;
    }

    private function clockWork(?BufferedOutput &$out)
    {
        $clock = new class extends ClockWorkCommand
        {
            /** @var list<Process> */
            public array $started = [];

            public ?int $kills = null;

            public float $spent = 0.0;

            public bool $film = false;

            protected function filmPlays(): bool
            {
                return $this->film;
            }

            protected function spentSeconds(): float
            {
                return $this->spent;
            }

            /** @var list<array{0: int, 1: int}> */
            public array $minutes = [];

            protected function startTick(int $minute, int $since): Process
            {
                $this->minutes[] = [$minute, $since];
                $p = new Process([PHP_BINARY, '-r', 'sleep(120);']);
                $p->start();

                return $this->started[] = $p;
            }

            protected function readMemoryKills(): ?int
            {
                return $this->kills;
            }

            public function prime(): void
            {
                $this->memoryKills = $this->readMemoryKills();
            }
        };
        $clock->setLaravel($this->app);
        $out = new BufferedOutput;
        $clock->setOutput(new OutputStyle(new ArrayInput([]), $out));

        return $clock;
    }

    /** Kills a process and waits until it is gone from the process table. */
    private function kill(Process $process): void
    {
        $process->stop(0, 9);
        $until = microtime(true) + 5;
        while ($process->isRunning() && microtime(true) < $until) {
            usleep(20 * 1000);
        }
    }

    private function stat(int $pid, string $start, string $state = 'S'): string
    {
        // Field 2 may hold spaces and brackets. Field 22 is the start time.
        return $pid.' (php artisan (x)) '.$state.' 1 1 1 0 -1 4194304 100 0 0 0 1 1 0 0 20 0 1 0 '.$start." 1000000 100 18446744073709551615\n";
    }

    private function process(int $pid, string $start, string $cmdline, string $state = 'S'): void
    {
        @mkdir($this->dir.'/proc/'.$pid, 0777, true);
        file_put_contents($this->dir.'/proc/'.$pid.'/stat', $this->stat($pid, $start, $state));
        file_put_contents($this->dir.'/proc/'.$pid.'/cmdline', $cmdline);
    }

    private function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
                $this->remove($path.'/'.$entry);
            }
            @rmdir($path);
        } elseif (file_exists($path)) {
            @unlink($path);
        }
    }
}
