<?php

namespace App\Services\Dav;

use App\Models\User;
use App\Services\Household\Households;
use App\Services\Sharing\Audience;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane dav-sync (W-0680): what one person reaches over calendar and contact sync, and how the
 * items of one collection are read.
 *
 * Calendars: the person's own calendars, the calendars of their households, the calendars of
 * their organizations, and the calendars other people opened to them. The person may write to
 * their own calendars and to the household calendars where their role is not guest, the same
 * rule the calendar API uses. Every other calendar is read-only here.
 *
 * Contacts: two address books. "own" holds the person's contact cards and may be written.
 * "shared" holds the cards other people opened to the person and is read-only. Who sees a card
 * is decided by Sharing\Audience, the one class that answers that question.
 *
 * Every read is bounded: one calendar or one person's cards by an index, at most PAGE rows a page.
 */
final class DavStore
{
    /** The most rows one listing returns. Sync reports page further with a sync token. */
    public const LIST_LIMIT = 1000;

    /** The most rows one page of a sync report holds. */
    public const PAGE = 500;

    /** The most items one multiget asks for. */
    public const MULTIGET_LIMIT = 500;

    /** The most calendars one person's home lists. */
    private const CALENDAR_LIMIT = 200;

    private const TOKEN_PREFIX = 'urn:cga:dav:sync:';

    public function __construct(private readonly Audience $audience, private readonly Households $households) {}

    // ── Collections ──────────────────────────────────────────────────────────────────────────

    /**
     * The calendars this person reaches, by id. A person with no calendar of their own gets one,
     * the same way the calendar API makes it on first use.
     *
     * @return array<string, array<string, mixed>>
     */
    public function calendars(User $user): array
    {
        $uid = (string) $user->getKey();
        $own = $this->ownCalendars($uid);
        if ($own->isEmpty()) {
            $id = (string) Str::uuid();
            DB::table('personal_calendars')->insert(['id' => $id, 'user_id' => $uid, 'name' => 'Calendar', 'source' => 'native', 'created_at' => now(), 'updated_at' => now()]);
            $own = $this->ownCalendars($uid);
        }
        $out = [];
        foreach ($own as $c) {
            $out[(string) $c->id] = $this->calendarRow($c, 'own', true);
        }
        $readable = array_values(array_diff($this->audience->readable($uid, 'calendar'), array_keys($out)));
        $writable = $this->has('household_members') && $this->has('personal_calendars', 'household_id')
            ? $this->households->shared($uid, 'personal_calendars', true) : [];
        if ($readable !== []) {
            $rows = DB::table('personal_calendars')->whereIn('id', array_slice($readable, 0, self::CALENDAR_LIMIT))->orderBy('name')->get();
            foreach ($rows as $c) {
                $kind = ($c->household_id ?? null) !== null ? 'household' : ((($c->organization_id ?? null) !== null) ? 'organization' : 'shared');
                $out[(string) $c->id] = $this->calendarRow($c, $kind, $kind === 'household' && in_array((string) $c->id, $writable, true));
            }
        }

        return $out;
    }

    /** One calendar this person reaches, or null. */
    public function calendar(User $user, string $id): ?array
    {
        if (! Str::isUuid($id)) {
            return null;
        }
        $all = $this->calendars($user);

        return $all[$id] ?? $all[strtolower($id)] ?? null;
    }

    /**
     * The person's two address books. A contacts app shows their names and sends no language of its own,
     * so the names are in the language the person picked in their account.
     *
     * @return array<string, array<string, mixed>>
     */
    public function books(User $user): array
    {
        $uid = (string) $user->getKey();
        $locale = (string) (($user->locale ?? null) ?: app()->getLocale());

        return [
            'own' => ['kind' => 'contact', 'id' => 'own', 'collection_id' => 'book:'.$uid, 'name' => __('Contacts', [], $locale), 'writable' => true, 'user_id' => $uid, 'owner' => 'own', 'color' => null],
            'shared' => ['kind' => 'contact', 'id' => 'shared', 'collection_id' => 'shared:'.$uid, 'name' => __('Shared with me', [], $locale), 'writable' => false, 'user_id' => $uid, 'owner' => 'shared', 'color' => null],
        ];
    }

