<?php

namespace App\Services\Backup;

/**
 * Restore check of a file backup (the archive that `backup:files` writes).
 *
 * The check first compares every archive and every index with the hash in the manifest. Then it
 * takes each file out of its archive into a scratch folder and compares the file with the size
 * and the SHA-256 its index line names. So it proves that the files come back whole, not only
 * that the archives are unchanged.
 *
 * The unit of work is one part. A finished part is recorded in the scratch folder, so a stopped
 * run loses one part. Files are read and written as streams. Without $keep each file is removed
 * as soon as it is compared, so the scratch folder needs room for one file at a time.
 * The scratch folder is never a folder that holds live files or backups.
 */
class FilesRestoreCheck
{
    public function __construct(private readonly BackupStore $store, private readonly FilesBackup $files) {}

    /**
     * @param  bool  $keep  leave the restored files in the scratch folder
     * @param  callable(string): void|null  $progress  one line of text after each part
     * @return array{problems: list<string>, parts: int, files: int, bytes: int, gone: int}
     */
    public function run(string $dir, string $into, bool $keep = false, ?callable $progress = null): array
    {
        $out = ['problems' => [], 'parts' => 0, 'files' => 0, 'bytes' => 0, 'gone' => 0];
        $m = $this->store->manifest($dir);
        if ($m === null || ($m['kind'] ?? '') !== 'files') {
            $out['problems'][] = __('No file backup in this folder.');

            return $out;
        }
        $out['problems'] = $this->store->check($dir);
        if ($out['problems']) {
            return $out;
        }
        $into = rtrim(str_replace('\\', '/', $into), '/');
        $this->scratchOk($into, $dir);
        $total = (int) ($m['totals']['bytes'] ?? 0);
        if ($keep) {
            $free = @disk_free_space($this->nearest($into));
            if ($free !== false && $free < $total * 1.05) {
                throw new \RuntimeException(__('Not enough free disk space to keep the restored files: they need :total bytes and :free are free.', ['total' => (int) ($total * 1.05), 'free' => (int) $free]));
            }
        }
        $this->store->ensure($into);
        $state = $this->store->readProgress($into) + ['backup' => basename($dir), 'parts' => []];
        if ($state['backup'] !== basename($dir)) {
            throw new \RuntimeException(__('The scratch folder holds the check of another backup. Empty it or pick another folder.'));
        }
        $this->store->writeProgress($into, $state);

        $bases = [];
        foreach (array_keys((array) ($m['files'] ?? [])) as $path) {
            if (preg_match('/^(files-\d{4})\.index\.jsonl\.gz$/', (string) $path, $hit)) {
                $bases[] = $hit[1];
            }
        }
        sort($bases);
        $started = microtime(true);
        $before = array_sum(array_column($state['parts'], 'bytes'));
        $done = $before;
        foreach ($bases as $n => $base) {
            if (! isset($state['parts'][$base])) {
                $state['parts'][$base] = $this->part($dir, $base, $into, $keep);
                $this->store->writeProgress($into, $state);
                $done += $state['parts'][$base]['bytes'];
                $progress && $progress(sprintf('part %d of %d: %d files, %d of %d bytes, %s', $n + 1, count($bases), $state['parts'][$base]['files'], $done, $total,
                    BackupStore::pace($started, $done - $before, $total - $before)));
            }
            $part = $state['parts'][$base];
            $out['parts']++;
            $out['files'] += (int) $part['files'];
            $out['bytes'] += (int) $part['bytes'];
            $out['gone'] += (int) $part['gone'];
            array_push($out['problems'], ...(array) $part['problems']);
        }
        if ($out['files'] !== (int) ($m['totals']['files'] ?? -1)) {
            $out['problems'][] = __('The backup names :files files and :files_2 came back.', ['files' => (int) ($m['totals']['files'] ?? 0), 'files_2' => $out['files']]);
        }
        if ($keep) {
            @unlink("$into/progress.json");
        } else {
            $this->store->remove($into);
        }

        return $out;
    }

