<?php

namespace App\Services\Dav;

use Carbon\CarbonImmutable;

/**
 * Lane dav-sync (W-0680): one event as iCalendar text, both ways.
 *
 * read() turns the text a phone app sent into the fields the node's calendar stores: title, start,
 * end, all day, place, notes, status and attendees as text. It checks the shape first: one
 * VCALENDAR, events only, one main VEVENT with a UID and a start, and a repeat rule of the known
 * form. A text that fails is refused. The node never acts on what the text says.
 *
 * render() writes an event back. When the app sent the text and nothing changed since, the text
 * goes back exactly as it came, so a repeat rule, a reminder or any field the node has no column
 * for comes back unchanged. When the app changed the event since, the node writes its own values
 * over the fields it stores and keeps every other line of the text.
 */
final class ICalendar
{
    /** The most bytes one event text may hold. */
    public const MAX_BYTES = 262144;

    /** The node's calendar columns and their sizes. */
    private const TITLE_MAX = 200;

    private const PLACE_MAX = 200;

    private const NOTES_MAX = 5000;

    private const ATTENDEES_MAX = 50;

    /** The parts a repeat rule may have (RFC 5545 section 3.3.10). */
    private const RRULE_PARTS = ['FREQ', 'UNTIL', 'COUNT', 'INTERVAL', 'BYSECOND', 'BYMINUTE', 'BYHOUR', 'BYDAY', 'BYMONTHDAY',
        'BYYEARDAY', 'BYWEEKNO', 'BYMONTH', 'BYSETPOS', 'WKST', 'RSCALE', 'SKIP'];