    public function book(User $user, string $id): ?array
    {
        return $this->books($user)[$id] ?? null;
    }

    // ── Items ────────────────────────────────────────────────────────────────────────────────

    /** The query of every item of one collection, deleted ones included. */
    public function items(array $coll): Builder
    {
        if ($coll['kind'] === 'event') {
            return DB::table('personal_events')->where('calendar_id', $coll['id']);
        }
        if ($coll['id'] === 'own') {
            return DB::table('crm_contacts')->where('user_id', $coll['user_id']);
        }
        $ids = array_slice($this->audience->readable((string) $coll['user_id'], 'contact'), 0, self::LIST_LIMIT);

        return DB::table('crm_contacts')->whereIn('id', $ids === [] ? [(string) Str::uuid()] : $ids)->where('user_id', '!=', $coll['user_id']);
    }

    /**
     * The live items of one collection, newest change first, at most LIST_LIMIT. For a calendar a
     * time range narrows the list. An event that repeats is always in it, because its later
     * dates are not stored apart.
     */
    public function list(array $coll, ?array $range = null): Collection
    {
        $q = $this->items($coll)->whereNull('deleted_at');
        if ($coll['kind'] === 'event' && $range !== null && ($range[0] !== null || $range[1] !== null)) {
            [$from, $to] = $range;
            $q->where(function ($w) use ($from, $to, $coll) {
                $w->where(function ($x) use ($from, $to) {
                    if ($from !== null) {
                        $x->where('ends_at', '>', $from);
                    }
                    if ($to !== null) {
                        $x->where('starts_at', '<', $to);
                    }
                })->orWhereIn('id', fn ($s) => $s->select('item_id')->from('dav_objects')->where('collection_id', $coll['collection_id'])->where('repeats', true));
            });
        }

        return $q->orderByDesc('updated_at')->orderBy('id')->limit(self::LIST_LIMIT)->get();
    }

    /**
     * One live item of a collection by the file name an app uses for it, and its kept text row.
     *
     * @return array{0: ?object, 1: ?object} the item and its dav_objects row
     */
    public function find(array $coll, string $name): array
    {
        $dav = DB::table('dav_objects')->where('collection_id', $coll['collection_id'])->where('name', $name)->where('kind', $coll['kind'])->first();
        $id = $dav !== null ? (string) $dav->item_id
            : (preg_match('/^([0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})\.(ics|vcf)$/', $name, $m) ? strtolower($m[1]) : null);
        if ($id === null) {
            return [null, $dav];
        }
        $row = $this->items($coll)->where('id', $id)->whereNull('deleted_at')->first();
        if ($row === null) {
            return [null, $dav];
        }
        if ($dav === null) {
            $dav = $this->davFor($coll, [$id])[$id] ?? null;
        }

        return [$row, $dav];
    }

    /**
     * The kept text rows of some items of one collection, by item id.
     *
     * @param  list<string>  $ids
     * @return array<string, object>
     */
    public function davFor(array $coll, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('dav_objects')->where('collection_id', $coll['collection_id'])->where('kind', $coll['kind'])
            ->whereIn('item_id', $ids)->orderBy('updated_at')->get() as $row) {
            $out[(string) $row->item_id] = $row;
        }

