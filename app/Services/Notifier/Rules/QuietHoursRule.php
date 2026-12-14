<?php

namespace App\Services\Notifier\Rules;

use App\Services\Notifications\NotificationSettings;
use App\Services\Notifier\NotifierCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane notifier (W-0736), rule one: quiet hours.
 *
 * The person's quiet hours (NotificationSettings) and the quiet hours of the room the signal names
 * (home_rooms) hold a P2 signal until the quiet time ends. A P1 signal still goes. A P3 signal
 * waits for the digest in any case.
 */
class QuietHoursRule implements NotifierRule
{
    public function __construct(private readonly NotificationSettings $settings) {}

    public function apply(NotifierCase $case): void
    {
        if ($case->priority !== 2) {
            $case->step('quiet_hours', $case->priority === 1 ? 'p1_goes' : 'not_checked');

            return;
        }
        $held = false;
        $s = $this->settings->of($case->userId);
        if ($s['quiet_on']) {
            $zone = (string) (DB::table('users')->where('id', $case->userId)->value('timezone') ?: 'UTC');
            $end = NotificationSettings::quietEnd(now(), $s['quiet_from'], $s['quiet_until'], $zone);
            if ($end !== null) {
                $case->hold($end, 'quiet_hours');
                $case->step('quiet_hours', 'held_until '.$end->toIso8601String());
                $held = true;
            }
        }
        if ($case->roomId !== null && Schema::hasTable('home_rooms')) {
            $room = DB::table('home_rooms')->where('id', $case->roomId)->whereNull('deleted_at')->first(['quiet_from', 'quiet_to', 'timezone']);
            $end = $room && $room->quiet_from && $room->quiet_to
                ? NotificationSettings::quietEnd(now(), (string) $room->quiet_from, (string) $room->quiet_to, (string) ($room->timezone ?: 'UTC')) : null;
            if ($end !== null) {
                $case->hold($end, 'room_quiet_hours');
                $case->step('room_quiet_hours', 'held_until '.$end->toIso8601String());
                $held = true;
            }
        }
        if (! $held) {
            $case->step('quiet_hours', 'pass');
        }
    }
}
