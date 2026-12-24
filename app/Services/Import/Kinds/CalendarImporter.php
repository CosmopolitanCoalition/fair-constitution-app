<?php

namespace App\Services\Import\Kinds;

use App\Http\Controllers\Personal\Api\CalendarApiController;
use App\Models\User;
use App\Services\Dav\ICalendar;
use App\Services\Import\FileImporter;
use App\Services\Import\ImportContext;
use App\Services\Import\LocalSource;
use App\Services\Import\StoreCall;
use Carbon\CarbonImmutable;

/**
 * Lane import-tools (W-0665). Calendar events from iCalendar files (.ics, .ical). One file may hold
 * many events.
 *
 * The events of one UID (the main event and its changed repeats) are read together by the
 * iCalendar reader of the phone sync (App\Services\Dav\ICalendar), with the time zones they name.
 * So the node keeps the same fields as for an event a phone sends. An event with no UID gets one
 * made from its text. A task (VTODO) in the file is left for import:tasks.
 *
 * The event is saved through the calendar store (CalendarApiController::book) in the person's own
 * calendar, so its checks and its change-feed row apply. An imported event may overlap another.
 */
class CalendarImporter implements FileImporter
{
    public function kind(): string
    {
        return 'calendar';
    }

    public function endings(): array
    {
        return ['ics', 'ical', 'ifb', 'icalendar'];
    }

    public function maxBytes(): int
    {
        return 52428800;
    }

    public function read(User $user, string $root, string $rel, string $text, ImportContext $ctx): ?string
    {
        $events = Blocks::of($text, 'VEVENT');
        if ($events === []) {
            return Blocks::of($text, 'VTODO') !== [] ? null : __('the file holds no event.');
        }
        $zones = [];
        foreach (Blocks::of($text, 'VTIMEZONE') as $tz) {
            if (preg_match('/^TZID(?:;[^:\n]*)?:(.*)$/mi', $tz, $m)) {
                $zones[trim($m[1])] = $tz;
            }
        }
        // The parts of one event share its UID: the main event and the changed repeats.
        $groups = [];
        foreach ($events as $event) {
            $uid = self::uid($event);
            if ($uid === null) {
                $uid = 'import-'.substr(hash('sha256', $rel."\0".$event), 0, 40);
                $event = preg_replace('/^BEGIN:VEVENT[ \t]*\n/i', "BEGIN:VEVENT\nUID:".$uid."\n", $event, 1) ?? $event;
            }
            $groups[$uid][] = $event;
        }
        $zone = (string) ($user->timezone ?: 'UTC');
        foreach ($groups as $uid => $parts) {
            $body = implode('', $parts);
            $named = '';
            foreach ($zones as $tzid => $tz) {
                if (str_contains($body, 'TZID='.$tzid) || str_contains($body, 'TZID="'.$tzid.'"')) {
                    $named .= $tz;
                }
            }
            $one = "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//CGA//Import//EN\n".$named.$body."END:VCALENDAR\n";
            $label = __(':file event :id', ['file' => $rel, 'id' => mb_substr((string) $uid, 0, 60)]);
            $read = ICalendar::read($one, $zone);
            if (! $read['ok']) {
                $ctx->refuse($label.': '.$read['error']);

                continue;
            }
            $fields = $read['fields'];
            $ctx->item(LocalSource::key($rel, $one), $label, function () use ($user, $fields) {
                $data = $fields + ['force' => true];
                foreach (['starts_at', 'ends_at'] as $k) {
                    $data[$k] = CarbonImmutable::parse((string) $data[$k], 'UTC')->utc()->format('Y-m-d\TH:i:s\Z');
                }
                if (($data['attendees'] ?? []) === []) {
                    unset($data['attendees']);
                }
                $data = array_filter($data, fn ($v) => $v !== null);
                $answer = StoreCall::as($user, $data, fn ($r) => app(CalendarApiController::class)->book($r));
                if (is_string($answer)) {
                    return $answer;
                }
                $id = StoreCall::idOf($answer);

                return $id === null ? __('The event was not saved.') : ['id' => $id];
            });
        }

        return null;
    }

    /** The UID of one event text, or null. */
    public static function uid(string $block): ?string
    {
        if (! preg_match('/^UID(?:;[^:\n]*)?:(.*)$/mi', $block, $m)) {
            return null;
        }
        $uid = trim($m[1]);

        return $uid === '' ? null : $uid;
    }
}
