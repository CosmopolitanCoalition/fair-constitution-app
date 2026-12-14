<?php

namespace App\Services\Notifier;

/**
 * Lane notifier (W-0736): may a signal take the whole screen of this person?
 *
 * The assistant modes lane owns the rule (W-0733, App\Services\Display\ScreenGuard). When that
 * class is on this node, its static mayTakeScreen($priority) answers for the priority. This local
 * check of the same name adds what only the notifier knows: the screen is not taken while the
 * person dictates or is in a live call, so a P1 then shows as a banner. Without the modes lane
 * only a P1 may take the screen.
 */
class ScreenTake
{
    /** The class of the modes lane that holds the rule. */
    public const GUARD = 'App\\Services\\Display\\ScreenGuard';

    public function __construct(private readonly NotifierBusy $busy) {}

    public function mayTakeScreen(string $userId, int $priority = 1): bool
    {
        if (class_exists(self::GUARD) && method_exists(self::GUARD, 'mayTakeScreen')) {
            try {
                if (! (bool) call_user_func([self::GUARD, 'mayTakeScreen'], $priority)) {
                    return false;
                }
            } catch (\Throwable) {
                // A rule of another shape: the local check below answers.
                if ($priority !== 1) {
                    return false;
                }
            }
        } elseif ($priority !== 1) {
            return false;
        }

        return $this->busy->busy($userId) === null;
    }
}
