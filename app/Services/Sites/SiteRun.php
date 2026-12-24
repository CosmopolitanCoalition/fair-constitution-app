<?php

namespace App\Services\Sites;

use Illuminate\Support\Carbon;

/**
 * W-1037: one worker at a time on one import or one move of a site.
 *
 * The lock is a lock on a file, held by the process itself. A worker that is killed, or a box that
 * loses its power, lets go of it at once. So "Go on" always works: it starts a new worker, and when
 * the first one still works, the new one ends and changes nothing.
 */
final class SiteRun
{
    /** Seconds with no new step after which the page offers "Go on". A queued run can wait for other work. */
    private const SILENT = ['running' => 300, 'queued' => 900];

    /**
     * Takes the lock. Null when another worker holds it. Give the answer to release().
     *
     * @return resource|null
     */
    public static function take(string $path)
    {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        $h = @fopen($path, 'cb');
        if ($h === false) {
            throw new \RuntimeException(__('The file could not be written. Look at the free space of the disk of this box.'));
        }
        if (! flock($h, LOCK_EX | LOCK_NB)) {
            fclose($h);

            return null;
        }

        return $h;
    }

    /** @param resource $lock */
    public static function release($lock): void
    {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    /** True when a run wrote no step for so long that it was probably stopped with the box. */
    public static function silent(string $state, ?string $updatedAt): bool
    {
        return isset(self::SILENT[$state]) && $updatedAt !== null && Carbon::parse($updatedAt)->lt(now()->subSeconds(self::SILENT[$state]));
    }
}
