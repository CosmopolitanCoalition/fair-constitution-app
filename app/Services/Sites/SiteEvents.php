<?php

namespace App\Services\Sites;

use App\Services\Organizations\OrgMemberLevels;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1048: the events of a node site.
 *
 * A site shows events from a calendar of its owner (a person, a household or an organization).
 * The calendar and its events are the rows the owner's calendar page already keeps
 * (personal_calendars, personal_events). The owner chooses the calendar in an events block, so no
 * calendar is public before the owner publishes a page that names it.
 *
 * An event can be for members only: every active member of the organization that owns the site,
 * or the members of one level (site_event_rules). Such an event is left out of the calendar block
 * and its own page answers "for members" for everyone else.
 *
 * Every read is bounded: the calendars of one owner, the next events of one calendar.
 */
class SiteEvents
{
    /** The most events one calendar block shows. */
    public const MAX = 20;

    /** The most calendars of one owner the editor lists. */
    public const MAX_CALENDARS = 50;

    /** The most events the editor lists. */
    public const MAX_EDITOR = 100;

    public const EVENT_PATH = 'events';

    /** True when this box has the calendar tables. Only a true answer is kept. */
    public static function ready(): bool
    {
        return self::kept('sites.events.ready', fn () => Schema::hasTable('personal_calendars') && Schema::hasTable('personal_events'));
    }

    /** True when this box has the table of events for members. Only a true answer is kept. */
    public static function rulesReady(): bool
    {
        return self::kept('sites.events.rules', fn () => Schema::hasTable('site_event_rules'));
    }

    /**
     * The calendars of one owner.
     *
     * @return list<array{id: string, name: string}>
     */
    public function calendars(string $ownerType, string $ownerId): array
    {
        $q = $this->ownerCalendars($ownerType, $ownerId);

        return $q === null ? [] : $q->orderBy('name')->limit(self::MAX_CALENDARS)->get(['id', 'name'])
            ->map(fn ($c) => ['id' => (string) $c->id, 'name' => (string) $c->name])->all();
    }

    /** Is this a calendar of this owner? */
    public function owns(string $ownerType, string $ownerId, string $calendarId): bool
    {
        $q = Str::isUuid($calendarId) ? $this->ownerCalendars($ownerType, $ownerId) : null;

        return $q !== null && $q->where('id', strtolower($calendarId))->exists();
    }

    /**
     * The next events of one calendar, soonest first. An event that ended and a cancelled event are left out.
     *
     * @return list<object>
     */
    public function upcoming(string $calendarId, int $count): array
    {
        if (! self::ready() || ! Str::isUuid($calendarId)) {
            return [];
        }

        return DB::table('personal_events')->where('calendar_id', $calendarId)->whereNull('deleted_at')
            ->where('status', '!=', 'cancelled')->where('ends_at', '>=', now()->utc()->format('Y-m-d H:i:s'))
            ->orderBy('starts_at')->orderBy('id')->limit(max(1, min(self::MAX_EDITOR, $count)))
            ->get(['id', 'calendar_id', 'title', 'starts_at', 'ends_at', 'all_day', 'location', 'notes'])->all();
    }

    /**
     * Who each of these events is for. An event with no rule is for everyone.
     *
     * @param  list<string>  $eventIds
     * @return array<string, string> event id => "members" or a level id
     */
    public function rules(array $eventIds): array
    {
        if ($eventIds === [] || ! self::rulesReady()) {
            return [];
        }

        return DB::table('site_event_rules')->whereIn('event_id', array_slice($eventIds, 0, self::MAX_EDITOR))
            ->pluck('members', 'event_id')->map(fn ($v) => (string) $v)->all();
    }

    /** May the visitor of this request read what is for these members? */
    public function mayRead(object $site, string $members, bool $preview): bool
    {
        if ($members === '' || $preview) {
            return true;
        }
        if ((string) $site->owner_type !== 'organization') {
            return true;
        }
        $viewer = request()->user();

        return $viewer !== null && app(OrgMemberLevels::class)->isMember((string) $viewer->getKey(), (string) $site->owner_id, $members === 'members' ? null : $members);
    }

