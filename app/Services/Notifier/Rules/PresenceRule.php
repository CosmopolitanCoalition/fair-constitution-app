<?php

namespace App\Services\Notifier\Rules;

use App\Services\Notifier\NotifierCase;

/**
 * Lane notifier (W-0736), rule two: presence.
 *
 * When nobody of the audience is at home, a P1 or P2 signal also goes to the person's phones by
 * web push. When it is not known who is at home, everybody counts as away from the display: the
 * signal goes to the phone and it still shows on the display. When every person of the audience is
 * known to be away, nobody hears the room speak, so the spoken channel is left out.
 */
class PresenceRule implements NotifierRule
{
    public function apply(NotifierCase $case): void
    {
        if ($case->priority === 3) {
            $case->step('presence', 'not_checked');

            return;
        }
        if ($case->audienceHome === 'home') {
            $case->step('presence', 'someone_home');

            return;
        }
        $case->addChannel('push');
        if ($case->audienceHome === 'away') {
            $case->removeChannel('speech');
            $case->step('presence', 'nobody_home_phone');

            return;
        }
        $case->step('presence', 'not_known_phone_and_screen');
    }
}
