<?php

namespace App\Services\Display;

use App\Jobs\Display\BoxCopyStep;
use App\Services\Media\PersonalMediaFolder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Copy to my media folder" for a file or a folder of a USB drive of the display box (W-0741, lane box-files).
 *
 * The copy is a queued job of bounded steps. Each step reads the drive through the box's device service,
 * one bounded range at a time, and adds the bytes to a ".part" file in the person's media folder. When a
 * file is whole, its ".part" file takes the real name. The size of the ".part" file is the place where a
 * copy goes on after a stop, a crash or a restart, so at most one read is lost. Before a copy starts or
 * goes on, the free space of the media folder's disk is checked against the bytes still to copy.
 *
 * Only files of the kinds the display opens are copied. Nothing on the drive is run: the box only reads
 * the bytes, and the copied files are written without the right to run.
 *
 * Every read here is one row by its key or one person's few rows.
 */
class BoxCopies
{
    /** The folder in the media folder that holds every copy from a drive. */
    public const FOLDER = 'From USB drives';

    public function __construct(
        private readonly BoxHelper $box,
        private readonly BoxDriveStream $stream,
        private readonly PersonalMediaFolder $media,
    ) {}

    /**
     * Starts a copy of one file or one folder of a mounted drive. $caller holds the display and the level
     * (BoxAccess::caller). Returns [status, answer]: 200 and the copy's state, or a refusal and a message.
     *
     * @param  array{level: ?string, display: string}  $caller
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function start(string $userId, array $caller, string $drive, string $path): array
    {
        $root = $this->media->root($userId);
        if ($root === null || ! is_writable($root)) {
            return [409, ['message' => __('Connect your media folder first, under Connected services. The app must be able to write to it.')]];
        }
        [$status, $tree] = $this->box->call('drives', [
            'action' => 'tree', 'id' => $drive, 'path' => $path,
            'display' => $caller['display'], 'caller' => ['level' => $caller['level'], 'guest_pair' => false],
        ], max(5, (int) config('display.box_long_seconds', 75)));
        if ($status < 200 || $status >= 300) {
            return [$status === 401 ? 502 : $status, ['message' => (string) ($tree['error'] ?? __('The box could not list those files.'))]];
        }
        if (! ($tree['folder'] ?? true) && BoxDriveStream::kind($path) === null) {
            return [415, ['message' => __('The display does not open that kind of file, so it does not copy it.')]];
        }
        $files = $this->cleanList($tree['files'] ?? null, ! ($tree['folder'] ?? true));
        if ($files === null) {
            return [502, ['message' => __('The box gave a list of files the box cannot use.')]];
        }
        if ($files === []) {
            return [422, ['message' => __('There is nothing here the display can open, so there is nothing to copy.')]];
        }
        $max = max(1, (int) config('display.copy_max_files', 5000));
        if (count($files) > $max) {
            return [413, ['message' => __('That folder holds too many files to copy at once. Copy a smaller folder.')]];
        }
        $total = array_sum(array_column($files, 'size'));
        $label = self::segment((string) ($tree['label'] ?? '')) ?: self::segment($drive);
        $single = ! ($tree['folder'] ?? true);
        $name = self::segment((string) ($tree['name'] ?? ''));
        if ($single && $name === '') {
            // For one file the target must end in a name: destination() replaces that last part with the file's own name.
            $name = self::segment(basename($path));
        }
        if ($single && $name === '') {
            return [422, ['message' => __('That file name cannot be used in the media folder.')]];
        }
        $target = self::FOLDER.'/'.$label.($name !== '' ? '/'.$name : '');
        $short = $this->shortOfSpace($root, $total);
        if ($short !== null) {
            return [507, ['message' => $short]];
        }
        $id = (string) Str::uuid();
        $chain = Str::random(24);
        DB::table('box_copies')->insert([
            'id' => $id, 'user_id' => $userId, 'display' => $caller['display'], 'caller_level' => (string) $caller['level'],
            'drive' => $drive, 'drive_label' => mb_substr((string) ($tree['label'] ?? ''), 0, 120), 'source_path' => $path, 'target' => $target,
            'single' => ! ($tree['folder'] ?? true), 'files' => json_encode($files), 'files_total' => count($files), 'files_done' => 0,
            'bytes_total' => $total, 'bytes_done' => 0, 'status' => 'running', 'message' => null, 'chain' => $chain,
            'run_started_at' => now(), 'run_bytes_start' => 0, 'finished_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        BoxCopyStep::dispatch($id, $chain);

        return [200, $this->state($id)];
    }

    /** Stops a running copy of the person. The ".part" file stays, so the copy can go on later. */
    public function stop(string $userId, string $id): ?array
    {
        $row = $this->own($userId, $id);
        if ($row === null) {
            return null;
        }
        if ($row->status === 'running') {
            DB::table('box_copies')->where('id', $id)->update(['status' => 'stopped', 'message' => __('Stopped. Press Go on to copy the rest.'), 'updated_at' => now()]);
        }

        return $this->state($id);
    }

