<?php

namespace App\Services\Flows\Practice;

use Illuminate\Support\Testing\Fakes\NotificationFake;

/** Lane GF2: the notification sender of a rehearsal. No notice is sent; each send is counted. */
final class HeldNotifications extends NotificationFake
{
    public int $held = 0;

    public function sendNow($notifiables, $notification, ?array $channels = null)
    {
        $this->held++;

        return parent::sendNow($notifiables, $notification, $channels);
    }
}
