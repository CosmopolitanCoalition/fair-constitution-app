<?php

namespace App\Services\Backup;

/**
 * Writes the files of a backup into a folder on another disk (W-0511, W-0513).
 *
 * A file goes in bounded pieces, so a large file shows its progress and a stop costs one piece: the
 * next run goes on where the ".part" file ends. The bytes are pushed out to the disk before the file
 * gets its name, and the whole file is read back and compared with its hash. The folder asks for no
 * owner and no file rights, because exFAT and FAT32 have none.
 */
class PlaceWriter
{
    /** The largest file FAT32 holds. */
    private const FAT32_BYTES = 4294967295;

    /** The size of a part on such a disk. */
    private const PART_BYTES = 2147483648;

    public function __construct(private readonly BackupStore $store) {}

    /** Bytes written at one time: a thirty-second of the memory, between 256 KB and 16 MB. */
    public function pieceBytes(): int
    {
        return (int) max(262144, min(16777216, intdiv($this->store->memoryBytes(), 32)));
    }

    /** The largest file the disk of a folder takes, or null when it takes any. */
    public function largest(string $folder): ?int
    {
        if ((int) config('backup.place_max_file_bytes') > 0) {
            return (int) config('backup.place_max_file_bytes');
        }

        return in_array($this->format($folder), ['vfat', 'msdos'], true) ? self::FAT32_BYTES : null;
    }

    /** The format of the disk a folder is on, from the mount table of this container. Empty: not known. */
    public function format(string $folder): string
    {
        $best = ['', ''];
        foreach (explode("\n", (string) @file_get_contents('/proc/self/mounts')) as $line) {
            $f = explode(' ', $line);
            $at = str_replace('\\040', ' ', $f[1] ?? '');
            if (isset($f[2]) && str_starts_with(rtrim($folder, '/').'/', rtrim($at, '/').'/') && strlen($at) >= strlen($best[0])) {
                $best = [$at, $f[2]];
            }
        }

        return $best[1];
    }

    /** True when the file is there with this size and hash. */
    public function has(string $to, int $size, string $sha): bool
    {
        return PlacedFile::parts($to) !== [] && PlacedFile::size($to) === $size && hash_equals($sha, PlacedFile::sha256($to));
    }

    /**
     * Writes $from as $to and compares the result with $sha.
     *
     * @param  callable(int): void|null  $tick  bytes of this file written so far
     */
    public function put(string $from, string $to, string $sha, ?callable $tick = null): void
    {
        $name = basename($to);
        $size = (int) filesize($from);
        if (! is_dir(dirname($to)) && ! @mkdir(dirname($to), 0700, true) && ! is_dir(dirname($to))) {
            throw new \RuntimeException(__('The folder for :path cannot be made at the target.', ['path' => $name]));
        }
        $largest = $this->largest(dirname($to));
        $whole = $largest === null || $size <= $largest;
        $partBytes = $whole ? max(1, $size) : min($largest, self::PART_BYTES);
        PlacedFile::remove($to);
        $in = @fopen($from, 'rb');
        if ($in === false) {
            throw new \RuntimeException(__(':path cannot be written at the target.', ['path' => $name]));
        }
        $made = [];
        try {
            for ($i = 0, $at = 0; $i === 0 || $at < $size; $i++) {
                $end = min($size, $at + $partBytes);
                $file = $whole ? $to : PlacedFile::part($to, $i);
                $this->piece($in, "$file.part", $at, $end, $name, $tick);
                $made[] = $file;
                $at = $end;
            }
        } finally {
            fclose($in);
        }
        $hash = hash_init('sha256');
        foreach ($made as $file) {
            hash_update_file($hash, "$file.part");
        }
        if (! hash_equals($sha, hash_final($hash))) {
            array_map(fn ($file) => @unlink("$file.part"), $made);
            throw new \RuntimeException(__(':path did not arrive whole at the target.', ['path' => $name]));
        }
        foreach ($made as $file) {
            if (! @rename("$file.part", $file)) {
                throw new \RuntimeException(__(':path cannot be written at the target.', ['path' => $name]));
            }
        }
    }

    /** Writes the bytes $from to $end of the source into one file. It goes on where an earlier try ended. */
    private function piece($in, string $file, int $from, int $end, string $name, ?callable $tick): void
    {
        $step = $this->pieceBytes();
        $out = @fopen($file, 'c+b');
        if ($out === false) {
            throw new \RuntimeException(__(':path cannot be written at the target.', ['path' => $name]));
        }
        try {
            clearstatcache(true, $file);
            $have = min((int) filesize($file), $end - $from);
            // The last piece of a stopped write may hold less than its size says. It is written again.
            $have = max(0, intdiv($have, $step) - 1) * $step;
            ftruncate($out, $have);
            fseek($out, $have);
            fseek($in, $from + $have);
            for ($at = $from + $have; $at < $end;) {
                $bytes = (string) stream_get_contents($in, min($step, $end - $at));
                if ($bytes === '' || @fwrite($out, $bytes) !== strlen($bytes)) {
                    throw new \RuntimeException(__('The second place took only a part of :path. The disk is full, or it was unplugged.', ['path' => $name]));
                }
                $at += strlen($bytes);
                $tick && $tick($at);
            }
            if (! @fflush($out) || (function_exists('fsync') && ! @fsync($out))) {
                throw new \RuntimeException(__('The second place took only a part of :path. The disk is full, or it was unplugged.', ['path' => $name]));
            }
        } finally {
            fclose($out);
        }
    }
}
