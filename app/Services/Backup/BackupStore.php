<?php

namespace App\Services\Backup;

/**
 * The backup folders of this node and the facts every backup kind shares.
 *
 * One folder per kind (people, matrix, files, database) under the backup root. Each backup is a sub-folder
 * named by its UTC time. A backup is complete when it holds `manifest.json`. The manifest names
 * every file of the backup with its SHA-256, so one check serves all kinds. Sizes that depend on
 * the box (rows per batch, bytes per archive part, parallel jobs) are worked out here.
 */
class BackupStore
{
    public const KINDS = ['people', 'matrix', 'files'];

    /** An unfinished backup older than this is not continued. It is removed at the next prune. */
    private const RESUME_SECONDS = 72000;

    public function root(string $kind): string
    {
        if ($kind === 'people' && config('backup.people_dir')) {
            return rtrim((string) config('backup.people_dir'), '/');
        }

        return rtrim((string) config('backup.root'), '/').'/'.$kind;
    }

    /** Every backup folder of a kind, oldest first. */
    public function folders(string $kind): array
    {
        $dirs = glob($this->root($kind).'/*', GLOB_ONLYDIR) ?: [];
        sort($dirs);

        return $dirs;
    }

    /** The newest complete backup of a kind, or null. */
    public function newest(string $kind): ?string
    {
        foreach (array_reverse($this->folders($kind)) as $dir) {
            if (is_file("$dir/manifest.json")) {
                return $dir;
            }
        }

        return null;
    }

    /**
     * The folder the next run writes into. A recent unfinished backup is continued, so a stopped
     * run loses one unit of work. Otherwise a new folder is named by the time now.
     */
    public function open(string $kind): string
    {
        foreach (array_reverse($this->folders($kind)) as $dir) {
            if (is_file("$dir/manifest.json")) {
                break;
            }
            if (is_file("$dir/progress.json") && time() - $this->startedAt($dir) < self::RESUME_SECONDS) {
                return $dir;
            }
        }

        return $this->root($kind).'/'.now()->utc()->format('Ymd\THis\Z');
    }

    public function manifest(string $dir): ?array
    {
        $m = json_decode((string) @file_get_contents("$dir/manifest.json"), true);

        return is_array($m) ? $m : null;
    }

    /**
     * The files of a complete backup, by path inside its folder, each with its SHA-256. The people
     * backup lists tables. The other kinds list files.
     *
     * @return array<string, array{sha256: string, bytes?: int}>|null  null when there is no manifest
     */
    public function files(string $dir): ?array
    {
        $m = $this->manifest($dir);
        if ($m === null) {
            return null;
        }
        $out = [];
        foreach ((array) ($m['tables'] ?? []) as $table => $info) {
            $out["$table.jsonl.gz"] = ['sha256' => (string) ($info['sha256'] ?? '')] + (isset($info['bytes']) ? ['bytes' => (int) $info['bytes']] : []);
        }
        foreach ((array) ($m['files'] ?? []) as $path => $info) {
            $out[(string) $path] = ['sha256' => (string) ($info['sha256'] ?? '')] + (isset($info['bytes']) ? ['bytes' => (int) $info['bytes']] : []);
        }

        return $out;
    }

    /**
     * Checks a backup against its manifest: every file is present and matches its hash. Each file
     * is read as a stream, so memory use does not grow with file size.
     *
     * @param  callable(string, int, int): void|null  $progress  path, files checked, files in all
     * @return list<string> problems found; empty when the backup is good
     */
    public function check(string $dir, ?callable $progress = null): array
    {
        $files = $this->files($dir);
        if ($files === null) {
            return [__('No manifest in this folder.')];
        }
        if ($files === []) {
            return [__('The manifest names no files.')];
        }
        $bad = [];
        $n = 0;
        foreach ($files as $path => $want) {
            $n++;
            // A file at a second place can be stored in parts (PlacedFile).
            if (! $this->safePath($path) || PlacedFile::parts("$dir/$path") === []) {
                $bad[] = __(':path: file is missing.', ['path' => $path]);
            } elseif (! hash_equals($want['sha256'], PlacedFile::sha256("$dir/$path"))) {
                $bad[] = __(':path: file does not match its hash.', ['path' => $path]);
            } elseif (isset($want['bytes']) && PlacedFile::size("$dir/$path") !== $want['bytes']) {
                $bad[] = __(':path: file size does not match the manifest.', ['path' => $path]);
            }
            $progress && $progress($path, $n, count($files));
        }

        return $bad;
    }

