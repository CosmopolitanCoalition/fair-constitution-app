<?php

namespace App\Services\Backup;

/**
 * Backup of the folders that hold files of real people (the private disk and the public disk).
 *
 * The run has two steps, and both continue after a stop:
 *
 *   1. The roster. One walk of the folders writes a list of every file with its size, as gzip JSON
 *      lines. Nothing is held in memory beyond one folder's names.
 *   2. The parts. The roster is read in order and cut into parts of a size worked out from the free
 *      disk space. Each part is one zip archive plus an index (gzip JSON lines) that gives every
 *      file's path, size and SHA-256. A finished part is recorded, so a stopped run loses one part.
 *
 * Files are hashed and archived as streams. The manifest names each archive and each index with
 * its size and SHA-256, so a changed archive or a changed index is found by the check.
 */
class FilesBackup
{
    /** Files in one part at most, so the archive's own entry list stays small. */
    private const PART_FILES = 20000;

    public function __construct(private readonly BackupStore $store) {}

    /**
     * The folders to back up, by name. Only folders that exist are returned.
     *
     * @return array<string, string>
     */
    public function stores(): array
    {
        $set = [];
        $text = trim((string) config('backup.files.stores'));
        if ($text === '') {
            $set = ['private' => storage_path('app/private'), 'public' => storage_path('app/public')];
        } else {
            foreach (explode(',', $text) as $pair) {
                [$name, $path] = array_pad(explode('=', trim($pair), 2), 2, '');
                if (preg_match('/^[a-z0-9_-]+$/', $name) && $path !== '') {
                    $set[$name] = $path;
                }
            }
        }

        return array_filter(array_map(fn ($p) => rtrim(str_replace('\\', '/', $p), '/'), $set), 'is_dir');
    }

    /**
     * Writes one backup into $dir and returns its manifest. Work already finished in $dir is kept.
     *
     * @param  array<string, string>|null  $stores  name => folder; null for the configured folders
     * @param  callable(string, float, float): void|null  $progress  a line of text, bytes done, bytes in all
     */
    public function dump(string $dir, ?callable $progress = null, ?array $stores = null): array
    {
        $this->store->ensure($dir);
        $stores ??= $this->stores();
        $state = $this->store->readProgress($dir) + ['roster' => null, 'parts' => [], 'files' => []];
        if ($state['roster'] === null) {
            $state['roster'] = $this->writeRoster($dir, $stores, $progress);
            $this->store->writeProgress($dir, $state);
        }
        $total = (int) $state['roster']['bytes'];
        $free = @disk_free_space($dir);
        if ($free !== false && $free < $total * 1.05) {
            throw new \RuntimeException(__('Not enough free disk space for the file backup: it needs :total bytes and :free are free.', ['total' => (int) ($total * 1.05), 'free' => (int) $free]));
        }
        $partBytes = $this->store->partBytes($dir);
        $skip = array_sum(array_column($state['parts'], 'lines'));
        $doneBytes = array_sum(array_column($state['parts'], 'source_bytes'));
        $started = microtime(true);
        $startBytes = $doneBytes;
        $roster = gzopen("$dir/roster.jsonl.gz", 'rb');
        try {
            for ($i = 0; $i < $skip && gzgets($roster) !== false; $i++);
            while (! gzeof($roster)) {
                $part = $this->writePart($dir, count($state['parts']) + 1, $roster, $stores, $partBytes);
                if ($part['lines'] === 0) {
                    break;
                }
                foreach ($part['outputs'] as $name => $info) {
                    $state['files'][$name] = $info;
                }
                unset($part['outputs']);
                $state['parts'][] = $part;
                $this->store->writeProgress($dir, $state);
                $doneBytes += $part['source_bytes'];
                $progress && $progress(sprintf('part %d: %d files, %d of %d bytes, %s', count($state['parts']), $part['files'], $doneBytes, $total,
                    BackupStore::pace($started, $doneBytes - $startBytes, $total - $startBytes)), $doneBytes, max(1, $total));
            }
        } finally {
            gzclose($roster);
        }
        $state['files']['roster.jsonl.gz'] = ['bytes' => (int) filesize("$dir/roster.jsonl.gz"), 'sha256' => hash_file('sha256', "$dir/roster.jsonl.gz")];
        $manifest = [
            'kind' => 'files', 'made_at' => now()->toIso8601String(), 'stores' => array_keys($stores),
            'totals' => ['files' => array_sum(array_column($state['parts'], 'files')), 'bytes' => array_sum(array_column($state['parts'], 'source_bytes')),
                'gone' => array_sum(array_column($state['parts'], 'gone')), 'parts' => count($state['parts'])],
            'files' => $state['files'],
            'restore' => 'Each files-NNNN.zip holds <store>/<path>. Each files-NNNN.index.jsonl.gz lists the path, size and SHA-256 of every file in that part.',
        ];
        $this->store->writeManifest($dir, $manifest);

        return $manifest;
    }

