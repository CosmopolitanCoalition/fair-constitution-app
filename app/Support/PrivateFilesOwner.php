<?php

namespace App\Support;

/**
 * The folders of people and organizations under storage/app/private belong to the account of the
 * website. The queue workers and the scheduler run as root, so a folder that one of them makes first
 * belongs to root, and the website then cannot put a file in it (seen on Defiant, 2026-12-24: no new
 * organization could keep a file). The scheduler runs as root and gives such folders back.
 *
 * Bounded: only folders, three levels deep, at most MOST folders per run. Links are not followed.
 */
final class PrivateFilesOwner
{
    public const DEEP = 3;

    public const MOST = 5000;

    /** Gives back each folder with another owner than the top folder. Returns how many were changed. */
    public static function giveBack(?string $top = null): int
    {
        $top ??= storage_path('app/private');
        if (! is_dir($top) || ! function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return 0;
        }
        $user = (int) fileowner($top);
        $group = (int) filegroup($top);
        // The top folder itself belongs to root on a box where the app also runs as root: nothing to give back.
        if ($user === 0) {
            return 0;
        }
        $changed = 0;
        $seen = 0;
        $level = [$top];
        for ($deep = 0; $deep < self::DEEP && $level !== []; $deep++) {
            $next = [];
            foreach ($level as $dir) {
                foreach (@scandir($dir) ?: [] as $name) {
                    $path = $dir.DIRECTORY_SEPARATOR.$name;
                    if ($name === '.' || $name === '..' || is_link($path) || ! is_dir($path)) {
                        continue;
                    }
                    if (++$seen > self::MOST) {
                        return $changed;
                    }
                    if ((int) @fileowner($path) !== $user && @chown($path, $user) && @chgrp($path, $group)) {
                        $changed++;
                    }
                    $next[] = $path;
                }
            }
            $level = $next;
        }

        return $changed;
    }
}