    /**
     * Bytes of a backup: the files its manifest names, plus the manifest. This is the size of the
     * content, which is what a delivery sends. A disk tool reports more for a backup of many small
     * files, because each file takes at least one block on the disk.
     */
    public function bytes(string $dir): int
    {
        clearstatcache();
        $sum = (int) @filesize("$dir/manifest.json");
        foreach ($this->files($dir) ?? [] as $path => $info) {
            $sum += PlacedFile::parts("$dir/$path") !== [] ? PlacedFile::size("$dir/$path") : (int) ($info['bytes'] ?? 0);
        }

        return $sum;
    }

    /** A path inside a backup folder: plain characters, no step upward. */
    public function safePath(string $path): bool
    {
        return (bool) preg_match('#^[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$#', $path) && ! str_contains($path, '..');
    }

    /**
     * Removes complete backups beyond the newest $keep, and unfinished ones too old to continue.
     * Returns how many folders it removed.
     */
    public function prune(string $kind, int $keep): int
    {
        $complete = array_values(array_filter($this->folders($kind), fn ($d) => is_file("$d/manifest.json")));
        $gone = 0;
        foreach (array_slice($complete, 0, max(0, count($complete) - max(1, $keep))) as $dir) {
            $gone += (int) $this->remove($dir);
        }
        foreach ($this->folders($kind) as $dir) {
            if (! is_file("$dir/manifest.json") && time() - $this->startedAt($dir) >= self::RESUME_SECONDS) {
                $gone += (int) $this->remove($dir);
            }
        }

        return $gone;
    }

    /**
     * How many hourly backups the size of $dir to keep: two days of them, or fewer when they would
     * take more than a twentieth of the free disk, and never fewer than two.
     */
    public function keepHourly(string $dir): int
    {
        $room = (float) (@disk_free_space($dir) ?: 0) / 20;

        return (int) max(2, min(48, floor($room / max(1, $this->bytes($dir)))));
    }

    /** Deletes a folder and what it holds. Links are removed, never followed. */
    public function remove(string $dir): bool
    {
        if (is_link($dir) || is_file($dir)) {
            return @unlink($dir);
        }
        if (! is_dir($dir)) {
            return true;
        }
        foreach (scandir($dir) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                $this->remove("$dir/$name");
            }
        }

