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

    /** The most numbered names tried for one file before the copy is refused. */
    public const NAME_TRIES = 500;

    /**
     * The place a copy of $source takes at $target. A file of another content that already has the
     * name is never written over: the copy takes the next free numbered name, "name (2).ext",
     * "name (3).ext" and on. A place that already holds the same content is returned, so a copy
     * that runs again keeps the one file. Null when no name is free within the bound.
     */
    public static function freeTarget(string $source, string $target): ?string
    {
        $size = @filesize($source);
        $sum = null;
        $dir = dirname($target);
        $ext = pathinfo($target, PATHINFO_EXTENSION);
        $stem = $ext === '' ? basename($target) : substr(basename($target), 0, -strlen($ext) - 1);
        for ($n = 1; $n <= self::NAME_TRIES; $n++) {
            $try = $n === 1 ? $target : $dir.DIRECTORY_SEPARATOR.$stem.' ('.$n.')'.($ext === '' ? '' : '.'.$ext);
            if (! file_exists($try) && ! is_link($try)) {
                return $try;
            }
            if (is_file($try) && $size !== false && @filesize($try) === $size) {
                $sum ??= @hash_file('sha256', $source);
                if ($sum !== false && @hash_file('sha256', $try) === $sum) {
                    return $try;
                }
            }
        }

        return null;
    }

    /**
     * Copies $source to $target. A target that already holds a file of the same size and content
     * is kept. Returns null when done, or one plain sentence.
     */
    public static function copy(string $source, string $target): ?string
    {
        $size = @filesize($source);
        if ($size === false) {
            return __('The file cannot be read.');
        }
        if (is_file($target) && @filesize($target) === $size && @hash_file('sha256', $target) === @hash_file('sha256', $source)) {
            return null;
        }
        if (! self::fits(dirname($target), $size)) {
            return __('There is not enough free space on the disk for this file.');
        }
        $part = $target.'.part';
        $in = @fopen($source, 'rb');
        $out = $in !== false ? @fopen($part, 'wb') : false;
        if ($in === false || $out === false) {
            if ($in !== false) {
                fclose($in);
            }

            return __('The file could not be copied.');
        }
        $ok = stream_copy_to_stream($in, $out) !== false;
        fclose($in);
        $ok = fclose($out) && $ok;
        if (! $ok || @filesize($part) !== $size) {
            @unlink($part);

            return __('The file could not be copied whole.');
        }
        @unlink($target);
        if (! @rename($part, $target)) {
            @unlink($part);

            return __('The copy could not be moved into place.');
        }

        return null;
    }
}
