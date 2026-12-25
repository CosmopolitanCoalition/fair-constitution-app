<?php

namespace App\Services\Media;

use App\Services\Backup\BackupStore;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Copies a whole media folder from another machine to this box, in pieces (W-1054).
 *
 *   1. The list. `find` on the source writes every file with its size and time. The source is only
 *      read: the one other program that runs there is the sending side of rsync. No option that
 *      deletes or moves a file is ever used, on either side.
 *   2. The pieces. Files that are here already with the same size and time are left out. The rest is
 *      cut into pieces of a size worked out from the free disk of this box. One very large file is a
 *      piece of its own.
 *   3. The copy. Lanes take pieces from both ends of the size order: one the largest, the next the
 *      smallest. A finished piece is compared by size and gets a mark on the disk. A stop costs the
 *      pieces that were on the way. A file is written under its own name, so a stop leaves no part
 *      file behind, and rsync goes on inside a large file that arrived in part.
 *   4. The count. A new list of the source is compared with the folder here: files and bytes on both
 *      sides, and every difference by name.
 *
 * Memory use does not grow with the number of files: lists are read line by line.
 */
class FolderCopy
{
    /** Files in one piece at most. */
    private const PIECE_FILES = 5000;

    /** How often one piece is tried in one run. */
    private const TRIES = 3;

    public function __construct(private readonly BackupStore $box) {}

    /** Bytes per piece: 1/256 of the free disk of this box, between 16 MB and 512 MB. */
    public function pieceBytes(string $into): int
    {
        return (int) max(16 * 1048576, min(512 * 1048576, (float) (@disk_free_space($into) ?: 0) / 256));
    }

    /** Pieces on the way at one time: half the cores, between 1 and 4. */
    public function lanes(): int
    {
        return max(1, min(4, intdiv($this->box->cores(), 2)));
    }