        return @rmdir($dir);
    }

    public function ensure(string $dir): void
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new \RuntimeException(__('Cannot make the backup folder: :dir', ['dir' => $dir]));
        }
    }

    /**
     * A backup written by a root process (the scheduler) is given to the owner of the storage folder,
     * so the web process that shows the Backups page can read it. The folder modes stay private.
     */
    public function handOver(string $dir): void
    {
        $base = storage_path('app');
        $owner = @fileowner($base);
        if (! function_exists('posix_geteuid') || posix_geteuid() !== 0 || ! $owner || ! is_dir($dir)) {
            return;
        }
        $group = (int) @filegroup($base);
        $paths = [$dir];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $f) {
            $paths[] = $f->getPathname();
        }
        for ($up = dirname($dir); str_starts_with($up, $base) && $up !== $base; $up = dirname($up)) {
            $paths[] = $up;
        }
        foreach ($paths as $path) {
            @chown($path, $owner);
            @chgrp($path, $group);
        }
    }

    public function readProgress(string $dir): array
    {
        return is_file("$dir/progress.json") ? (json_decode((string) file_get_contents("$dir/progress.json"), true) ?: []) : [];
    }

    /** Saves the state of an unfinished backup. Written beside and renamed, so a stop never leaves half a file. */
    public function writeProgress(string $dir, array $state): void
    {
        file_put_contents("$dir/progress.json.part", json_encode($state));
        rename("$dir/progress.json.part", "$dir/progress.json");
    }

    public function writeManifest(string $dir, array $manifest): void
    {
        file_put_contents("$dir/manifest.json.part", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        rename("$dir/manifest.json.part", "$dir/manifest.json");
        @unlink("$dir/progress.json");
        $this->handOver($dir);
    }

    // ── Sizes worked out from the box ───────────────────────────────────────

    public function cores(): int
    {
        $info = (string) @file_get_contents('/proc/cpuinfo');

        return max(1, preg_match_all('/^processor\s*:/m', $info) ?: 1);
    }

    /** The memory this process may use: the smaller of the PHP limit and the container limit. */
    public function memoryBytes(): int
    {
        $limits = [];
        $php = trim((string) ini_get('memory_limit'));
        if ($php !== '' && $php !== '-1' && preg_match('/^(\d+)\s*([KMG]?)/i', $php, $m)) {
            $limits[] = (int) $m[1] * [1, 'K' => 1024, 'M' => 1048576, 'G' => 1073741824][strtoupper($m[2]) ?: 0];
        }
        foreach (['/sys/fs/cgroup/memory.max', '/sys/fs/cgroup/memory/memory.limit_in_bytes'] as $file) {
            $v = trim((string) @file_get_contents($file));
            if (ctype_digit($v) && (int) $v > 0) {
                $limits[] = (int) $v;
            }
        }
        if (preg_match('/^MemTotal:\s+(\d+) kB/m', (string) @file_get_contents('/proc/meminfo'), $m)) {
            $limits[] = (int) $m[1] * 1024;
        }

        return $limits ? max(16 * 1048576, min($limits)) : 128 * 1048576;
    }

    /** Rows per batch of a database stream: a sixteenth of the memory, at 64 KB a row, between 100 and 5000. */
    public function batchRows(): int
    {
        if ((int) config('backup.batch_rows') > 0) {
            return (int) config('backup.batch_rows');
        }

        return (int) max(100, min(5000, intdiv($this->memoryBytes(), 16 * 65536)));
    }

    /** Bytes per archive part: one sixty-fourth of the free space, between 64 MB and 2 GB. */
    public function partBytes(string $dir): int
    {
        if ((int) config('backup.files.part_bytes') > 0) {
            return (int) config('backup.files.part_bytes');
        }
        $free = (float) (@disk_free_space(is_dir($dir) ? $dir : dirname($dir)) ?: 0);

        return (int) max(64 * 1048576, min(2 * 1073741824, $free / 64));
    }

    /** Parallel jobs for a database dump: a quarter of the cores, between 1 and 4. */
    public function jobs(): int
    {
        if ((int) config('backup.matrix.jobs') > 0) {
            return (int) config('backup.matrix.jobs');
        }

        return max(1, min(4, intdiv($this->cores(), 4)));
    }

    /** "12.3s, about 40s left" from work done so far. No estimate before the first unit is done. */
    public static function pace(float $started, float $done, float $total): string
    {
        $elapsed = microtime(true) - $started;
        $text = sprintf('%.1fs', $elapsed);
        if ($done > 0 && $total > $done) {
            $text .= ', '.__('about :time left', ['time' => (int) ceil($elapsed / $done * ($total - $done)).'s']);
        }

        return $text;
    }

    /** When an unfinished backup began: the time in its folder name. */
    private function startedAt(string $dir): int
    {
        $t = \DateTimeImmutable::createFromFormat('Ymd\THis\Z', basename($dir), new \DateTimeZone('UTC'));

        return $t ? $t->getTimestamp() : (int) filemtime($dir);
    }
}
