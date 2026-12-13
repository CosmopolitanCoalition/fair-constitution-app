<?php

namespace App\Services\Sharing;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0504 - the classes of a person's data, for the "Who sees what" page, and the two reads that
 * a class opens and that no single item has: what other people let this person see, and the
 * busy times of another person.
 *
 * This class decides nothing. App\Services\Sharing\Audience keeps the list of classes and answers
 * every "may this person see it" question. A class ring is one row of the same table as the ring
 * of one item.
 */
class AudienceClasses
{
    /** The most days of busy times one read gives, and the most events it reads. */
    private const MAX_DAYS = 31;

    private const MAX_EVENTS = 500;

    public function __construct(private readonly Audience $audience) {}

    /**
     * The classes of the person's own data, as the settings page shows them. A fixed class has no
     * choice. "shared" says whether a ring is set on the class now.
     *
     * @return list<array{class: string, id: string, fixed: bool, rings: list<string>, shared: bool}>
     */
    public function mine(string $userId): array
    {
        $out = [];
        foreach (Audience::CLASSES as $class => $def) {
            $id = Audience::classKey($userId, $class);
            $out[] = ['class' => $class, 'id' => $id, 'fixed' => $def['rings'] === [], 'rings' => $def['rings'],
                'shared' => $def['rings'] !== [] && $this->audience->rings('data_class', $id) !== []];
        }

        return $out;
    }

    /**
     * The people who opened a class of their data to this person, with the classes, by name.
     *
     * @return list<array{id: string, name: string, classes: list<string>}>
     */
    public function sharedWith(string $viewerId): array
    {
        $open = $this->audience->classesOpenTo($viewerId);
        if ($open === []) {
            return [];
        }
        $out = [];
        // The people are read by their keys. The users table is never scanned.
        foreach (DB::table('users')->whereIn('id', array_keys($open))->whereNull('deleted_at')->get(['id', 'name', 'display_name']) as $person) {
            $out[] = ['id' => (string) $person->id, 'name' => (string) (($person->display_name ?? null) ?: $person->name), 'classes' => $open[(string) $person->id]];
        }
        usort($out, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $out;
    }

    /**
     * The times one person is busy in the coming days, for a viewer the owner opened the
     * "free and busy" class to. Only the start and the end of each busy time are given. No title,
     * no place and no count of events is given: times that touch are joined into one.
     *
     * Null when the viewer may not see the busy times of this person.
     *
     * @return list<array{starts_at: string, ends_at: string}>|null
     */
    public function busy(?string $viewerId, string $ownerId, int $days = 7): ?array
    {
        if (! Str::isUuid($ownerId) || ! $this->audience->mayClass($viewerId, $ownerId, 'free_busy')) {
            return null;
        }
        if (! Schema::hasTable('personal_events') || ! Schema::hasTable('personal_calendars')) {
            return [];
        }
        $from = CarbonImmutable::now('UTC');
        $to = $from->addDays(max(1, min(self::MAX_DAYS, $days)));
        // The owner's own events on the calendars that count as busy. One read by the owner id, inside the window.
        $rows = DB::table('personal_events as e')->join('personal_calendars as c', 'c.id', '=', 'e.calendar_id')
            ->where('e.user_id', $ownerId)->whereNull('e.deleted_at')->where('e.status', '!=', 'cancelled')->where('c.counts_as_busy', true)
            ->where('e.ends_at', '>', $from->format('Y-m-d H:i:s'))->where('e.starts_at', '<', $to->format('Y-m-d H:i:s'))
            ->orderBy('e.starts_at')->limit(self::MAX_EVENTS)->get(['e.starts_at', 'e.ends_at']);
        $out = [];
        foreach ($rows as $row) {
            $start = CarbonImmutable::parse((string) $row->starts_at, 'UTC');
            $end = CarbonImmutable::parse((string) $row->ends_at, 'UTC');
            // The window cuts a time that starts before it or ends after it.
            $start = $start->lt($from) ? $from : $start;
            $end = $end->gt($to) ? $to : $end;
            $last = count($out) - 1;
            if ($last >= 0 && $start->lte($out[$last][1])) {
                $out[$last][1] = $end->gt($out[$last][1]) ? $end : $out[$last][1];
            } else {
                $out[] = [$start, $end];
            }
        }

        return array_map(fn ($span) => ['starts_at' => $span[0]->toIso8601String(), 'ends_at' => $span[1]->toIso8601String()], $out);
    }
}
