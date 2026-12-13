<?php

namespace App\Services\Node\Measure;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * Every read the node measurement makes from outside the application: files of the container,
 * the size of a disk, the database's own size functions and the memory report of Redis.
 * Each read is small and bounded. A read that fails answers null or an empty list.
 * A test replaces this class with fixed answers.
 */
class MeasureReader
{
    /** The text of a small system file, or null when it cannot be read. */
    public function file(string $path): ?string
    {
        if (! @is_readable($path)) {
            return null;
        }
        $text = @file_get_contents($path);

        return $text === false ? null : $text;
    }

    /** When the file was last written, as a Unix time, or null when it is not there. */
    public function modified(string $path): ?int
    {
        $time = @filemtime($path);

        return $time === false ? null : $time;
    }

    /** The number of process entries this container sees in /proc, or null when /proc cannot be read. */
    public function processEntries(): ?int
    {
        $names = @scandir('/proc');
        if ($names === false) {
            return null;
        }
        $n = 0;
        foreach ($names as $name) {
            if (ctype_digit($name)) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * The size and the free space of the disk under a path.
     *
     * @return array{total: int, free: int}|null
     */
    public function disk(string $path): ?array
    {
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);
        if (! $total || $free === false) {
            return null;
        }

        return ['total' => (int) $total, 'free' => (int) $free];
    }

    /** The lines of the mount table this container sees. */
    public function mounts(): array
    {
        return \App\Support\BindMountCheck::table();
    }

    /** True when the application's database is PostgreSQL. Its size functions exist only there. */
    public function databaseIsPostgres(): bool
    {
        try {
            return DB::connection()->getDriverName() === 'pgsql';
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The names of the databases on the server. This reads the server's short catalogue of databases.
     *
     * @return list<string>
     */
    public function databaseNames(): array
    {
        try {
            $rows = DB::select('SELECT datname FROM pg_database WHERE datistemplate = false AND datallowconn ORDER BY datname');
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_map(fn ($row) => (string) $row->datname, $rows));
    }

    /** The disk one database uses, from the server's own size function. It reads file sizes, never table rows. */
    public function databaseBytes(string $name): ?int
    {
        try {
            $row = DB::selectOne('SELECT pg_database_size(?::name) AS bytes', [$name]);
        } catch (\Throwable) {
            return null;
        }

        return $row === null ? null : (int) $row->bytes;
    }

    /** The memory the database server sets aside for its shared buffer, from its settings. */
    public function databaseSharedBytes(): ?int
    {
        try {
            $row = DB::selectOne("SELECT pg_size_bytes(current_setting('shared_buffers')) AS bytes");
        } catch (\Throwable) {
            return null;
        }

        return $row === null ? null : (int) $row->bytes;
    }

    /** The number of server processes the database reports, one per connection or background worker. */
    public function databaseProcesses(): ?int
    {
        try {
            $row = DB::selectOne('SELECT count(*) AS n FROM pg_stat_activity');
        } catch (\Throwable) {
            return null;
        }

        return $row === null ? null : (int) $row->n;
    }

    /** The host name a Redis connection of this application points at. */
    public function redisHost(string $connection): string
    {
        return (string) config("database.redis.$connection.host", '');
    }

    /**
     * The INFO report of one Redis connection as one flat list of names and values.
     *
     * @return array<string, mixed>|null
     */
    public function redisInfo(string $connection): ?array
    {
        try {
            $info = Redis::connection($connection)->command('info');
        } catch (\Throwable) {
            return null;
        }
        if (! is_array($info)) {
            return null;
        }
        // One client library answers in sections, the other in one flat list. Both become one flat list.
        $flat = [];
        foreach ($info as $key => $value) {
            if (is_array($value)) {
                foreach ($value as $inner => $innerValue) {
                    $flat[strtolower((string) $inner)] = $innerValue;
                }
            } else {
                $flat[strtolower((string) $key)] = $value;
            }
        }

        return $flat;
    }
}
