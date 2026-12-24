<?php

namespace App\Services\Personal;

use App\Services\Household\Households;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A person books an event on a calendar of their own, or on a household calendar they may write
 * to. The one write path of the Calendar page (Api\CalendarApiController::book) and of the
 * calendar-event guided flow (Flows\Home\CalendarGuide). A time that overlaps another event of a
 * calendar that counts as busy is refused unless the person forces it.
 */
final class CalendarBooking
{
    public const OVERLAP = 'That time overlaps another event.';

    public const NO_CALENDAR = 'Calendar not found.';

    /**
     * Books one event. $d: title, starts_at, ends_at, and optionally all_day, location, notes,
     * status, attendees, calendar_id, force (checked by the caller's rules).
     *
     * @param  array<string, mixed>  $d
     * @return array{status: 'accepted', id: string}|array{status: 'refused', code: int, reason: string}
     */
    public function book(string $userId, array $d): array
    {
        $cal = $this->calendarFor($userId, isset($d['calendar_id']) ? (string) $d['calendar_id'] : null);
        if ($cal === null) {
            return ['status' => 'refused', 'code' => 404, 'reason' => __(self::NO_CALENDAR)];
        }
        if (! ($d['force'] ?? false) && $this->conflicts($userId, (string) $d['starts_at'], (string) $d['ends_at'])) {
            return ['status' => 'refused', 'code' => 409, 'reason' => __(self::OVERLAP)];
        }
        $id = (string) Str::uuid();
        DB::table('personal_events')->insert($this->row($d) + [
            'id' => $id, 'user_id' => $userId, 'calendar_id' => $cal->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Tell the person's other screens that an event was added (ids only, W-0590).
        app(ChangeFeed::class)->record($userId, 'event', $id, 'added');

        return ['status' => 'accepted', 'id' => $id];
    }

    /**
     * The start of an event at a clock time ("H:i") on a day the person names (today, tomorrow),
     * in the person's own time zone.
     */
    public function startOf(string $userId, string $day, string $clock): CarbonImmutable
    {
        $tz = (string) (DB::table('users')->where('id', $userId)->value('timezone') ?: 'UTC');

        return CarbonImmutable::parse($day.' '.$clock, $tz);
    }

    /**
     * The person's events from the start of today for $days days, as one spoken line each: their
     * own events and the events of calendars and single events opened to them (the same rows the
     * Calendar page lists).
     */
    public function daySummary(string $userId, int $days): string
    {
        $tz = (string) (DB::table('users')->where('id', $userId)->value('timezone') ?: 'UTC');
        $from = CarbonImmutable::now($tz)->startOfDay();
        $audience = app(\App\Services\Sharing\Audience::class);
        $shared = $audience->readable($userId, 'calendar');
        $single = $audience->readable($userId, 'event');
        $rows = DB::table('personal_events')->where(fn ($w) => $w->where('user_id', $userId)->orWhereIn('calendar_id', $shared)->orWhereIn('id', $single))
            ->whereNull('deleted_at')->where('status', '!=', 'cancelled')
            ->where('starts_at', '>=', $from->utc()->format('Y-m-d H:i:s'))->where('starts_at', '<', $from->addDays(max(1, $days))->utc()->format('Y-m-d H:i:s'))
            ->orderBy('starts_at')->limit(25)->get(['title', 'starts_at', 'location']);
        if ($rows->isEmpty()) {
            return $days === 1 ? __('Nothing is on your calendar today.') : __('Nothing is on your calendar today or tomorrow.');
        }

        return __("Your calendar:\n:list", ['list' => $rows->map(fn ($e) => '- '.CarbonImmutable::parse((string) $e->starts_at, 'UTC')->setTimezone($tz)->locale(app()->getLocale())->translatedFormat('D j M H:i').'  '.$e->title
            .($e->location ? " ({$e->location})" : ''))->implode("\n")]);
    }

    /** The named calendar the person may write to (null when it is not theirs), or their own native calendar, made when missing. */
    public function calendarFor(string $userId, ?string $id): ?object
    {
        if ($id !== null && $id !== '') {
            $shared = app(Households::class)->shared($userId, 'personal_calendars', true);

            return DB::table('personal_calendars')->where('id', $id)->where(fn ($w) => $w->where('user_id', $userId)->orWhereIn('id', $shared))->first();
        }

        return DB::table('personal_calendars')->where('user_id', $userId)->whereNull('household_id')->where('source', 'native')->first()
            ?? $this->makeCalendar($userId, 'Calendar', 'native');
    }

    public function makeCalendar(string $userId, string $name, string $source): object
    {
        $id = (string) Str::uuid();
        DB::table('personal_calendars')->insert(['id' => $id, 'user_id' => $userId, 'name' => $name, 'source' => $source, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('personal_calendars')->find($id);
    }

    /** The stored columns of an event (UTC, no zone suffix, so every database compares times the same way). */
    public function row(array $d): array
    {
        $row = array_intersect_key($d, array_flip(['title', 'starts_at', 'ends_at', 'all_day', 'location', 'notes', 'status']));
        foreach (['starts_at', 'ends_at'] as $k) {
            if (isset($row[$k])) {
                $row[$k] = CarbonImmutable::parse($row[$k])->utc()->format('Y-m-d H:i:s');
            }
        }
        if (array_key_exists('attendees', $d)) {
            $row['attendees'] = json_encode($d['attendees']);
        }

        return $row;
    }

    /** @return list<array{0: CarbonImmutable, 1: CarbonImmutable, 2: string}> the person's busy events between two times */
    public function busy(string $userId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return DB::table('personal_events as e')->join('personal_calendars as c', 'c.id', '=', 'e.calendar_id')
            ->where('e.user_id', $userId)->whereNull('e.deleted_at')->where('e.status', '!=', 'cancelled')->where('c.counts_as_busy', true)
            ->where('e.ends_at', '>', $from)->where('e.starts_at', '<', $to)->get(['e.starts_at', 'e.ends_at', 'e.id'])
            ->map(fn ($e) => [CarbonImmutable::parse($e->starts_at), CarbonImmutable::parse($e->ends_at), $e->id])->all();
    }

    public function overlaps(array $busy, CarbonImmutable $a, CarbonImmutable $b, ?string $ignore = null): bool
    {
        foreach ($busy as [$s, $e, $id]) {
            if ($id !== $ignore && $s->lt($b) && $e->gt($a)) {
                return true;
            }
        }

        return false;
    }

    public function conflicts(string $userId, string $starts, string $ends, ?string $ignore = null): bool
    {
        $a = CarbonImmutable::parse($starts);
        $b = CarbonImmutable::parse($ends);

        return $this->overlaps($this->busy($userId, $a, $b), $a, $b, $ignore);
    }
}