    /**
     * Goes on with a stopped or failed copy of the person, from the display it runs on now.
     *
     * @param  array{level: ?string, display: string}  $caller
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function resume(string $userId, string $id, array $caller): array
    {
        $row = $this->own($userId, $id);
        if ($row === null) {
            return [404, ['message' => __('That copy is not yours or no longer exists.')]];
        }
        if (! in_array($row->status, ['stopped', 'failed'], true)) {
            return [200, $this->state($id)];
        }
        $root = $this->media->root($userId);
        if ($root === null) {
            return [409, ['message' => __('Connect your media folder first, under Connected services.')]];
        }
        $short = $this->shortOfSpace($root, max(0, (int) $row->bytes_total - (int) $row->bytes_done));
        if ($short !== null) {
            return [507, ['message' => $short]];
        }
        $chain = Str::random(24);
        DB::table('box_copies')->where('id', $id)->update([
            'status' => 'running', 'message' => null, 'chain' => $chain, 'display' => $caller['display'], 'caller_level' => (string) $caller['level'],
            'run_started_at' => now(), 'run_bytes_start' => (int) $row->bytes_done, 'updated_at' => now(),
        ]);
        BoxCopyStep::dispatch($id, $chain);

        return [200, $this->state($id)];
    }

    /**
     * One bounded step of a copy: reads ranges and writes them until the time budget is used or the copy is
     * done. Returns the copy's status after the step: running (more to do), stopped, done or failed. A step of
     * an older chain returns "stale", and one that finds another step working returns "busy", at once and
     * without a change.
     */
    public function step(string $id, ?string $chain, float $seconds): string
    {
        $lock = Cache::lock('box-copy:'.$id, (int) ceil($seconds) + 60);
        if (! $lock->get()) {
            return 'busy';
        }
        try {
            return $this->work($id, $chain, $seconds);
        } finally {
            $lock->release();
        }
    }

