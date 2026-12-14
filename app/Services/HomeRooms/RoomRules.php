<?php

namespace App\Services\HomeRooms;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * The rules a household sets for one room (room-behaviour lane, W-0560).
 *
 *   quiet hours    from one time to another in the room's time zone. The assistant does not take
 *                  a turn in the room then. A window that passes midnight (22:00 to 07:00) works.
 *   no listening   the assistant never takes a turn in the room.
 *   no camera      a screen in the room does not turn its camera on.
 *
 * A rule never unlocks anything. It only keeps the assistant quiet or a camera off.
 */
class RoomRules
{
    /** True when the text is a time of day as HH:MM, 00:00 to 23:59. */
    public static function validTime(?string $time): bool
    {
        return is_string($time) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) === 1;
    }

    /** True when the room is inside its quiet hours at the given moment. */
    public static function quietNow(object $room, ?CarbonInterface $at = null): bool
    {
        $from = $room->quiet_from ?? null;
        $to = $room->quiet_to ?? null;
        if (! self::validTime($from) || ! self::validTime($to) || $from === $to) {
            return false;
        }
        $zone = in_array((string) ($room->timezone ?? ''), \DateTimeZone::listIdentifiers(), true) ? (string) $room->timezone : 'UTC';
        $now = Carbon::instance($at ?? now())->setTimezone($zone)->format('H:i');

        // A window inside one day: from <= now < to. A window over midnight: now >= from or now < to.
        return $from < $to ? ($now >= $from && $now < $to) : ($now >= $from || $now < $to);
    }

    /**
     * Why the assistant does not listen in the room now, or null when it may.
     *
     * @return 'no-listening'|'quiet-hours'|null
     */
    public static function refusal(object $room, ?CarbonInterface $at = null): ?string
    {
        if ((bool) ($room->no_listening ?? false)) {
            return 'no-listening';
        }

        return self::quietNow($room, $at) ? 'quiet-hours' : null;
    }

    public static function cameraAllowed(object $room): bool
    {
        return ! (bool) ($room->no_camera ?? false);
    }
}
