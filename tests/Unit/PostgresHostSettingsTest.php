<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The database settings follow the host (rubric row W-0671, lane db-host-settings).
 *
 * Runs docker/postgres/derive-settings.sh as a pure function: the inputs are
 * arguments, the settings come back on standard output. No container, no
 * database, no network. The full table of checks is the shell harness
 * tests/deploy/test_pg_host_settings.sh; this class runs it and pins the main
 * values directly.
 */
class PostgresHostSettingsTest extends TestCase
{
    private function repo(): string
    {
        return dirname(__DIR__, 2);
    }

    private function needShell(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || ! is_executable('/bin/sh')) {
            $this->markTestSkipped('No POSIX shell on this host.');
        }
    }

    /**
     * Runs a command with extra environment values; returns [exit code, output].
     *
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     * @return array{0: int, 1: string}
     */
    private function shell(array $command, array $env = []): array
    {
        // An inherited PG_* or CGA_PG_* value (a box .env loaded into this
        // process) would act as a pin and move the derived values.
        $inherited = array_filter(
            getenv(),
            fn ($key) => ! str_starts_with((string) $key, 'PG_') && ! str_starts_with((string) $key, 'CGA_PG_'),
            ARRAY_FILTER_USE_KEY,
        );
        $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repo(), array_merge($inherited, $env));
        $this->assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), $out.$err];
    }

    /**
     * The derived settings as name => value.
     *
     * @param  array<string, string>  $env
     * @return array<string, string>
     */
    private function derive(int $hostMb, int $limitMb, int $cores, string $disk, array $env = []): array
    {
        [$code, $out] = $this->shell(['/bin/sh', 'docker/postgres/derive-settings.sh',
            '--host-mb', (string) $hostMb, '--limit-mb', (string) $limitMb,
            '--cores', (string) $cores, '--disk', $disk], $env);
        $this->assertSame(0, $code, $out);
        preg_match_all("/^([a-z_]+) = '([^']*)'/m", $out, $m, PREG_SET_ORDER);
        $values = [];
        foreach ($m as $row) {
            $values[$row[1]] = $row[2];
        }

        return $values;
    }

    public function test_the_shell_harness_passes(): void
    {
        $this->needShell();
        [$code, $out] = $this->shell(['/bin/sh', 'tests/deploy/test_pg_host_settings.sh']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('ALL DATABASE HOST SETTINGS CHECKS PASSED', $out);
    }

    public function test_spinning_and_solid_state_disks_get_fitting_values(): void
    {
        $this->needShell();
        $hdd = $this->derive(8192, 0, 4, 'hdd');
        $ssd = $this->derive(8192, 0, 4, 'ssd');

        $this->assertSame('4.0', $hdd['random_page_cost']);
        $this->assertSame('2', $hdd['effective_io_concurrency']);
        $this->assertSame('15min', $hdd['checkpoint_timeout']);
        $this->assertSame('1.1', $ssd['random_page_cost']);
        $this->assertSame('200', $ssd['effective_io_concurrency']);
        $this->assertSame('5min', $ssd['checkpoint_timeout']);
    }

    public function test_an_unknown_disk_is_treated_as_spinning(): void
    {
        $this->needShell();
        $this->assertSame('4.0', $this->derive(8192, 0, 4, 'unknown')['random_page_cost']);
    }

    public function test_small_middle_and_large_hosts_stay_inside_the_clamps(): void
    {
        $this->needShell();
        foreach ([1024, 8192, 65536] as $host) {
            $v = $this->derive($host, 0, 4, 'hdd');
            $this->assertGreaterThanOrEqual(32, (int) $v['shared_buffers'], "host $host");
            $this->assertLessThanOrEqual(512, (int) $v['shared_buffers'], "host $host");
            $this->assertGreaterThanOrEqual(4, (int) $v['work_mem'], "host $host");
            $this->assertLessThanOrEqual(64, (int) $v['work_mem'], "host $host");
            $this->assertGreaterThanOrEqual(100, (int) $v['max_connections'], "host $host");
            $this->assertLessThanOrEqual(800, (int) $v['max_connections'], "host $host");
        }
    }

    /**
     * Both stacks (the full stack and the light stack of a small board) start
     * the database through the measuring start script, and neither names a
     * fixed disk value, so the disk values always come from the host.
     */
    public function test_every_stack_derives_the_disk_values_at_start(): void
    {
        foreach (['docker-compose.yml', 'docker-compose.light.yml'] as $file) {
            $yaml = (string) file_get_contents($this->repo().'/'.$file);
            $this->assertNotSame('', $yaml, $file);
            $this->assertMatchesRegularExpression(
                '#entrypoint:\s*\["/bin/sh",\s*"/cga-pg/start\.sh"\]#',
                $yaml,
                "$file starts the database through docker/postgres/start.sh",
            );
            $this->assertStringContainsString('./docker/postgres:/cga-pg:ro', $yaml, "$file mounts the start script");
            foreach (['random_page_cost=', 'effective_io_concurrency=', 'maintenance_io_concurrency='] as $fixed) {
                $this->assertStringNotContainsString($fixed, $yaml, "$file names no fixed $fixed value");
            }
        }
    }

    public function test_a_pinned_value_wins(): void
    {
        $this->needShell();
        $v = $this->derive(8192, 0, 4, 'hdd', ['PG_SHARED_BUFFERS' => '300MB', 'PG_DISK_TYPE' => 'ssd']);

        $this->assertSame('300MB', $v['shared_buffers']);
        $this->assertSame('1.1', $v['random_page_cost']);
    }
}