    private const FREQS = ['SECONDLY', 'MINUTELY', 'HOURLY', 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'];

    /** The title an event with no title gets. */
    public const NO_TITLE = '(no title)';

    /**
     * Reads one event text. $zone is the time zone of the person, used for a time with no zone.
     *
     * @return array{ok: bool, error: ?string, fields?: array<string, mixed>, uid?: string, repeats?: bool}
     */
    public static function read(string $text, string $zone): array
    {
        if (strlen($text) > self::MAX_BYTES) {
            return ['ok' => false, 'error' => __('The event is too large.')];
        }
        $parsed = DavText::parse($text);
        if (! $parsed['ok']) {
            return ['ok' => false, 'error' => $parsed['error']];
        }
        if (count($parsed['items']) !== 1 || $parsed['items'][0]['name'] !== 'VCALENDAR') {
            return ['ok' => false, 'error' => __('The text must hold one calendar.')];
        }
        $cal = $parsed['items'][0];
        $events = [];
        foreach ($cal['items'] as $item) {
            if ($item['type'] !== 'comp') {
                continue;
            }
            if ($item['name'] === 'VEVENT') {
                $events[] = $item;
            } elseif ($item['name'] !== 'VTIMEZONE') {
                return ['ok' => false, 'error' => __('This calendar keeps events only.')];
            }
        }
        $masters = array_values(array_filter($events, fn ($e) => DavText::first($e, 'RECURRENCE-ID') === null));
        if (count($masters) !== 1) {
            return ['ok' => false, 'error' => __('The text must hold one event.')];
        }
        $master = $masters[0];
        $uid = trim((string) (DavText::first($master, 'UID')['value'] ?? ''));
        if ($uid === '' || strlen($uid) > 255) {
            return ['ok' => false, 'error' => __('The event has no UID.')];
        }
        foreach ($events as $e) {
            if (trim((string) (DavText::first($e, 'UID')['value'] ?? '')) !== $uid) {
                return ['ok' => false, 'error' => __('Every part of the event must have the same UID.')];
            }
        }
        $repeats = false;
        foreach (DavText::props($master, 'RRULE') as $rule) {
            if (! self::validRule((string) $rule['value'])) {
                return ['ok' => false, 'error' => __('The repeat rule of the event cannot be read.')];
            }
            $repeats = true;
        }
        $fields = self::fieldsOf($master, $zone);
        if ($fields === null) {
            return ['ok' => false, 'error' => __('The event has no start time the box can read.')];
        }

        return ['ok' => true, 'error' => null, 'fields' => $fields, 'uid' => $uid, 'repeats' => $repeats];
    }

    /**
     * Writes one event of the node as text.
     *
     * @param  object  $event  a personal_events row
     * @param  string|null  $raw  the text a phone app sent last, if any
     * @param  bool  $current  true when the event did not change in the app since that text came
     */
    public static function render(object $event, ?string $raw, bool $current, string $uid): string
    {
        if ($raw !== null && $current) {
            return $raw;
        }
        $mine = self::columns($event);
        if ($raw !== null) {
            $parsed = DavText::parse($raw);
            if ($parsed['ok'] && count($parsed['items']) === 1 && $parsed['items'][0]['name'] === 'VCALENDAR') {
                return DavText::write(self::merge($parsed['items'][0], $mine, $event));
            }
        }
        $vevent = ['type' => 'comp', 'name' => 'VEVENT', 'items' => [
            DavText::prop('UID', $uid),
            DavText::prop('DTSTAMP', self::stamp($event->updated_at ?? null)),
        ]];
        $vevent = self::apply($vevent, $mine, null, null);
        $vevent['items'][] = DavText::prop('LAST-MODIFIED', self::stamp($event->updated_at ?? null));
        $cal = ['type' => 'comp', 'name' => 'VCALENDAR', 'items' => [
            DavText::prop('VERSION', '2.0'),
            DavText::prop('PRODID', '-//CGA//Node calendar//EN'),
            DavText::prop('CALSCALE', 'GREGORIAN'),
            $vevent,
        ]];

        return DavText::write($cal);
    }

    /**
     * The event's stored values in the shape read() gives, so the two can be compared.
     *
     * @return array<string, mixed>
     */
    public static function columns(object $event): array
    {
        return [
            'title' => (string) $event->title,
            'starts_at' => self::utc($event->starts_at),
            'ends_at' => self::utc($event->ends_at),
            'all_day' => (bool) $event->all_day,
            'location' => $event->location !== null && $event->location !== '' ? (string) $event->location : null,
            'notes' => $event->notes !== null && $event->notes !== '' ? (string) $event->notes : null,
            'status' => in_array((string) $event->status, ['confirmed', 'tentative', 'cancelled'], true) ? (string) $event->status : 'confirmed',
            'attendees' => self::attendeeTexts($event->attendees ?? null),
        ];
    }

    /** A hash of the stored values. It changes whenever the app changes the event. */
    public static function stampOf(object $event): string
    {
        return sha1(json_encode(self::columns($event) + ['calendar_id' => (string) $event->calendar_id]) ?: '');
    }

    /** The attendees column as a list of texts. A stored object shows its name, email or phone. */
    public static function attendeeTexts(mixed $stored): array
    {
        $list = is_string($stored) ? json_decode($stored, true) : $stored;
        if (! is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $a) {
            if (is_string($a) && trim($a) !== '') {
                $out[] = trim($a);
            } elseif (is_array($a)) {
                $name = trim((string) ($a['name'] ?? ''));
                $email = trim((string) ($a['email'] ?? ''));
                $phone = trim((string) ($a['phone'] ?? ''));
                $text = $email !== '' ? ($name !== '' ? $name.' <'.$email.'>' : $email) : ($name !== '' ? $name : $phone);
                if ($text !== '') {
                    $out[] = $text;
                }
            }
        }

        return array_slice($out, 0, self::ATTENDEES_MAX);
    }

    // ── Reading ──────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed>|null */
    private static function fieldsOf(array $vevent, string $zone): ?array
    {
        $start = DavText::first($vevent, 'DTSTART');
        if ($start === null) {
            return null;
        }
        [$startsAt, $allDay] = self::when($start, $zone);
        if ($startsAt === null) {
            return null;
        }
        $endsAt = null;
        $end = DavText::first($vevent, 'DTEND');
        if ($end !== null) {
            [$endsAt] = self::when($end, $zone);
        } elseif (($duration = DavText::first($vevent, 'DURATION')) !== null) {
            try {
                $endsAt = $startsAt->add(new \DateInterval(ltrim(strtoupper(trim((string) $duration['value'])), '+')));
            } catch (\Throwable) {
                $endsAt = null;
            }
        }
        if ($endsAt === null || $endsAt->lt($startsAt)) {
            $endsAt = $allDay ? $startsAt->addDay() : $startsAt;
        }
        // The node keeps an end after the start. An event of no length is kept as one minute.
        if (! $endsAt->gt($startsAt)) {
            $endsAt = $startsAt->addMinute();
        }
        $status = strtolower(trim((string) (DavText::first($vevent, 'STATUS')['value'] ?? '')));
        $title = trim(DavText::unescape((string) (DavText::first($vevent, 'SUMMARY')['value'] ?? '')));

        return [
            'title' => mb_substr($title !== '' ? $title : \App\Support\Words::of(self::NO_TITLE), 0, self::TITLE_MAX),
            'starts_at' => $startsAt->utc()->format('Y-m-d H:i:s'),
            'ends_at' => $endsAt->utc()->format('Y-m-d H:i:s'),
            'all_day' => $allDay,
            'location' => self::text($vevent, 'LOCATION', self::PLACE_MAX),
            'notes' => self::text($vevent, 'DESCRIPTION', self::NOTES_MAX),
            'status' => in_array($status, ['confirmed', 'tentative', 'cancelled'], true) ? $status : 'confirmed',
            'attendees' => self::attendeesOf($vevent),
        ];
    }

    private static function text(array $vevent, string $name, int $max): ?string
    {
        $prop = DavText::first($vevent, $name);
        if ($prop === null) {
            return null;
        }
        $v = trim(DavText::unescape((string) $prop['value']));

        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    /** @return list<string> */
    private static function attendeesOf(array $vevent): array
    {
        $out = [];
        foreach (DavText::props($vevent, 'ATTENDEE') as $a) {
            $name = trim((string) ($a['params']['CN'][0] ?? ''));
            $address = trim((string) $a['value']);
            $email = preg_match('/^mailto:(.+)$/i', $address, $m) ? trim($m[1]) : '';
            $text = $email !== '' ? ($name !== '' ? $name.' <'.$email.'>' : $email) : $name;
            if ($text !== '') {
                $out[] = mb_substr($text, 0, 200);
            }
        }

        return array_slice($out, 0, self::ATTENDEES_MAX);
    }

    /**
     * A DTSTART or DTEND value as a time, and whether it is a whole day.
     *
     * @return array{0: ?CarbonImmutable, 1: bool}
     */
    private static function when(array $prop, string $zone): array
    {
        $v = strtoupper(trim((string) $prop['value']));
        $isDate = strtoupper((string) ($prop['params']['VALUE'][0] ?? '')) === 'DATE' || preg_match('/^\d{8}$/', $v);
        try {
            if ($isDate) {
                if (! preg_match('/^\d{8}$/', $v)) {
                    return [null, false];
                }

                return [CarbonImmutable::createFromFormat('!Ymd', $v, 'UTC') ?: null, true];
            }
            if (preg_match('/^(\d{8}T\d{6})Z$/', $v, $m)) {
                return [CarbonImmutable::createFromFormat('Ymd\THis', $m[1], 'UTC') ?: null, false];
            }
            if (! preg_match('/^\d{8}T\d{6}$/', $v)) {
                return [null, false];
            }
            $tz = self::zone((string) ($prop['params']['TZID'][0] ?? '')) ?? (self::zone($zone) ?? 'UTC');

            return [CarbonImmutable::createFromFormat('Ymd\THis', $v, $tz) ?: null, false];
        } catch (\Throwable) {
            return [null, false];
        }
    }

    /** A time zone name PHP knows, or null. */
    private static function zone(string $name): ?string
    {
        $name = trim($name, " \"/");
        if ($name === '') {
            return null;
        }
        try {
            new \DateTimeZone($name);

            return $name;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function validRule(string $rule): bool
    {
        if (strlen($rule) > 500 || ! preg_match('/^[A-Za-z0-9=;,:+\-]+$/', $rule)) {
            return false;
        }
        $freq = false;
        foreach (explode(';', strtoupper($rule)) as $part) {
            $kv = explode('=', $part, 2);
            if (count($kv) !== 2 || ! in_array($kv[0], self::RRULE_PARTS, true) || $kv[1] === '') {
                return false;
            }
            if ($kv[0] === 'FREQ') {
                if (! in_array($kv[1], self::FREQS, true)) {
                    return false;
                }
                $freq = true;
            }
        }

        return $freq;
    }

    // ── Writing ──────────────────────────────────────────────────────────────────────────────

    /** Writes the node's values over the main event of a kept text. Fields that still match stay as they came. */
    private static function merge(array $cal, array $mine, object $event): array
    {
        $zone = 'UTC';
        foreach ($cal['items'] as $k => $item) {
            if ($item['type'] !== 'comp' || $item['name'] !== 'VEVENT' || DavText::first($item, 'RECURRENCE-ID') !== null) {
                continue;
            }
            $tzid = self::zone((string) (DavText::first($item, 'DTSTART')['params']['TZID'][0] ?? ''));
            $theirs = self::fieldsOf($item, $tzid ?? $zone);
            $item = self::apply($item, $mine, $theirs, $tzid);
            $item = DavText::replace($item, 'DTSTAMP', [DavText::prop('DTSTAMP', self::stamp($event->updated_at ?? null))]);
            $item = DavText::replace($item, 'LAST-MODIFIED', [DavText::prop('LAST-MODIFIED', self::stamp($event->updated_at ?? null))]);
            $cal['items'][$k] = $item;
            break;
        }

        return $cal;
    }

    /** Sets each stored field on one VEVENT, where it differs from what the VEVENT already says. */
    private static function apply(array $vevent, array $mine, ?array $theirs, ?string $tzid): array
    {
        $differs = fn (string $k) => $theirs === null || $theirs[$k] !== $mine[$k];
        if ($differs('title')) {
            $vevent = DavText::replace($vevent, 'SUMMARY', [DavText::prop('SUMMARY', DavText::escape($mine['title']))]);
        }
        if ($differs('starts_at') || $differs('ends_at') || $differs('all_day')) {
            $vevent = DavText::replace($vevent, 'DURATION', []);
            $vevent = DavText::replace($vevent, 'DTSTART', [self::timeProp('DTSTART', $mine['starts_at'], $mine['all_day'], $tzid)]);
            $vevent = DavText::replace($vevent, 'DTEND', [self::timeProp('DTEND', $mine['ends_at'], $mine['all_day'], $tzid)]);
        }
        if ($differs('location')) {
            $vevent = DavText::replace($vevent, 'LOCATION', $mine['location'] === null ? [] : [DavText::prop('LOCATION', DavText::escape($mine['location']))]);
        }
        if ($differs('notes')) {
            $vevent = DavText::replace($vevent, 'DESCRIPTION', $mine['notes'] === null ? [] : [DavText::prop('DESCRIPTION', DavText::escape($mine['notes']))]);
        }
        if ($differs('status')) {
            $vevent = DavText::replace($vevent, 'STATUS', [DavText::prop('STATUS', strtoupper($mine['status']))]);
        }
        if ($differs('attendees')) {
            $vevent = DavText::replace($vevent, 'ATTENDEE', array_map(fn ($a) => self::attendeeProp($a), $mine['attendees']));
        }

        return $vevent;
    }

    private static function timeProp(string $name, string $utc, bool $allDay, ?string $tzid): array
    {
        $t = CarbonImmutable::parse($utc, 'UTC');
        if ($allDay) {
            return DavText::prop($name, $t->format('Ymd'), ['VALUE' => ['DATE']]);
        }
        if ($tzid !== null && $tzid !== 'UTC') {
            return DavText::prop($name, $t->setTimezone($tzid)->format('Ymd\THis'), ['TZID' => [$tzid]]);
        }

        return DavText::prop($name, $t->format('Ymd\THis\Z'));
    }

    /** One attendee text as an ATTENDEE line. A text with no email address uses the address "invalid:nomail". */
    private static function attendeeProp(string $text): array
    {
        if (preg_match('/^(.*)<([^<>@\s]+@[^<>\s]+)>\s*$/', $text, $m)) {
            $name = trim($m[1]);

            return DavText::prop('ATTENDEE', 'mailto:'.trim($m[2]), $name !== '' ? ['CN' => [$name]] : []);
        }
        if (filter_var($text, FILTER_VALIDATE_EMAIL)) {
            return DavText::prop('ATTENDEE', 'mailto:'.$text);
        }

        return DavText::prop('ATTENDEE', 'invalid:nomail', ['CN' => [$text]]);
    }

    private static function stamp(mixed $at): string
    {
        try {
            return CarbonImmutable::parse($at ?? 'now', 'UTC')->utc()->format('Ymd\THis\Z');
        } catch (\Throwable) {
            return CarbonImmutable::now('UTC')->format('Ymd\THis\Z');
        }
    }

    /** A stored time as "Y-m-d H:i:s" in UTC. A value with no zone is read as UTC. */
    public static function utc(mixed $at): string
    {
        return CarbonImmutable::parse((string) $at, 'UTC')->utc()->format('Y-m-d H:i:s');
    }
}
