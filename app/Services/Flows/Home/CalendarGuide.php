<?php

namespace App\Services\Flows\Home;

use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantTools;
use App\Services\Flows\FlowHolder;

/**
 * Lane GF5-C: the services of the calendar-event flow (resources/flows/calendar-event.json).
 *
 *   calendar.add  books one event on the person's own calendar through the assistant's scheduling
 *                 tool (AssistantTools 'schedule'), after the assistant permission check
 *                 (AssistantAccess::call) answers yes, the path a spoken "book lunch on Friday at
 *                 noon" takes. The act button is the person's approval.
 *   calendar.day  (read) the spoken day summary: the assistant's agenda tool for today, or for
 *                 today and tomorrow when the event is tomorrow.
 *
 * A refusal of the permission check is answered in its own words (the tool is switched off, the
 * household does not allow it). Nothing here writes a row of its own.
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
        $day = in_array($p['day'] ?? null, self::DAYS, true) ? (string) $p['day'] : 'today';
        $time = RoutineGuide::clock((string) ($p['time'] ?? ''));
        if ($time === null) {
            return ['status' => 'refused', 'reason' => 'Type the time like 15:30 or 3:30 pm.'];
        }
        $args = ['title' => trim((string) ($p['title'] ?? '')), 'starts_at' => $day.' '.$time,
            'minutes' => self::LENGTHS[(string) ($p['minutes'] ?? '')] ?? 60];
        $tools = app(AssistantTools::class);
        if (($missing = $tools->missing($uid, 'schedule', $args)) !== null) {
            return ['status' => 'refused', 'reason' => $missing];
        }
        $call = app(AssistantAccess::class)->call($uid, 'schedule', 'flow');
        if (($call['permit'] ?? null) === null) {
            return ['status' => 'refused', 'reason' => (string) ($call['text'] ?? 'The assistant may not book events for you.')];
        }
        $out = $tools->run($call['permit'], $args);

        return ['status' => 'accepted', 'words' => (string) ($out['text'] ?? '')];
    }

    private function day(FlowHolder $holder, array $p): array
    {
        $uid = (string) $holder->userId();
        $call = app(AssistantAccess::class)->call($uid, 'agenda', 'flow');
        if (($call['permit'] ?? null) === null) {
            return ['status' => 'read', 'words' => (string) ($call['text'] ?? '')];
        }
        $days = ($p['answers']['day']['value'] ?? null) === 'tomorrow' ? 2 : 1;
        $out = app(AssistantTools::class)->run($call['permit'], ['days' => $days]);

        return ['status' => 'read', 'words' => (string) ($out['text'] ?? '')];
    }
}
