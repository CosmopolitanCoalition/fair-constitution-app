<?php

namespace App\Services\Display;

/**
 * W-0733 - the one rule for a screen change that nobody asked for.
 *
 * A person changes their screen by voice, by a key or by touch. A setting the person made (the
 * idle return to the default mode) also counts as asked. Anything else that wants to change what a
 * screen shows, for example a notice, a routine or another service, asks here first. Only a
 * top-priority alert may take the screen. Every other unasked change is refused.
 *
 * Priority is read in the common forms: 1, "1", "p1", "top", "urgent" and "critical" are top
 * priority. Everything else, null included, is not.
 *
 * The notifier calls ScreenGuard::mayTakeScreen($priority) before it shows a notice in full screen.
 */
class ScreenGuard
{
    /** The words that mean top priority. */
    public const TOP = ['1', 'p1', 'top', 'urgent', 'critical'];

    /** True only for a top-priority alert. */
    public static function mayTakeScreen(int|string|null $priority): bool
    {
        if ($priority === null) {
            return false;
        }

        return in_array(strtolower(trim((string) $priority)), self::TOP, true);
    }
}