    /** The owner says who one event is for: everyone (empty), the members, or the members of a level. */
    public function setRule(object $site, string $eventId, string $members): void
    {
        if (! self::rulesReady()) {
            throw new SiteRefused(__('This box is not ready for events for members yet.'));
        }
        $event = Str::isUuid($eventId) && self::ready() ? DB::table('personal_events')->where('id', strtolower($eventId))->whereNull('deleted_at')->first(['id', 'calendar_id']) : null;
        if ($event === null || ! $this->owns((string) $site->owner_type, (string) $site->owner_id, (string) $event->calendar_id)) {
            throw new SiteRefused(__('That event is not in a calendar of the owner of this site.'));
        }
        $members = trim($members);
        if ($members === '') {
            DB::table('site_event_rules')->where('event_id', $event->id)->delete();

            return;
        }
        if ((string) $site->owner_type !== 'organization') {
            throw new SiteRefused(__('Only the site of an organization has events for members.'));
        }
        if ($members !== 'members') {
            $members = strtolower($members);
            if (app(OrgMemberLevels::class)->levelName((string) $site->owner_id, $members) === null) {
                throw new SiteRefused(__('Choose a level of this organization.'));
            }
        }
        $now = now();
        $changed = DB::table('site_event_rules')->where('event_id', $event->id)->update(['site_id' => $site->id, 'members' => $members, 'updated_at' => $now]);
        if ($changed === 0) {
            DB::table('site_event_rules')->insert(['id' => (string) Str::uuid(), 'site_id' => $site->id, 'event_id' => $event->id, 'members' => $members, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    /**
     * What the editor lists: the next events of the owner's calendars, each with who it is for.
     *
     * @return list<array<string, mixed>>
     */
    public function editorList(object $site): array
    {
        $calendars = $this->calendars((string) $site->owner_type, (string) $site->owner_id);
        if ($calendars === []) {
            return [];
        }
        $names = array_column($calendars, 'name', 'id');
        $rows = DB::table('personal_events')->whereIn('calendar_id', array_keys($names))->whereNull('deleted_at')
            ->where('status', '!=', 'cancelled')->where('ends_at', '>=', now()->utc()->format('Y-m-d H:i:s'))
            ->orderBy('starts_at')->orderBy('id')->limit(self::MAX_EDITOR)->get(['id', 'calendar_id', 'title', 'starts_at', 'ends_at', 'all_day'])->all();
        $rules = $this->rules(array_map(fn ($r) => (string) $r->id, $rows));
        $zone = $this->zone($site);

        return array_map(fn ($r) => [
            'id' => (string) $r->id, 'title' => (string) $r->title, 'calendar' => (string) ($names[(string) $r->calendar_id] ?? ''),
            'when' => self::when($r, $zone), 'members' => $rules[(string) $r->id] ?? '',
        ], $rows);
    }

    /**
     * The calendars the published copy shows, each with the rules of the pages that show it.
     * A calendar on a page for everyone is open (an empty rule is in its list).
     *
     * @return array<string, list<string>> calendar id => the "for members" values of its pages
     */
    public function publishedCalendars(array $copy): array
    {
        $out = [];
        foreach ((array) ($copy['pages'] ?? []) as $page) {
            foreach ((array) ($page['blocks'] ?? []) as $b) {
                $id = is_array($b) && ($b['kind'] ?? '') === 'events' ? ($b['data']['calendar'] ?? null) : null;
                if (is_string($id) && Str::isUuid($id)) {
                    $out[$id][] = (string) ($page['members'] ?? '');
                }
            }
        }

        return $out;
    }

    /**
     * One event of a calendar the copy shows, with the rules a visitor must meet. Null when the
     * copy shows no calendar that holds it.
     *
     * @return array{event: object, rules: list<string>}|null
     */
    public function published(object $site, array $copy, string $eventId): ?array
    {
        if (! self::ready() || ! Str::isUuid($eventId)) {
            return null;
        }
        $calendars = $this->publishedCalendars($copy);
        $event = $calendars === [] ? null : DB::table('personal_events')->where('id', strtolower($eventId))->whereNull('deleted_at')
            ->where('status', '!=', 'cancelled')->first(['id', 'calendar_id', 'title', 'starts_at', 'ends_at', 'all_day', 'location', 'notes']);
        if ($event === null || ! isset($calendars[(string) $event->calendar_id])
            || ! $this->owns((string) $site->owner_type, (string) $site->owner_id, (string) $event->calendar_id)) {
            return null;
        }
        $rules = [];
        $pageRules = $calendars[(string) $event->calendar_id];
        if (! in_array('', $pageRules, true)) {
            $rules[] = $pageRules[0];
        }
        $own = $this->rules([(string) $event->id])[(string) $event->id] ?? '';
        if ($own !== '') {
            $rules[] = $own;
        }

        return ['event' => $event, 'rules' => $rules];
    }

    /** The time zone the dates of a site are written in: the owner's own for a person, else the zone of the box. */
    public function zone(object $site): string
    {
        $zone = '';
        if ((string) $site->owner_type === 'user' && Schema::hasTable('users')) {
            $zone = (string) (DB::table('users')->where('id', $site->owner_id)->value('timezone') ?? '');
        }
        if ($zone === '' || ! in_array($zone, timezone_identifiers_list(), true)) {
            $zone = (string) config('app.timezone', 'UTC');
        }

        return $zone;
    }

    /** The day and the hours of one event, in plain words. */
    public static function when(object $event, string $zone): string
    {
        $start = CarbonImmutable::parse((string) $event->starts_at, 'UTC')->setTimezone($zone);
        $end = CarbonImmutable::parse((string) $event->ends_at, 'UTC')->setTimezone($zone);
        if (! empty($event->all_day)) {
            // An all-day event ends at the start of the next day.
            $last = $end->greaterThan($start) ? $end->subSecond() : $end;

            return $start->isSameDay($last) ? $start->translatedFormat('D j M Y') : __(':from to :to', ['from' => $start->translatedFormat('D j M Y'), 'to' => $last->translatedFormat('D j M Y')]);
        }
        $abbr = $start->format('T');

        return $start->isSameDay($end)
            ? __(':from to :to', ['from' => $start->translatedFormat('D j M Y, H:i'), 'to' => $end->format('H:i')]).' '.$abbr
            : __(':from to :to', ['from' => $start->translatedFormat('D j M Y, H:i'), 'to' => $end->translatedFormat('D j M Y, H:i')]).' '.$abbr;
    }

    /** The calendars of one owner as a query, or null when this owner has none. */
    private function ownerCalendars(string $ownerType, string $ownerId): ?\Illuminate\Database\Query\Builder
    {
        if (! self::ready() || ! Str::isUuid($ownerId)) {
            return null;
        }
        $q = DB::table('personal_calendars');
        $household = self::kept('sites.events.household', fn () => Schema::hasColumn('personal_calendars', 'household_id'));
        $organization = self::kept('sites.events.organization', fn () => Schema::hasColumn('personal_calendars', 'organization_id'));
        if ($ownerType === 'user') {
            $q->where('user_id', $ownerId);
            if ($household) {
                $q->whereNull('household_id');
            }
            if ($organization) {
                $q->whereNull('organization_id');
            }

            return $q;
        }
        if ($ownerType === 'household' && $household) {
            return $q->where('household_id', $ownerId);
        }
        if ($ownerType === 'organization' && $organization) {
            return $q->where('organization_id', $ownerId);
        }

        return null;
    }

    /** A yes is kept for the life of the app instance; a no is read again. */
    private static function kept(string $key, callable $read): bool
    {
        $app = app();
        if ($app->bound($key)) {
            return true;
        }
        $ok = (bool) $read();
        if ($ok) {
            $app->instance($key, true);
        }

        return $ok;
    }
}