    private function work(string $id, ?string $chain, float $seconds): string
    {
        $row = DB::table('box_copies')->where('id', $id)->first();
        if ($row === null) {
            return 'gone';
        }
        if ($chain !== null && $row->chain !== $chain) {
            // A step of an older chain. It hands on nothing, so only the newest chain goes on.
            return 'stale';
        }
        if ($row->status !== 'running') {
            return (string) $row->status;
        }
        $root = $this->media->root((string) $row->user_id);
        if ($root === null) {
            return $this->fail($id, __('The media folder cannot be reached. Connect it again, then press Go on.'));
        }
        $files = json_decode((string) $row->files, true) ?: [];
        $chunk = max(256 * 1024, min(64 * 1024 * 1024, (int) config('display.copy_chunk_bytes', 4 * 1024 * 1024)));
        $wait = max(5, (int) config('display.box_seconds', 20));
        $until = microtime(true) + max(1.0, $seconds);
        $done = (int) $row->files_done;
        $before = 0;
        for ($i = 0; $i < $done && $i < count($files); $i++) {
            $before += (int) $files[$i]['size'];
        }
        $body = ['display' => (string) $row->display, 'caller' => ['level' => (string) $row->caller_level, 'guest_pair' => false], 'id' => (string) $row->drive];

        while ($done < count($files)) {
            $file = $files[$done];
            $size = (int) $file['size'];
            $rel = $row->single ? '' : (string) $file['path'];
            $dest = $this->destination($root, (string) $row->target, $rel, (bool) $row->single, (string) $row->source_path);
            if ($dest === null) {
                return $this->fail($id, __('A file name on the drive cannot be used in the media folder.'));
            }
            if (is_file($dest) && ! is_link($dest) && filesize($dest) === $size && ! is_file($dest.'.part')) {
                // This file was finished before a stop. It is not copied again.
                $done++;
                $before += $size;

                continue;
            }
            $part = $dest.'.part';
            clearstatcache(true, $part);
            $offset = is_file($part) ? (int) filesize($part) : 0;
            if ($offset > $size) {
                @unlink($part);
                $offset = 0;
            }
            if (! is_file($part) && @touch($part) === false) {
                return $this->fail($id, __('The app cannot write to the media folder.'));
            }
            $source = $row->single ? (string) $row->source_path : ltrim(rtrim((string) $row->source_path, '/').'/'.$file['path'], '/');
            while ($offset < $size) {
                if (microtime(true) >= $until) {
                    $this->progress($id, $done, $before + $offset);

                    return 'running';
                }
                // A stop pressed during this step ends it after the current read. So does a newer chain.
                $now = DB::table('box_copies')->where('id', $id)->first(['status', 'chain']);
                if ($now === null || $now->status !== 'running' || ($chain !== null && $now->chain !== $chain)) {
                    $this->progress($id, $done, $before + $offset);

                    return $now === null ? 'gone' : ($now->status !== 'running' ? (string) $now->status : 'stale');
                }
                [$status, $bytes, $whole, $error] = $this->stream->chunk($body + ['path' => $source], $offset, min($chunk, $size - $offset), $wait);
                if (($status !== 200 && $status !== 206) || $bytes === '') {
                    $this->progress($id, $done, $before + $offset);

                    return $this->fail($id, $error !== '' ? $error.' '.__('Press Go on to try again.') : __('The box stopped giving the file. Press Go on to try again.'));
                }
                // A whole-file answer to a range read past the start would add the start again: it is refused.
                if (($whole !== null && $whole !== $size) || ($status === 200 && $offset > 0)) {
                    return $this->fail($id, __('A file changed on the drive while it was copied. Start the copy again.'));
                }
                $bytes = substr($bytes, 0, $size - $offset);
                if (file_put_contents($part, $bytes, FILE_APPEND) !== strlen($bytes)) {
                    return $this->fail($id, __('The media folder is full or cannot be written. Make room, then press Go on.'));
                }
                $offset += strlen($bytes);
                $this->progress($id, $done, $before + $offset);
            }
            clearstatcache(true, $part);
            if ((int) filesize($part) !== $size) {
                return $this->fail($id, __('A copied file has the wrong size. Press Go on to try again.'));
            }
            $final = $this->freeName($dest);
            if (! @rename($part, $final)) {
                return $this->fail($id, __('The app cannot write to the media folder.'));
            }
            // A copied file is never given the right to run.
            @chmod($final, 0644);
            $done++;
            $before += $size;
            $this->progress($id, $done, $before);
        }
        DB::table('box_copies')->where('id', $id)->update(['status' => 'done', 'message' => null, 'files_done' => $done, 'bytes_done' => $before, 'finished_at' => now(), 'updated_at' => now()]);

        return 'done';
    }

    /**
     * What the display shows of one copy: the counts, the share done, the speed and the time left.
     *
     * @return array<string, mixed>|null
     */
    public function state(string $id): ?array
    {
        $row = DB::table('box_copies')->where('id', $id)->first();
        if ($row === null) {
            return null;
        }
        $total = (int) $row->bytes_total;
        $doneBytes = (int) $row->bytes_done;
        $elapsed = $row->run_started_at ? max(0, now()->getTimestamp() - \Illuminate\Support\Carbon::parse($row->run_started_at)->getTimestamp()) : 0;
        $moved = max(0, $doneBytes - (int) $row->run_bytes_start);
        $rate = $elapsed > 0 ? $moved / $elapsed : 0;
        $files = json_decode((string) $row->files, true) ?: [];
        $current = $files[(int) $row->files_done]['path'] ?? null;

        return [
            'id' => (string) $row->id, 'status' => (string) $row->status, 'message' => $row->message, 'target' => (string) $row->target,
            'drive' => (string) $row->drive, 'drive_label' => (string) $row->drive_label, 'source' => (string) $row->source_path,
            'files_total' => (int) $row->files_total, 'files_done' => (int) $row->files_done,
            'bytes_total' => $total, 'bytes_done' => $doneBytes, 'percent' => $total > 0 ? (int) floor($doneBytes * 100 / $total) : ($row->status === 'done' ? 100 : 0),
            'current' => $row->status === 'running' ? ($row->single ? basename((string) $row->source_path) : $current) : null,
            'elapsed_seconds' => $row->status === 'running' ? $elapsed : null,
            'bytes_per_second' => $row->status === 'running' ? (int) $rate : null,
            'left_seconds' => $row->status === 'running' && $rate > 0 ? (int) ceil(($total - $doneBytes) / $rate) : null,
        ];
    }

