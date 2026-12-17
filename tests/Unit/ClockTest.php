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

        // A run that ends by itself: the same.
        $this->kill($clock->started[1]);
        $clock->step($t->copy()->addMinutes(4));
        $this->assertCount(3, $clock->started);
        foreach ($clock->started as $p) {
            $p->stop(0, 9);
        }
    }

    public function test_the_clock_ends_when_the_kernel_stopped_one_of_its_programs_for_memory(): void
    {
        $clock = $this->clockWork($out);
        $clock->kills = 0;
        $clock->prime();
        $t = Carbon::create(2026, 12, 16, 22, 46, 0);
        $this->assertNull($clock->step($t));
        $clock->kills = 1;
        $this->assertSame(137, $clock->step($t->copy()->addMinute()));
        $this->assertStringContainsString('stopped a program of the clock for memory', $out->fetch());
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

        $tick = new class extends ClockTickCommand
        {
            public float $seconds = 0.8;

            protected function tickEnds(Carbon $startedAt): float
            {
                return microtime(true) + $this->seconds;
            }

            protected function closeConnections(): void {}

            protected function endBranch(int $code): never
            {
                // A branch of the test process must not run the shutdown of the test runner.
                pcntl_exec('/bin/sh', ['-c', 'exit '.$code]);
                exit($code);
            }
        };
        $tick->setLaravel($this->app);
        $out = new BufferedOutput;
        $forks = function_exists('pcntl_fork') && (new ProcessPresence)->available();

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

    // ── helpers ──────────────────────────────────────────────────────────

    /** @return array{0: Schedule, 1: PresenceEventMutex} */
    private function schedule(?ProcessPresence $presence = null): array
    {
        $mutex = new PresenceEventMutex(app('cache'), $presence ?? new ProcessPresence($this->dir.'/proc'), 'array');

        return [new Schedule, $mutex];
    }

    private function clockWork(?BufferedOutput &$out)
    {
        $clock = new class extends ClockWorkCommand
        {
            /** @var list<Process> */
            public array $started = [];

            public ?int $kills = null;

            protected function startTick(): Process
            {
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
