<?php

namespace App\Services\Flows\Home;

use App\Services\Flows\FlowHolder;
use App\Services\Personal\CalendarBooking;

/**
 * Lane GF5-C: the services of the calendar-event flow (resources/flows/calendar-event.json).
 *
 *   calendar.add  books one event on the person's own calendar through CalendarBooking::book, the
 *                 one write path of the Calendar page (Api\CalendarApiController::book). A time
 *                 that overlaps another event is refused in the page's own words.
 *   calendar.day  (read) the spoken day summary (CalendarBooking::daySummary): today, or today
 *                 and tomorrow when the event is tomorrow.
 *
 * The person books on their own calendar, so the assistant's permission check does not apply:
 * the act button is the person's own click, as on the Calendar page.
 */
final class CalendarGuide
{
    public const DAYS = ['today', 'tomorrow'];

    /** The lengths a person picks, and their minutes. */
    public const LENGTHS = ['half-hour' => 30, 'one-hour' => 60, 'two-hours' => 120];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'calendar.add' => $this->add($holder, $payload),
            'calendar.day' => $this->day($holder, $payload),
        };
    }

    private function add(FlowHolder $holder, array $p): array
    {
        $uid = (string) $holder->userId();
        $title = mb_substr(trim((string) ($p['title'] ?? '')), 0, 200);
        if ($title === '') {
            return ['status' => 'refused', 'reason' => __('Type what the event is.')];
        }
        $day = in_array($p['day'] ?? null, self::DAYS, true) ? (string) $p['day'] : 'today';
        $time = RoutineGuide::clock((string) ($p['time'] ?? ''));
        if ($time === null) {
            return ['status' => 'refused', 'reason' => __('Type the time like 15:30 or 3:30 pm.')];
        }
        $booking = app(CalendarBooking::class);
        $start = $booking->startOf($uid, $day, $time);
        $end = $start->addMinutes(self::LENGTHS[(string) ($p['minutes'] ?? '')] ?? 60);
        $out = $booking->book($uid, ['title' => $title, 'starts_at' => $start->toIso8601String(), 'ends_at' => $end->toIso8601String(), 'status' => 'confirmed']);
        if ($out['status'] !== 'accepted') {
            return ['status' => 'refused', 'reason' => $out['reason']];
        }

        return ['status' => 'accepted', 'words' => __('Booked: :title on :date at :date_2.', ['title' => $title, 'date' => \App\Support\ReaderLanguage::date($start, 'D j M'), 'date_2' => $start->format('H:i')])];
    }

    private function day(FlowHolder $holder, array $p): array
    {
        $days = ($p['answers']['day']['value'] ?? null) === 'tomorrow' ? 2 : 1;

        return ['status' => 'read', 'words' => app(CalendarBooking::class)->daySummary((string) $holder->userId(), $days)];
    }
}