    /**
     * Step 1: one line per file as {s: store, p: path, b: bytes}. Folders are walked in name order
     * with a stack, so the order is the same on every run. Links and skipped names are left out.
     *
     * @return array{files: int, bytes: int}
     */
    private function writeRoster(string $dir, array $stores, ?callable $progress): array
    {
        $skipNames = (array) config('backup.files.skip', []);
        $own = rtrim(str_replace('\\', '/', (string) config('backup.root')), '/');
        $gz = gzopen("$dir/roster.jsonl.gz.part", 'wb6');
        $files = 0;
        $bytes = 0;
        foreach ($stores as $name => $root) {
            $stack = [''];
            while ($stack) {
                $rel = array_pop($stack);
                $names = @scandir($root.($rel === '' ? '' : "/$rel")) ?: [];
                $folders = [];
                foreach ($names as $entry) {
                    $path = ($rel === '' ? '' : "$rel/").$entry;
                    $full = "$root/$path";
                    if ($entry === '.' || $entry === '..' || in_array($entry, $skipNames, true) || is_link($full) || $full === $own) {
                        continue;
                    }
                    if (is_dir($full)) {
                        $folders[] = $path;
                    } elseif (is_file($full)) {
                        $size = (int) filesize($full);
                        gzwrite($gz, json_encode(['s' => $name, 'p' => $path, 'b' => $size], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
                        $files++;
                        $bytes += $size;
                    }
                }
                // Pushed in reverse, so the folder first in name order is walked first.
                array_push($stack, ...array_reverse($folders));
            }
            $progress && $progress(sprintf('roster: %s listed, %d files and %d bytes so far', $name, $files, $bytes), 0, 0);
        }
        gzclose($gz);
        rename("$dir/roster.jsonl.gz.part", "$dir/roster.jsonl.gz");

        return ['files' => $files, 'bytes' => $bytes];
    }

    /**
     * Step 2, one part: reads roster lines until the part is full, and writes the archive and its
     * index. A file that is gone since the roster is noted in the index and left out of the archive.
     *
     * @param  resource  $roster
     * @return array{lines: int, files: int, gone: int, source_bytes: int, outputs: array<string, array{bytes: int, sha256: string}>}
     */
    private function writePart(string $dir, int $number, $roster, array $stores, int $partBytes): array
    {
        $base = sprintf('files-%04d', $number);
        @unlink("$dir/$base.zip.part");
        $zip = new \ZipArchive;
        if ($zip->open("$dir/$base.zip.part", \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException(__('Cannot write the archive :base.zip.', ['base' => $base]));
        }
        $index = gzopen("$dir/$base.index.jsonl.gz.part", 'wb6');
        $lines = $files = $gone = $bytes = 0;
        while ($bytes < $partBytes && $files < self::PART_FILES && ($line = gzgets($roster)) !== false) {
            $lines++;
            $row = json_decode($line, true);
            $full = is_array($row) && isset($stores[$row['s'] ?? '']) ? $stores[$row['s']].'/'.$row['p'] : null;
            if ($full === null || ! is_file($full) || ! is_readable($full)) {
                $gone++;
                is_array($row) && gzwrite($index, json_encode(['s' => $row['s'] ?? '', 'p' => $row['p'] ?? '', 'gone' => true], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n");

                continue;
            }
            $size = (int) filesize($full);
            $zip->addFile($full, $row['s'].'/'.$row['p']);
            gzwrite($index, json_encode(['s' => $row['s'], 'p' => $row['p'], 'b' => $size, 'sha256' => hash_file('sha256', $full)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
            $files++;
            $bytes += $size;
        }
        gzclose($index);
        // The archive is written here: the zip library reads each added file as a stream when it closes.
        // An archive with no files writes nothing, and that is not a failure.
        $closed = @$zip->close();
        if ($files > 0 && ! $closed) {
            @unlink("$dir/$base.zip.part");
            @unlink("$dir/$base.index.jsonl.gz.part");
            throw new \RuntimeException(__('The archive :base.zip could not be written. A file may have changed while it was read. The next run writes this part again.', ['base' => $base]));
        }
        $outputs = [];
        if ($lines > 0) {
            rename("$dir/$base.index.jsonl.gz.part", "$dir/$base.index.jsonl.gz");
            $outputs["$base.index.jsonl.gz"] = ['bytes' => (int) filesize("$dir/$base.index.jsonl.gz"), 'sha256' => hash_file('sha256', "$dir/$base.index.jsonl.gz")];
        } else {
            @unlink("$dir/$base.index.jsonl.gz.part");
        }
        if ($files > 0) {
            rename("$dir/$base.zip.part", "$dir/$base.zip");
            $outputs["$base.zip"] = ['bytes' => (int) filesize("$dir/$base.zip"), 'sha256' => hash_file('sha256', "$dir/$base.zip")];
        } else {
            @unlink("$dir/$base.zip.part");
        }

        return ['lines' => $lines, 'files' => $files, 'gone' => $gone, 'source_bytes' => $bytes, 'outputs' => $outputs];
    }
}
