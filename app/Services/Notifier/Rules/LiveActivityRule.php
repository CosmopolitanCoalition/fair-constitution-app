<?php

namespace App\Services\Notifier\Rules;

use App\Services\Notifier\NotifierBusy;
use App\Services\Notifier\NotifierCase;

/**
 * Lane notifier (W-0736), rule three: dictation or a live call on the display.
 *
 * While the person dictates or is in a live call, a P2 signal waits. The release pass checks again
 * after the busy_recheck_seconds setting and sends it when the dictation or the call has ended.
 * A P1 signal still goes.
 */
class LiveActivityRule implements NotifierRule
{
    public function __construct(private readonly NotifierBusy $busy) {}

    public function apply(NotifierCase $case): void
    {
        if ($case->priority !== 2) {
            $case->step('live_activity', $case->priority === 1 ? 'p1_goes' : 'not_checked');

            return;
        }
        $kind = $this->busy->busy($case->userId);
        if ($kind === null) {
            $case->step('live_activity', 'pass');

            return;
        }
        $case->hold(now()->addSeconds(max(5, (int) config('notifier.busy_recheck_seconds', 30))), $kind);
        $case->step('live_activity', 'held_during_'.$kind);
    }
}
