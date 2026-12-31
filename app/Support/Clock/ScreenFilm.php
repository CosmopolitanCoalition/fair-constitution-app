<?php

namespace App\Support\Clock;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Does the screen of this box play a film now? The page of the screen says it with each look at the
 * overlay (every few seconds). The clock then waits with a run that would take the film its
 * processor time, for half an hour at the most (ClockWorkCommand). The note ends by itself shortly after the last look.
 */
final class ScreenFilm
{
    private const KEY = 'screen:film';

    public static function mark(): void
    {
        try {
            Cache::put(self::KEY, 1, 60);
        } catch (Throwable) {
            // With no note the clock runs as always.
        }
    }

    public static function plays(): bool
    {
        try {
            return (bool) Cache::get(self::KEY);
        } catch (Throwable) {
            return false;
        }
    }
}
