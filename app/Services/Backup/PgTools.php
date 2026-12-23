<?php

namespace App\Services\Backup;

use Illuminate\Database\Connection;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The Postgres programs a backup and a restore use: pg_dump, pg_restore and psql, run against one
 * server with the settings of an app connection. The password goes in the environment of the
 * program and never on its command line.
 */
class PgTools
{
    public function find(string $program): ?string
    {
        return (new ExecutableFinder)->find($program);
    }

    /**
     * Runs one program against the database $db. Throws with the program's own error text.
     *
     * @param  list<string>  $argv  the program and its options, without the ones of the server
     * @param  array<string, mixed>  $cfg  the app connection that names host, port, user and password
     * @param  callable(): mixed|null  $tick  called about every five seconds
     * @param  list<int>  $good  the exit codes that count as success
     */
    public function run(array $argv, array $cfg, string $db, ?callable $tick = null, array $good = [0]): string
    {
        $process = new Process([...$argv, '--host='.($cfg['host'] ?? 'localhost'), '--port='.($cfg['port'] ?? 5432),
            '--username='.($cfg['username'] ?? ''), '--no-password', '--dbname='.$db]);
        $process->setEnv(['PGPASSWORD' => (string) ($cfg['password'] ?? '')]);
        $process->setTimeout(null);
        $process->start();
        $told = microtime(true);
        while ($process->isRunning()) {
            usleep(100000);
            if ($tick && microtime(true) - $told >= 5) {
                $told = microtime(true);
                $tick();
            }
        }
        if (! in_array($process->getExitCode(), $good, true)) {
            throw new \RuntimeException(basename($argv[0])." failed for $db: ".mb_substr(trim($process->getErrorOutput()), 0, 500));
        }

        return $process->getErrorOutput();
    }

    /**
     * Calls $work with the name of one read-only snapshot of the database. A program that is given
     * the name reads the same rows as the connection.
     *
     * @template T
     *
     * @param  callable(string): T  $work
     * @return T
     */
    public function inSnapshot(Connection $conn, callable $work): mixed
    {
        $conn->beginTransaction();
        try {
            $conn->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $work((string) $conn->selectOne('SELECT pg_export_snapshot() AS s')->s);
        } finally {
            $conn->rollBack();
        }
    }

    /**
     * The row count of each table of the public schema, one table at a time.
     *
     * @param  list<string>|null  $only
     * @return array<string, int>
     */
    public function counts(Connection $conn, ?array $only = null): array
    {
        $names = $only ?? $conn->table('information_schema.tables')->where('table_schema', 'public')->where('table_type', 'BASE TABLE')->orderBy('table_name')->pluck('table_name')->all();
        $out = [];
        foreach ($names as $name) {
            $out[(string) $name] = (int) $conn->selectOne('SELECT count(*) AS n FROM public."'.str_replace('"', '""', (string) $name).'"')->n;
        }

        return $out;
    }
}