        return $out;
    }

    /** The file name of one item: the name the app chose, or the item id. */
    public function nameOf(array $coll, object $row, ?object $dav): string
    {
        return $dav !== null ? (string) $dav->name : $row->id.($coll['kind'] === 'event' ? '.ics' : '.vcf');
    }

    /** A hash of the item's stored values. */
    public function stamp(array $coll, object $row): string
    {
        return $coll['kind'] === 'event' ? ICalendar::stampOf($row) : VCard::stampOf($row);
    }

    /** The entity tag of one item. It changes when the app changes the item, and when an app sends a new text. */
    public function etag(array $coll, object $row, ?object $dav): string
    {
        return '"'.sha1($row->id.'|'.$this->stamp($coll, $row).'|'.($dav !== null ? sha1((string) $dav->raw) : 'node')).'"';
    }

    /** The text of one item as an app reads it. */
    public function text(array $coll, object $row, ?object $dav): string
    {
        $current = $dav !== null && hash_equals((string) $dav->item_stamp, $this->stamp($coll, $row));
        $uid = $dav !== null && $dav->uid !== null ? (string) $dav->uid : (string) $row->id;

        return $coll['kind'] === 'event'
            ? ICalendar::render($row, $dav?->raw, $current, $uid)
            : VCard::render($row, $dav?->raw, $current, $uid);
    }

    // ── Sync ─────────────────────────────────────────────────────────────────────────────────

    /** The sync token of a collection as it stands now. */
    public function token(array $coll): string
    {
        return self::TOKEN_PREFIX.$this->latest($coll).'-';
    }

    /** A short tag that changes when anything in the collection changes. */
    public function ctag(array $coll): string
    {
        return '"'.$this->latest($coll).'-'.$this->items($coll)->count().'"';
    }

    /**
     * Reads a sync token. An empty token means "everything". False means the token is not one
     * this node gave.
     *
     * @return array{0: int, 1: string}|null|false
     */
    public function cursor(string $token): array|null|false
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }
        if (! preg_match('/^'.preg_quote(self::TOKEN_PREFIX, '/').'(\d{1,12})-([0-9a-f-]{0,36})$/', $token, $m)) {
            return false;
        }
        if ($m[2] !== '' && ! Str::isUuid($m[2])) {
            return false;
        }

        return [(int) $m[1], $m[2]];
    }

    /**
     * The items of a collection that changed after a cursor, deleted ones included. With no
     * cursor, every live item. At most PAGE rows. "next" is the token to give back.
     *
     * @return array{rows: Collection, more: bool, next: string}
     */
    public function changes(array $coll, ?array $cursor): array
    {
        $q = $this->items($coll);
        if ($cursor === null) {
            $q->whereNull('deleted_at');
        } else {
            $at = CarbonImmutable::createFromTimestamp($cursor[0], 'UTC')->format('Y-m-d H:i:s');
            if ($cursor[1] === '') {
                $q->where('updated_at', '>=', $at);
            } else {
                $q->where(fn ($w) => $w->where('updated_at', '>', $at)->orWhere(fn ($x) => $x->where('updated_at', $at)->where('id', '>', $cursor[1])));
            }
        }
        $rows = $q->orderBy('updated_at')->orderBy('id')->limit(self::PAGE + 1)->get();
        $more = $rows->count() > self::PAGE;
        $rows = $rows->take(self::PAGE)->values();
        if ($more) {
            $last = $rows->last();
            $next = self::TOKEN_PREFIX.$this->unix($last->updated_at).'-'.$last->id;
        } else {
            $next = self::TOKEN_PREFIX.max($cursor[0] ?? 0, $this->latest($coll)).'-';
        }

        return ['rows' => $rows, 'more' => $more, 'next' => $next];
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    private function ownCalendars(string $uid): Collection
    {
        return DB::table('personal_calendars')->where('user_id', $uid)
            ->when($this->has('personal_calendars', 'household_id'), fn ($q) => $q->whereNull('household_id'))
            ->when($this->has('personal_calendars', 'organization_id'), fn ($q) => $q->whereNull('organization_id'))
            ->orderBy('name')->limit(self::CALENDAR_LIMIT)->get();
    }

    private function calendarRow(object $c, string $owner, bool $writable): array
    {
        return ['kind' => 'event', 'id' => (string) $c->id, 'collection_id' => (string) $c->id, 'name' => (string) $c->name,
            'color' => $c->color ?? null, 'writable' => $writable, 'owner' => $owner, 'user_id' => null];
    }

    /** The newest change time of a collection as a Unix time, or 0. */
    private function latest(array $coll): int
    {
        $max = $this->items($coll)->max('updated_at');

        return $max === null ? 0 : $this->unix($max);
    }

    private function unix(mixed $at): int
    {
        try {
            return (int) CarbonImmutable::parse((string) $at, 'UTC')->getTimestamp();
        } catch (\Throwable) {
            return 0;
        }
    }

    private array $schema = [];

    private function has(string $table, ?string $column = null): bool
    {
        $key = $table.':'.($column ?? '');

        return $this->schema[$key] ??= $column === null ? Schema::hasTable($table) : Schema::hasColumn($table, $column);
    }
}
