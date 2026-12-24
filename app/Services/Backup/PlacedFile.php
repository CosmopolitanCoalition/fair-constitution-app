<?php

namespace App\Services\Backup;

/**
 * One file of a backup at a place that may not hold it in one piece (W-0511, W-0513).
 *
 * A drive formatted as FAT32 takes no file of 4 GB or more. A larger file is stored there as
 * "<name>.p0001", "<name>.p0002" and so on. exFAT and the Linux formats take a file of any size
 * a backup has, so there the file is whole. A reader gets the same bytes in both cases.
 */
final class PlacedFile
{
    /** @return list<string> the file itself, or its parts in order. Empty: it is not there. */
    public static function parts(string $path): array
    {
        if (is_file($path)) {
            return [$path];
        }
        $out = [];
        while (is_file($next = self::part($path, count($out)))) {
            $out[] = $next;
        }

        return $out;
    }

    public static function part(string $path, int $index): string
    {
        return $path.sprintf('.p%04d', $index + 1);
    }

    public static function size(string $path): int
    {
        return (int) array_sum(array_map('filesize', self::parts($path)));
    }

    public static function sha256(string $path): string
    {
        $hash = hash_init('sha256');
        foreach (self::parts($path) as $file) {
            hash_update_file($hash, $file);
        }

        return hash_final($hash);
    }

    public static function remove(string $path): void
    {
        foreach (self::parts($path) as $file) {
            @unlink($file);
        }
    }

    /**
     * A reader of any part of the file.
     *
     * @return \Closure(int, int): string  offset, length
     */
    public static function reader(string $path): \Closure
    {
        $parts = [];
        foreach (self::parts($path) as $file) {
            $parts[] = [@fopen($file, 'rb'), (int) filesize($file)];
        }

        return function (int $offset, int $length) use ($parts): string {
            $out = '';
            foreach ($parts as [$h, $size]) {
                if ($length <= 0) {
                    break;
                }
                if ($offset >= $size) {
                    $offset -= $size;

                    continue;
                }
                fseek($h, $offset);
                $piece = (string) stream_get_contents($h, min($length, $size - $offset));
                $out .= $piece;
                $length -= strlen($piece);
                $offset = 0;
            }

            return $out;
        };
    }
}
