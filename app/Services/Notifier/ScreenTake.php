<?php

namespace App\Services\Notifier;

use App\Services\Display\ScreenGuard;

/**
 * Lane notifier (W-0736), joined by lane notifier-join: may a signal take the whole screen of this person?
 *
 * The rule has one owner: ScreenGuard::mayTakeScreen of the assistant modes lane (W-0733). This
 * class asks it directly. It adds only what the notifier knows: while the person dictates or is in
 * a live call the screen is not taken, so a P1 then shows as a banner.
 */
class ScreenTake
{
    public function __construct(private readonly NotifierBusy $busy) {}

    public function mayTakeScreen(string $userId, int $priority = 1): bool
    {
        if (! ScreenGuard::mayTakeScreen($priority)) {
            return false;
        }

        return $this->busy->busy($userId) === null;
    }
}
