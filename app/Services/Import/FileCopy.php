<?php

namespace App\Services\Import;

/**
 * Lane import-tools (W-0665). Copies one file from an import source into the person's media
 * folder. The source is only read: it is never moved, changed or removed.
 *
 * Before a copy the free space of the target disk is checked. The copy must leave free at least
 * a share of the disk (import_tools.keep_free_percent) and at least a floor
 * (import_tools.keep_free_min_mb), so an import never fills the disk of the box.
 *
 * The copy is written under a passing name and moved into place when it is whole.
 */
final class FileCopy
{
    /** The bytes the copies must leave free on the disk of $folder. */
    public static function keepFree(string $folder): int
    {
        $total = @disk_total_space($folder);
        $share = $total !== false ? (int) ($total * max(0.0, min(50.0, (float) config('import_tools.keep_free_percent', 5))) / 100) : 0;

        return max($share, max(0, (int) config('import_tools.keep_free_min_mb', 256)) * 1048576);
    }

    /** True when $bytes more fit on the disk of $folder and leave the free space the setting asks. */
    public static function fits(string $folder, int $bytes): bool
    {
        $free = @disk_free_space($folder);
        if ($free === false) {
            // The free space cannot be read on this box. The copy is refused rather than risk a full disk.
            return false;
        }

        return $free - $bytes >= self::keepFree($folder);
    }

    /**
     * Copies $source to $target. A target that already holds a file of the same size and content
     * is kept. Returns null when done, or one plain sentence.
     */
    public static function copy(string $source, string $target): ?string
    {
        $size = @filesize($source);
        if ($size === false) {
            return 'The file cannot be read.';
        }
        if (is_file($target) && @filesize($target) === $size && @hash_file('sha256', $target) === @hash_file('sha256', $source)) {
            return null;
        }
        if (! self::fits(dirname($target), $size)) {
            return 'There is not enough free space on the disk for this file.';
        }
        $part = $target.'.part';
        $in = @fopen($source, 'rb');
        $out = $in !== false ? @fopen($part, 'wb') : false;
        if ($in === false || $out === false) {
            if ($in !== false) {
                fclose($in);
            }

            return 'The file could not be copied.';
        }
        $ok = stream_copy_to_stream($in, $out) !== false;
        fclose($in);
        $ok = fclose($out) && $ok;
        if (! $ok || @filesize($part) !== $size) {
            @unlink($part);

            return 'The file could not be copied whole.';
        }
        @unlink($target);
        if (! @rename($part, $target)) {
            @unlink($part);

            return 'The copy could not be moved into place.';
        }

        return null;
    }
}
