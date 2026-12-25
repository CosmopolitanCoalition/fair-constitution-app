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
 * Files are hashed and archived as streams. Each finished archive, each index and the roster is
 * sealed with the backup key of this box (SealedFolder), and the clear one is removed. So neither
 * the content nor the names of the files can be read where the backup is kept. The manifest names
 * each sealed file with its size and SHA-256 and is signed with the same key.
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
        $state = $this->store->readProgress($dir);
        $seal = SealedFolder::begin($state);
        $state += ['roster' => null, 'parts' => [], 'files' => []];
        if ($state['roster'] === null) {
            $state['roster'] = $this->writeRoster($dir, $stores, $progress);
            $this->store->writeProgress($dir, $state);
        }
        $total = (int) $state['roster']['bytes'];
        $free = @disk_free_space($dir);
        $partBytes = $this->store->partBytes($dir);
        $skip = array_sum(array_column($state['parts'], 'lines'));
        $doneBytes = array_sum(array_column($state['parts'], 'source_bytes'));
        // One part is on the disk twice for a moment: its archive and the sealed archive.
        $needs = (int) (($total - $doneBytes) * 1.05) + min($partBytes, $total);
        if ($free !== false && $free < $needs) {
            throw new \RuntimeException(trans_choice('{1} Not enough free disk space for the file backup: it needs :needs byte and :free are free.|[2,*] Not enough free disk space for the file backup: it needs :needs bytes and :free are free.', (int) $needs, ['needs' => $needs, 'free' => (int) $free]));
        }
        $started = microtime(true);
        $startBytes = $doneBytes;
        $roster = gzopen("$dir/roster.jsonl.gz", 'rb');
        try {
            for ($i = 0; $i < $skip && gzgets($roster) !== false; $i++);
            while (! gzeof($roster)) {
                $part = $this->writePart($dir, count($state['parts']) + 1, $roster, $stores, $partBytes, $seal);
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
        // The clear roster stays until the manifest is written, so a run that stops here continues.
        $state['files'] = $seal->put($dir, 'roster.jsonl.gz', null, true) + $state['files'];
        $manifest = [
            'kind' => 'files', 'made_at' => now()->toIso8601String(), 'stores' => array_keys($stores),
            'totals' => ['files' => array_sum(array_column($state['parts'], 'files')), 'bytes' => array_sum(array_column($state['parts'], 'source_bytes')),
                'gone' => array_sum(array_column($state['parts'], 'gone')), 'parts' => count($state['parts'])],
            'files' => $state['files'],
            'restore' => 'backup:restore-files opens this backup with its key. Each files-NNNN.zip holds <store>/<path>. Each files-NNNN.index.jsonl.gz lists the path, size and SHA-256 of every file in that part.',
        ];
        $manifest = $seal->sign($manifest);
        $this->store->writeManifest($dir, $manifest);
        @unlink("$dir/roster.jsonl.gz");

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
    private function writePart(string $dir, int $number, $roster, array $stores, int $partBytes, SealedFolder $seal): array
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
            $outputs += $seal->put($dir, "$base.index.jsonl.gz", "$dir/$base.index.jsonl.gz.part");
        } else {
            @unlink("$dir/$base.index.jsonl.gz.part");
        }
        if ($files > 0) {
            $outputs += $seal->put($dir, "$base.zip", "$dir/$base.zip.part");
        } else {
            @unlink("$dir/$base.zip.part");
        }

        return ['lines' => $lines, 'files' => $files, 'gone' => $gone, 'source_bytes' => $bytes, 'outputs' => $outputs];
    }
}
