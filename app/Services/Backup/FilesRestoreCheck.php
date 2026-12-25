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
 * The scratch folder is never a folder that holds live files or backups. A sealed archive is opened
 * into the scratch folder first, one part at a time, and removed after its part.
 *
 * With $live each compared file goes from the scratch folder into the file folder of this box it
 * came from (W-1039, the restore on a fresh box). A file that is there already is never replaced:
 * an equal one counts as same, another one counts as kept.
 */
class FilesRestoreCheck
{
    public function __construct(private readonly BackupStore $store, private readonly FilesBackup $files) {}

    private SealedFolder $folder;

    /** @var array<string, string> the file folders of this box, only for a restore into them */
    private array $live = [];

    /**
     * @param  string|null  $key  the backup key; null: the key of this box
     * @param  bool  $keep  leave the restored files in the scratch folder
     * @param  callable(string): void|null  $progress  one line of text after each part
     * @return array{problems: list<string>, parts: int, files: int, bytes: int, gone: int, placed: int, same: int, kept: int}
     */
    public function run(string $dir, string $into, bool $keep = false, ?callable $progress = null, ?string $key = null, bool $allowUnsealed = false, bool $live = false): array
    {
        $out = ['problems' => [], 'parts' => 0, 'files' => 0, 'bytes' => 0, 'gone' => 0, 'placed' => 0, 'same' => 0, 'kept' => 0];
        $m = $this->store->manifest($dir);
        if ($m === null || ($m['kind'] ?? '') !== 'files') {
            $out['problems'][] = __('No file backup in this folder.');

            return $out;
        }
        $this->folder = SealedFolder::of($m, $key);
        $problem = $this->folder->problem($allowUnsealed);
        $out['problems'] = $problem !== null ? [$problem] : $this->store->check($dir);
        if ($live && $out['problems'] === []) {
            $this->live = $this->files->stores();
            foreach (array_diff((array) ($m['stores'] ?? []), array_keys($this->live)) as $name) {
                $out['problems'][] = __('This box has no file folder with the name :name. Make it first.', ['name' => $name]);
            }
        }
        if ($out['problems']) {
            return $out;
        }
        $into = rtrim(str_replace('\\', '/', $into), '/');
        $this->scratchOk($into, $dir);
        $total = (int) ($m['totals']['bytes'] ?? 0);
        if ($keep) {
            $free = @disk_free_space($this->nearest($into));
            if ($free !== false && $free < $total * 1.05) {
                throw new \RuntimeException(trans_choice('{1} Not enough free disk space to keep the restored files: they need :total byte and :free are free.|[2,*] Not enough free disk space to keep the restored files: they need :total bytes and :free are free.', (int) ($total * 1.05), ['total' => (int) ($total * 1.05), 'free' => (int) $free]));
            }
        }
        $this->store->ensure($into);
        // A check and a restore into the live folders are two different runs of the same folder.
        $run = basename($dir).($live ? ' live' : '');
        $state = $this->store->readProgress($into) + ['backup' => $run, 'parts' => []];
        if ($state['backup'] !== $run) {
            throw new \RuntimeException(__('The scratch folder holds the check of another backup. Empty it or pick another folder.'));
        }
        $this->store->writeProgress($into, $state);

        $bases = [];
        foreach (array_keys((array) ($m['files'] ?? [])) as $path) {
            if (preg_match('/^(files-\d{4,})\.index\.jsonl\.gz(\.sealed)?$/', (string) $path, $hit)) {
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
            foreach (['placed', 'same', 'kept'] as $what) {
                $out[$what] += (int) ($part[$what] ?? 0);
            }
            array_push($out['problems'], ...(array) $part['problems']);
        }
        if ($out['files'] !== (int) ($m['totals']['files'] ?? -1)) {
            $out['problems'][] = trans_choice('{1} The backup names :files file and :files_2 came back.|[2,*] The backup names :files files and :files_2 came back.', (int) ($m['totals']['files'] ?? 0), ['files' => (int) ($m['totals']['files'] ?? 0), 'files_2' => $out['files']]);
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
     * @return array{files: int, bytes: int, gone: int, problems: list<string>, placed: int, same: int, kept: int}
     */
    private function part(string $dir, string $base, string $into, bool $keep): array
    {
        $files = $bytes = $gone = 0;
        $moved = ['placed' => 0, 'same' => 0, 'kept' => 0];
        $bad = [];
        // The opened archive and index of a sealed backup. The name starts with a dot, which no file folder has.
        $opened = "$into/.opened";
        $this->store->remove($opened);
        $zip = new \ZipArchive;
        $open = PlacedFile::parts("$dir/".$this->folder->stored("$base.zip")) !== [] && $zip->open($this->folder->clear($dir, "$base.zip", $opened), \ZipArchive::RDONLY) === true;
        $index = gzopen($this->folder->clear($dir, "$base.index.jsonl.gz", $opened), 'rb');
        if ($index === false) {
            return ['files' => 0, 'bytes' => 0, 'gone' => 0, 'problems' => [__(':base: the index cannot be read.', ['base' => $base])]] + $moved;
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
                } elseif ($this->live !== []) {
                    $moved[$this->place($target, (string) $row['s'], (string) $row['p'])]++;
                }
                $files++;
                $bytes += $size;
                $keep && $this->live === [] || @unlink($target);
            }
        } finally {
            gzclose($index);
            $open && $zip->close();
            $this->store->remove($opened);
        }

        // A long list of the same fault helps nobody. The count is kept, the text is cut.
        return ['files' => $files, 'bytes' => $bytes, 'gone' => $gone, 'problems' => count($bad) > 20 ? [...array_slice($bad, 0, 20), trans_choice('{1} :base: :count more problem.|[2,*] :base: :count more problems.', (int) ((count($bad) - 20)), ['base' => $base, 'count' => (count($bad) - 20)])] : $bad] + $moved;
    }

    /**
     * Puts one compared file into its live folder. A file that is there is left as it is. The file
     * gets the owner of the folder, so the web process can read what a root console wrote.
     */
    private function place(string $from, string $store, string $path): string
    {
        $root = $this->live[$store];
        $to = "$root/$path";
        if (is_file($to) || is_link($to)) {
            return hash_equals((string) @hash_file('sha256', $to), (string) hash_file('sha256', $from)) ? 'same' : 'kept';
        }
        $made = [];
        for ($up = dirname($to); ! is_dir($up); $up = dirname($up)) {
            $made[] = $up;
        }
        if ((! is_dir(dirname($to)) && ! @mkdir(dirname($to), 0775, true) && ! is_dir(dirname($to))) || ! copy($from, "$to.restoring") || ! rename("$to.restoring", $to)) {
            throw new \RuntimeException(__('Cannot write into the file folder :store of this box.', ['store' => $store]));
        }
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            foreach ([...$made, $to] as $new) {
                @chown($new, (int) fileowner($root));
                @chgrp($new, (int) filegroup($root));
            }
        }

        return 'placed';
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