    /**
     * Copies $from into $into. $from is a folder of this machine or user@host:/folder.
     *
     * @param  array{port?: int, key_file?: ?string, lanes?: int, piece_bytes?: int, state?: ?string, check_only?: bool}  $options
     * @param  callable(string): void|null  $progress  one line of text
     * @return array{pieces: int, done_before: int, copied: int, source: array{files: int, bytes: int}, here: array{files: int, bytes: int}, missing: int, different: int, extra: int, examples: list<string>, failed: list<int>, ok: bool}
     */
    public function run(string $from, string $into, array $options = [], ?callable $progress = null): array
    {
        $source = $this->source($from, $options);
        $into = rtrim(str_replace('\\', '/', $into), '/');
        if ($into === '' || str_contains($into, '..')) {
            throw new \InvalidArgumentException(__('Give the full path of the folder on this box.'));
        }
        if ($source['login'] === null && (str_starts_with("$into/", $source['path'].'/') || str_starts_with($source['path'].'/', "$into/"))) {
            throw new \InvalidArgumentException(__('The folder on this box must be apart from the source folder.'));
        }
        $this->box->ensure($into);
        $state = rtrim((string) (($options['state'] ?? null) ?: storage_path('app/folder-copies').'/'.substr(sha1($from.'|'.$into), 0, 16)), '/');
        $this->box->ensure("$state/pieces");
        $lock = fopen("$state/lock", 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException(__('A copy of this folder is running already.'));
        }
        try {
            $source['known_hosts'] = "$state/known-hosts";
            $out = ['pieces' => 0, 'done_before' => 0, 'copied' => 0, 'failed' => []];
            if (empty($options['check_only'])) {
                $out = $this->copy($source, $into, $state, $options, $progress);
            }
            $out += $this->compare($source, $into, $state, $progress);
            $out['ok'] = $out['failed'] === [] && $out['missing'] === 0 && $out['different'] === 0;
            if ($out['ok']) {
                // The next run makes a new list, so files added to the source later are found.
                $this->box->remove("$state/pieces");
                @unlink("$state/plan.json");
            }

            return $out;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Steps 1 to 3. */
    private function copy(array $source, string $into, string $state, array $options, ?callable $progress): array
    {
        $plan = json_decode((string) @file_get_contents("$state/plan.json"), true);
        if (! is_array($plan)) {
            $plan = $this->plan($source, $into, $state, (int) (($options['piece_bytes'] ?? 0) ?: $this->pieceBytes($into)), $progress);
        }
        $open = [];
        $doneBytes = 0;
        foreach ($plan['pieces'] as $n => $bytes) {
            is_file("$state/pieces/$n.done") ? $doneBytes += $bytes : $open[$n] = $bytes;
        }
        $before = count($plan['pieces']) - count($open);
        $out = ['pieces' => count($plan['pieces']), 'done_before' => $before, 'copied' => 0, 'failed' => []];
        $total = array_sum($plan['pieces']);
        $free = @disk_free_space($into);
        if ($free !== false && $free < ($total - $doneBytes) * 1.02) {
            throw new \RuntimeException(trans_choice('{1} Not enough free disk space: the copy needs :total byte and :free are free.|[2,*] Not enough free disk space: the copy needs :total bytes and :free are free.', (int) ($total - $doneBytes), ['total' => $total - $doneBytes, 'free' => (int) $free]));
        }
        $progress && $progress(trans_choice('{1} :count piece, :total bytes to copy. :before pieces were finished before.|[2,*] :count pieces, :total bytes to copy. :before pieces were finished before.', count($plan['pieces']), ['count' => count($plan['pieces']), 'total' => $total - $doneBytes, 'before' => $before]));
        asort($open);
        $lanes = max(1, (int) (($options['lanes'] ?? 0) ?: $this->lanes()));
        $running = [];
        $tries = [];
        $started = $told = microtime(true);
        $startBytes = $doneBytes;
        try {
            while ($open !== [] || $running !== []) {
                for ($lane = 0; $lane < $lanes && $open !== []; $lane++) {
                    if (! isset($running[$lane])) {
                        // Even lanes take the largest piece that waits, odd lanes the smallest.
                        $n = $lane % 2 === 0 ? array_key_last($open) : array_key_first($open);
                        unset($open[$n]);
                        $running[$lane] = [$n, $this->send($source, "$state/pieces/$n.list", $into)];
                    }
                }
                usleep(50000);
                foreach ($running as $lane => [$n, $process]) {
                    if ($process->isRunning()) {
                        continue;
                    }
                    unset($running[$lane]);
                    if ($process->isSuccessful() && $this->arrived("$state/pieces/$n.list", "$state/pieces/$n.sizes", $into)) {
                        touch("$state/pieces/$n.done");
                        $out['copied']++;
                        $doneBytes += $plan['pieces'][$n];
                        $progress && $progress(sprintf('piece %d done, %d of %d, %d of %d bytes, %s', $n, $before + $out['copied'], count($plan['pieces']), $doneBytes, $total,
                            BackupStore::pace($started, $doneBytes - $startBytes, $total - $startBytes)));
                        $told = microtime(true);
                    } elseif (($tries[$n] = ($tries[$n] ?? 1) + 1) <= self::TRIES) {
                        $open = [$n => $plan['pieces'][$n]] + $open;
                        asort($open);
                    } else {
                        $out['failed'][] = $n;
                        $progress && $progress(sprintf('piece %d did not arrive whole after %d tries: %s', $n, self::TRIES, mb_substr(trim($process->getErrorOutput()), 0, 300)));
                    }
                }
                if ($progress && microtime(true) - $told >= 10) {
                    $told = microtime(true);
                    $progress(trans_choice('{1} :count piece on the way, :before of :count_2 done, :started|[2,*] :count pieces on the way, :before of :count_2 done, :started', count($running), ['count' => count($running), 'before' => $before + $out['copied'], 'count_2' => count($plan['pieces']), 'started' => BackupStore::pace($started, $doneBytes - $startBytes, $total - $startBytes)]));
                }
            }
        } finally {
            foreach ($running as [, $process]) {
                $process->stop(2);
            }
        }

        return $out;
    }

    /** Steps 1 and 2. The plan is written last, so a stop before it starts the list again. */
    private function plan(array $source, string $into, string $state, int $pieceBytes, ?callable $progress): array
    {
        $this->box->remove("$state/pieces");
        $this->box->ensure("$state/pieces");
        $this->listSource($source, "$state/source.list");
        $pieces = [];
        $n = 1;
        $files = $bytes = $here = 0;
        $list = $sizes = null;
        $close = function () use (&$pieces, &$n, &$files, &$bytes, &$list, &$sizes) {
            if ($list !== null) {
                fclose($list);
                fclose($sizes);
                $pieces[$n++] = $bytes;
                $list = null;
                $files = $bytes = 0;
            }
        };
        foreach ($this->entries("$state/source.list") as [$size, $time, $path]) {
            $mine = "$into/$path";
            if (is_file($mine) && filesize($mine) === $size && filemtime($mine) === $time) {
                $here++;

                continue;
            }
            if ($list !== null && ($bytes + $size > $pieceBytes || $files >= self::PIECE_FILES)) {
                $close();
            }
            if ($list === null) {
                $list = fopen("$state/pieces/$n.list", 'wb');
                $sizes = fopen("$state/pieces/$n.sizes", 'wb');
            }
            fwrite($list, $path."\0");
            fwrite($sizes, $size."\0");
            $files++;
            $bytes += $size;
        }
        $close();
        $plan = ['piece_bytes' => $pieceBytes, 'pieces' => $pieces];
        file_put_contents("$state/plan.json.part", json_encode($plan));
        rename("$state/plan.json.part", "$state/plan.json");
        $progress && $progress(sprintf('list: %d pieces of about %d bytes, %d files are here already', count($pieces), $pieceBytes, $here));

        return $plan;
    }

    /** Step 4. The differences go to differences.txt in the state folder, the first ones into the answer. */
    private function compare(array $source, string $into, string $state, ?callable $progress): array
    {
        $this->listSource($source, "$state/source.list");
        $out = ['source' => ['files' => 0, 'bytes' => 0], 'here' => ['files' => 0, 'bytes' => 0], 'missing' => 0, 'different' => 0, 'extra' => 0, 'examples' => []];
        $notes = fopen("$state/differences.txt", 'wb');
        $matched = 0;
        clearstatcache();
        foreach ($this->entries("$state/source.list") as [$size, , $path]) {
            $out['source']['files']++;
            $out['source']['bytes'] += $size;
            $mine = "$into/$path";
            $there = is_file($mine);
            $matched += (int) $there;
            if ($there && filesize($mine) === $size) {
                continue;
            }
            $out[$there ? 'different' : 'missing']++;
            $line = ($there ? 'different size: ' : 'missing: ').$path;
            fwrite($notes, $line."\n");
            count($out['examples']) < 10 && $out['examples'][] = $line;
        }
        fclose($notes);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($into, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && ! $file->isLink()) {
                $out['here']['files']++;
                $out['here']['bytes'] += $file->getSize();
            }
        }
        $out['extra'] = max(0, $out['here']['files'] - $matched);
        $progress && $progress(sprintf('count: %d files and %d bytes at the source, %d files and %d bytes here', $out['source']['files'], $out['source']['bytes'], $out['here']['files'], $out['here']['bytes']));

        return $out;
    }

    // ── The other machine ───────────────────────────────────────────────────

    /** @return array{login: ?string, path: string, port: int, key_file: ?string, known_hosts: string} */
    private function source(string $from, array $options): array
    {
        $from = rtrim(str_replace('\\', '/', $from), '/');
        if (! preg_match('#^(?:([A-Za-z0-9_][A-Za-z0-9._-]*@[A-Za-z0-9][A-Za-z0-9.-]*):)?(/[A-Za-z0-9 ._/-]+)$#', $from, $m) || str_contains($from, '..')) {
            throw new \InvalidArgumentException(__('Write the source as user@host:/folder, or as the full path of a folder.'));
        }
        $key = ($options['key_file'] ?? null) ?: null;
        if ($key !== null && ! is_file($key)) {
            throw new \InvalidArgumentException(__('The key file cannot be read.'));
        }

        return ['login' => $m[1] !== '' ? $m[1] : null, 'path' => $m[2], 'port' => max(1, min(65535, (int) (($options['port'] ?? 0) ?: 22))), 'key_file' => $key, 'known_hosts' => ''];
    }

    /** @return list<string> */
    private function ssh(array $source): array
    {
        return [$this->program('ssh'), '-p', (string) $source['port'], '-o', 'BatchMode=yes', '-o', 'ServerAliveInterval=30', '-o', 'StrictHostKeyChecking=accept-new', '-o', __('UserKnownHostsFile=:known_hosts', ['known_hosts' => $source['known_hosts']]),
            ...($source['key_file'] ? ['-i', $source['key_file'], '-o', 'IdentitiesOnly=yes'] : [])];
    }

    /** Writes "<size>\t<time>\t<path>\0" for every file of the source, in one read of its folders. */
    private function listSource(array $source, string $file): void
    {
        $find = ['find', $source['path'], '-type', 'f', '-printf', '%s\t%T@\t%P\0'];
        $process = new Process($source['login'] === null ? $find : [...$this->ssh($source), $source['login'], implode(' ', array_map('escapeshellarg', $find))]);
        $process->setTimeout(null);
        $process->disableOutput();
        $out = fopen("$file.part", 'wb');
        $error = '';
        $process->run(function (string $type, string $text) use ($out, &$error) {
            $type === Process::OUT ? fwrite($out, $text) : $error = mb_substr($error.$text, 0, 500);
        });
        fclose($out);
        if (! $process->isSuccessful()) {
            throw new \RuntimeException(__('The source folder could not be listed: :error', ['error' => trim($error)]));
        }
        rename("$file.part", $file);
    }

    /** @return \Generator<int, array{0: int, 1: int, 2: string}> size, time in seconds, path */
    private function entries(string $file): \Generator
    {
        $in = fopen($file, 'rb');
        try {
            while (($line = stream_get_line($in, 1048576, "\0")) !== false && $line !== '') {
                [$size, $time, $path] = explode("\t", $line, 3);
                yield [(int) $size, (int) $time, $path];
            }
        } finally {
            fclose($in);
        }
    }

    private function send(array $source, string $list, string $into): Process
    {
        $process = new Process([$this->program('rsync'), '--times', '--inplace', '--secluded-args', '--from0', '--files-from='.$list,
            ...($source['login'] === null ? [] : ['-e', implode(' ', array_map('escapeshellarg', $this->ssh($source)))]),
            ($source['login'] === null ? '' : $source['login'].':').$source['path'].'/', $into.'/']);
        $process->setTimeout(null);
        $process->start();

        return $process;
    }

    /** True when every file of a piece is here with the size the list names. */
    private function arrived(string $list, string $sizes, string $into): bool
    {
        clearstatcache();
        $a = fopen($list, 'rb');
        $b = fopen($sizes, 'rb');
        try {
            while (($path = stream_get_line($a, 1048576, "\0")) !== false && $path !== '') {
                if (! is_file("$into/$path") || filesize("$into/$path") !== (int) stream_get_line($b, 64, "\0")) {
                    return false;
                }
            }
        } finally {
            fclose($a);
            fclose($b);
        }

        return true;
    }

    private function program(string $name): string
    {
        return (new ExecutableFinder)->find($name) ?? throw new \RuntimeException(__('This box has no :name program. Rebuild the app container.', ['name' => $name]));
    }
}