    /**
     * Takes every file of one part out of its archive and compares it with its index line.
     *
     * @return array{files: int, bytes: int, gone: int, problems: list<string>}
     */
    private function part(string $dir, string $base, string $into, bool $keep): array
    {
        $zip = new \ZipArchive;
        $open = is_file("$dir/$base.zip") && $zip->open("$dir/$base.zip", \ZipArchive::RDONLY) === true;
        $files = $bytes = $gone = 0;
        $bad = [];
        $index = gzopen("$dir/$base.index.jsonl.gz", 'rb');
        if ($index === false) {
            return ['files' => 0, 'bytes' => 0, 'gone' => 0, 'problems' => [__(':base: the index cannot be read.', ['base' => $base])]];
        }
        try {
            while (($line = gzgets($index)) !== false) {
                $row = json_decode($line, true);
                if (! is_array($row)) {
                    $bad[] = __(':base: an index line cannot be read.', ['base' => $base]);

                    continue;
                }
                if (! empty($row['gone'])) {
                    // The file was gone before the backup read it. The archive does not hold it.
                    $gone++;

                    continue;
                }
                $name = (string) ($row['s'] ?? '').'/'.(string) ($row['p'] ?? '');
                if (! $this->pathOk($name)) {
                    $bad[] = __(':base: a file name would be written outside the scratch folder.', ['base' => $base]);

                    continue;
                }
                $in = $open ? $zip->getStream($name) : false;
                if ($in === false) {
                    $bad[] = __(':name: the archive does not hold this file.', ['name' => $name]);

                    continue;
                }
                $target = "$into/$name";
                $this->store->ensure(dirname($target));
                $outFile = fopen($target, 'wb');
                if ($outFile === false) {
                    fclose($in);
                    throw new \RuntimeException(__('Cannot write into the scratch folder: :target', ['target' => $target]));
                }
                $hash = hash_init('sha256');
                $size = 0;
                while (($chunk = fread($in, 1048576)) !== false && $chunk !== '') {
                    hash_update($hash, $chunk);
                    fwrite($outFile, $chunk);
                    $size += strlen($chunk);
                }
                fclose($in);
                fclose($outFile);
                if ($size !== (int) ($row['b'] ?? -1) || ! hash_equals((string) ($row['sha256'] ?? ''), hash_final($hash))) {
                    $bad[] = __(':name: the restored file does not match its recorded size and hash.', ['name' => $name]);
                }
                $files++;
                $bytes += $size;
                $keep || @unlink($target);
            }
        } finally {
            gzclose($index);
            $open && $zip->close();
        }

        // A long list of the same fault helps nobody. The count is kept, the text is cut.
        return ['files' => $files, 'bytes' => $bytes, 'gone' => $gone, 'problems' => count($bad) > 20 ? [...array_slice($bad, 0, 20), __(':base: :count more problems.', ['base' => $base, 'count' => (count($bad) - 20)])] : $bad];
    }

    /**
     * The scratch folder is empty or holds an unfinished check. It is not inside a folder of live
     * files or the backup folder, and neither of those is inside it.
     */
    private function scratchOk(string $into, string $dir): void
    {
        if ($into === '') {
            throw new \InvalidArgumentException(__('Name a scratch folder.'));
        }
        $mine = $this->real($into);
        $guarded = [...array_values($this->files->stores()), (string) config('backup.root'), (string) config('backup.people_dir'), $dir];
        foreach (array_filter($guarded, fn ($p) => trim((string) $p) !== '') as $path) {
            $theirs = $this->real(rtrim(str_replace('\\', '/', $path), '/'));
            if ($theirs !== '' && (str_starts_with("$mine/", "$theirs/") || str_starts_with("$theirs/", "$mine/"))) {
                throw new \RuntimeException(__('The scratch folder must be apart from the live file folders and from the backups.'));
            }
        }
        if (is_dir($into) && ! is_file("$into/progress.json") && count(scandir($into) ?: []) > 2) {
            throw new \RuntimeException(__('The scratch folder is not empty. Pick an empty folder or a new name.'));
        }
        if (is_file($into)) {
            throw new \RuntimeException(__('The scratch folder name is a file.'));
        }
    }

    /** A name from an index is written under the scratch folder only: no step upward, no start at the root. */
    private function pathOk(string $name): bool
    {
        return $name !== '/' && ! str_starts_with($name, '/') && ! str_contains($name, "\0")
            && ! preg_match('#(^|/)\.\.?(/|$)#', $name) && ! str_contains($name, '//')
            && (DIRECTORY_SEPARATOR === '/' || ! preg_match('#[\\\\:]#', $name));
    }

    /** The full path of a folder. For a folder not made yet: the full path of its nearest parent, plus the rest. */
    private function real(string $path): string
    {
        $at = $path;
        $rest = '';
        while ($at !== '' && ! file_exists($at) && dirname($at) !== $at) {
            $rest = '/'.basename($at).$rest;
            $at = dirname($at);
        }
        $real = realpath($at);

        return rtrim(str_replace('\\', '/', ($real !== false ? $real : $at).$rest), '/');
    }

    /** The nearest folder that exists, to ask the disk for its free space. */
    private function nearest(string $path): string
    {
        while (! is_dir($path) && dirname($path) !== $path) {
            $path = dirname($path);
        }

        return $path;
    }
}