    /**
     * The person's latest copies, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(string $userId, int $limit = 10): array
    {
        $ids = DB::table('box_copies')->where('user_id', $userId)->orderByDesc('created_at')->limit($limit)->pluck('id');

        return $ids->map(fn ($id) => $this->state((string) $id))->filter()->values()->all();
    }

    private function own(string $userId, string $id): ?object
    {
        return DB::table('box_copies')->where('id', $id)->where('user_id', $userId)->first();
    }

    private function progress(string $id, int $filesDone, int $bytesDone): void
    {
        DB::table('box_copies')->where('id', $id)->update(['files_done' => $filesDone, 'bytes_done' => $bytesDone, 'updated_at' => now()]);
    }

    private function fail(string $id, string $message): string
    {
        DB::table('box_copies')->where('id', $id)->update(['status' => 'failed', 'message' => $message, 'updated_at' => now()]);

        return 'failed';
    }

    /** A sentence when the disk of the media folder has too little free space for $need bytes, else null. */
    private function shortOfSpace(string $root, int $need): ?string
    {
        // Resolved on each check, so a fake bound in a test is seen by a controller made before it.
        $free = app(DiskSpace::class)->free($root);
        if ($free === null) {
            return null;
        }
        $reserve = max(0, (int) config('display.copy_reserve_bytes', 256 * 1024 * 1024));
        if ($need + $reserve <= $free) {
            return null;
        }

        return __('There is not enough free space in your media folder. The copy needs :need and :free is free.', ['need' => self::size($need + $reserve), 'free' => self::size($free)]);
    }

    /**
     * The full path a file is written to, inside the media folder. The folders on the way are made.
     * Null when a part of the name cannot be used or the path would leave the media folder.
     */
    private function destination(string $root, string $target, string $rel, bool $single, string $source): ?string
    {
        $parts = explode('/', $target);
        if (! $single) {
            $parts = array_merge($parts, explode('/', $rel));
        } else {
            $name = self::segment(basename($source));
            if ($name === '') {
                return null;
            }
            // For one file the target ends in the file's own name. The file goes in the folder above it.
            array_pop($parts);
            $parts[] = $name;
        }
        foreach ($parts as $p) {
            if ($p === '' || $p === '.' || $p === '..' || str_contains($p, "\0") || str_contains($p, '\\') || strlen($p) > 255) {
                return null;
            }
        }
        $dir = $root.DIRECTORY_SEPARATOR.implode(DIRECTORY_SEPARATOR, array_slice($parts, 0, -1));
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            return null;
        }
        $real = realpath($dir);
        if ($real === false || ($real !== $root && ! str_starts_with($real, $root.DIRECTORY_SEPARATOR))) {
            return null;
        }

        return $real.DIRECTORY_SEPARATOR.end($parts);
    }

    /** The name a finished file takes: its own, or the same with a number when another file holds that name. */
    private function freeName(string $dest): string
    {
        if (! file_exists($dest)) {
            return $dest;
        }
        $info = pathinfo($dest);
        $ext = isset($info['extension']) ? '.'.$info['extension'] : '';
        for ($n = 2; $n < 1000; $n++) {
            $try = $info['dirname'].DIRECTORY_SEPARATOR.$info['filename'].' ('.$n.')'.$ext;
            if (! file_exists($try)) {
                return $try;
            }
        }

        return $info['dirname'].DIRECTORY_SEPARATOR.$info['filename'].' ('.Str::random(6).')'.$ext;
    }

    /**
     * The box's file list, checked: each path is a clean relative path of an allowed kind with a whole size.
     * Null when the list is malformed.
     *
     * @return list<array{path: string, size: int}>|null
     */
    private function cleanList(mixed $files, bool $single): ?array
    {
        if (! is_array($files)) {
            return null;
        }
        $out = [];
        foreach ($files as $f) {
            if (! is_array($f) || ! is_string($f['path'] ?? null) || ! is_int($f['size'] ?? null) || $f['size'] < 0) {
                return null;
            }
            $path = BoxDriveStream::cleanPath($f['path']);
            if ($path === null || ($single ? $path !== '' : ($path === '' || BoxDriveStream::kind($path) === null))) {
                return null;
            }
            $out[] = ['path' => $path, 'size' => $f['size']];
        }

        return $out;
    }

    /** One folder or file name made safe for the media folder: no slash, no control sign, bounded. */
    public static function segment(string $name): string
    {
        $name = preg_replace('/[\x00-\x1f\x7f\/\\\\:*?"<>|]+/u', '_', $name) ?? '';
        $name = trim($name, " .\t");

        return mb_substr($name, 0, 120);
    }

    private static function size(int $bytes): string
    {
        return $bytes >= 1_000_000_000 ? __(':size GB', ['size' => round($bytes / 1_000_000_000, 1)]) : __(':size MB', ['size' => max(1, (int) round($bytes / 1_000_000))]);
    }
}
