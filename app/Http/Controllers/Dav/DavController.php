<?php

namespace App\Http\Controllers\Dav;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Dav\DavStore;
use App\Services\Dav\DavWrites;
use App\Services\Dav\DavXml;
use App\Services\Dav\ICalendar;
use App\Services\Dav\VCard;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Lane dav-sync (W-0680): the calendar and contact addresses a phone or desktop app syncs with
 * (CalDAV, RFC 4791, and CardDAV, RFC 6352). The node serves them itself.
 *
 * The addresses, under /dav:
 *   /dav/                                   the start; it names the signed-in person
 *   /dav/principals/<person id>/            the person; it names the two homes below
 *   /dav/calendars/<person id>/             the calendars the person reaches
 *   /dav/calendars/<person id>/<calendar>/  one calendar; each event is one .ics file in it
 *   /dav/addressbooks/<person id>/          the two address books
 *   /dav/addressbooks/<person id>/own/      the person's own cards, one .vcf file each
 *   /dav/addressbooks/<person id>/shared/   the cards other people opened to the person (read-only)
 *
 * The part of the protocols that phone and desktop apps use is served: PROPFIND, REPORT
 * (calendar-query, calendar-multiget, addressbook-query, addressbook-multiget, sync-collection),
 * GET, PUT and DELETE of one item with entity tags and If-Match, OPTIONS, and a PROPPATCH that
 * answers "not allowed". Making or removing whole calendars is not served here.
 *
 * The person id in an address must be the signed-in person. Any other answers "not found".
 */
class DavController extends Controller
{
    /** The request methods the /dav addresses take. */
    public const METHODS = ['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS', 'PROPFIND', 'PROPPATCH', 'REPORT', 'MKCOL', 'MKCALENDAR', 'MOVE', 'COPY', 'POST'];

    private const BASE = '/dav/';

    public function __construct(private readonly DavStore $store, private readonly DavWrites $writes) {}

    /** /.well-known/caldav and /.well-known/carddav send the app to the start address. */
    public function wellKnown(Request $r)
    {
        // url() drops a trailing slash. A collection address keeps it.
        return response('', 301, ['Location' => rtrim(url('/'), '/').self::BASE]);
    }

    public function handle(Request $r, ?string $path = null)
    {
        /** @var User $user */
        $user = $r->user();
        $method = strtoupper($r->getMethod());
        if ($method === 'OPTIONS') {
            return response('', 200, [
                'DAV' => '1, 3, calendar-access, addressbook',
                'Allow' => 'OPTIONS, GET, HEAD, PUT, DELETE, PROPFIND, PROPPATCH, REPORT',
                'Content-Length' => '0',
            ]);
        }
        $node = $this->node($user, (string) $path);
        if ($node === null) {
            return $this->plain(404, __('Not found.'));
        }

        return match ($method) {
            'PROPFIND' => $this->propfind($r, $user, $node),
            'REPORT' => $this->report($r, $user, $node),
            'GET', 'HEAD' => $this->get($node, $method === 'HEAD'),
            'PUT' => $this->put($r, $user, $node),
            'DELETE' => $this->delete($r, $user, $node),
            'PROPPATCH' => $this->proppatch($r, $node),
            default => $this->plain(403, __('The box does not make or move calendars or address books here. Use the app for that.')),
        };
    }

    // ── Addresses ────────────────────────────────────────────────────────────────────────────

    /** What an address names, or null when it names nothing this person reaches. */
    private function node(User $user, string $path): ?array
    {
        $uid = (string) $user->getKey();
        $seg = array_values(array_filter(explode('/', $path), fn ($s) => $s !== ''));
        if ($seg === []) {
            return ['type' => 'root', 'href' => self::BASE];
        }
        if (count($seg) < 2 || strtolower($seg[1]) !== strtolower($uid)) {
            return null;
        }
        $n = count($seg);
        if ($seg[0] === 'principals' && $n === 2) {
            return ['type' => 'principal', 'href' => $this->principal($uid)];
        }
        if ($seg[0] === 'calendars') {
            if ($n === 2) {
                return ['type' => 'calhome', 'href' => self::BASE.'calendars/'.$uid.'/'];
            }
            $cal = $this->store->calendar($user, $seg[2]);
            if ($cal === null || $n > 4) {
                return null;
            }
            $href = self::BASE.'calendars/'.$uid.'/'.$cal['id'].'/';

            return $n === 3 ? ['type' => 'collection', 'href' => $href, 'coll' => $cal]
                : ($this->validName($seg[3]) ? ['type' => 'object', 'href' => $href.$seg[3], 'coll' => $cal, 'name' => $seg[3]] : null);
        }
        if ($seg[0] === 'addressbooks') {
            if ($n === 2) {
                return ['type' => 'bookhome', 'href' => self::BASE.'addressbooks/'.$uid.'/'];
            }
            $book = $this->store->book($user, $seg[2]);
            if ($book === null || $n > 4) {
                return null;
            }
            $href = self::BASE.'addressbooks/'.$uid.'/'.$book['id'].'/';

            return $n === 3 ? ['type' => 'collection', 'href' => $href, 'coll' => $book]
                : ($this->validName($seg[3]) ? ['type' => 'object', 'href' => $href.$seg[3], 'coll' => $book, 'name' => $seg[3]] : null);
        }

        return null;
    }

    private function validName(string $name): bool
    {
        return (bool) preg_match('/^[^\/\\\\\x00-\x1F]{1,200}$/u', $name);
    }

    private function principal(string $uid): string
    {
        return self::BASE.'principals/'.$uid.'/';
    }

    // ── PROPFIND ─────────────────────────────────────────────────────────────────────────────

    private function propfind(Request $r, User $user, array $node)
    {
        [$root, $problem] = $this->body($r);
        if ($problem !== null) {
            return $problem;
        }
        if ($root !== null && DavXml::clark($root) !== '{DAV:}propfind') {
            return $this->plain(400, __('The request is not a property request.'));
        }
        $wanted = DavXml::wanted($root);
        $depth = trim((string) $r->header('Depth', '1')) === '0' ? 0 : 1;
        $out = '';
        if ($node['type'] === 'object') {
            [$row, $dav] = $this->store->find($node['coll'], $node['name']);
            if ($row === null) {
                return $this->plain(404, __('Not found.'));
            }
            $out .= $this->objectResponse($node['coll'], $node['href'], $row, $dav, $wanted);
        } else {
            $out .= $this->collectionResponse($user, $node, $wanted);
            if ($depth === 1) {
                foreach ($this->childrenOf($user, $node) as $child) {
                    $out .= $this->collectionResponse($user, $child, $wanted);
                }
                if ($node['type'] === 'collection') {
                    $out .= $this->objectResponses($node, $this->store->list($node['coll']), $wanted);
                }
            }
        }

        return $this->multi($out);
    }

    /** The calendars of a calendar home, or the books of an address book home. */
    private function childrenOf(User $user, array $node): array
    {
        $uid = (string) $user->getKey();
        if ($node['type'] === 'calhome') {
            return array_values(array_map(fn ($c) => ['type' => 'collection', 'href' => $node['href'].$c['id'].'/', 'coll' => $c], $this->store->calendars($user)));
        }
        if ($node['type'] === 'bookhome') {
            return array_values(array_map(fn ($b) => ['type' => 'collection', 'href' => self::BASE.'addressbooks/'.$uid.'/'.$b['id'].'/', 'coll' => $b], $this->store->books($user)));
        }

        return [];
    }

    private function collectionResponse(User $user, array $node, ?array $wanted): string
    {
        [$found, $missing] = $this->pick($this->collectionProps($user, $node), $wanted);

        return DavXml::response($node['href'], $found, $missing);
    }

    /** @return array<string, string> Clark name => inner XML */
    private function collectionProps(User $user, array $node): array
    {
        $uid = (string) $user->getKey();
        $principal = $this->principal($uid);
        $c = '{'.DavXml::CALDAV.'}';
        $card = '{'.DavXml::CARDDAV.'}';
        $props = [
            '{DAV:}current-user-principal' => DavXml::hrefEl($principal),
            '{DAV:}principal-collection-set' => DavXml::hrefEl(self::BASE.'principals/'),
        ];
        $homes = [
            $c.'calendar-home-set' => DavXml::hrefEl(self::BASE.'calendars/'.$uid.'/'),
            $card.'addressbook-home-set' => DavXml::hrefEl(self::BASE.'addressbooks/'.$uid.'/'),
        ];
        $name = (string) ($user->display_name ?? '') !== '' ? (string) $user->display_name : (string) $user->name;
        switch ($node['type']) {
            case 'root':
                return $props + $homes + ['{DAV:}resourcetype' => '<d:collection/>', '{DAV:}displayname' => DavXml::e(__('Calendars and contacts'))];
            case 'principal':
                $addresses = DavXml::hrefEl($principal);
                if ($user->email) {
                    $addresses = '<d:href>'.DavXml::e('mailto:'.$user->email).'</d:href>'.$addresses;
                }

                return $props + $homes + [
                    '{DAV:}resourcetype' => '<d:collection/><d:principal/>',
                    '{DAV:}displayname' => DavXml::e($name),
                    '{DAV:}principal-URL' => DavXml::hrefEl($principal),
                    $c.'calendar-user-address-set' => $addresses,
                    $c.'calendar-user-type' => 'INDIVIDUAL',
                ];
            case 'calhome':
            case 'bookhome':
                return $props + $homes + [
                    '{DAV:}resourcetype' => '<d:collection/>',
                    '{DAV:}displayname' => DavXml::e($node['type'] === 'calhome' ? __('Calendars') : __('Address books')),
                    '{DAV:}owner' => DavXml::hrefEl($principal),
                    '{DAV:}current-user-privilege-set' => $this->privileges(false),
                ];
        }
        $coll = $node['coll'];
        $props += [
            '{DAV:}displayname' => DavXml::e((string) $coll['name']),
            '{DAV:}owner' => DavXml::hrefEl($principal),
            '{DAV:}current-user-privilege-set' => $this->privileges((bool) $coll['writable']),
            '{DAV:}sync-token' => DavXml::e($this->store->token($coll)),
            '{'.DavXml::CS.'}getctag' => DavXml::e($this->store->ctag($coll)),
        ];
        if ($coll['kind'] === 'event') {
            $props += [
                '{DAV:}resourcetype' => '<d:collection/><c:calendar/>',
                $c.'supported-calendar-component-set' => '<c:comp name="VEVENT"/>',
                $c.'supported-calendar-data' => '<c:calendar-data content-type="text/calendar" version="2.0"/>',
                $c.'max-resource-size' => (string) ICalendar::MAX_BYTES,
                '{DAV:}supported-report-set' => $this->reports(['c:calendar-query', 'c:calendar-multiget', 'd:sync-collection']),
            ];
            if (is_string($coll['color'] ?? null) && preg_match('/^#[0-9A-Fa-f]{6}([0-9A-Fa-f]{2})?$/', $coll['color'])) {
                $props['{'.DavXml::APPLE.'}calendar-color'] = DavXml::e($coll['color']);
            }
        } else {
            $props += [
                '{DAV:}resourcetype' => '<d:collection/><card:addressbook/>',
                $card.'supported-address-data' => '<card:address-data-type content-type="text/vcard" version="3.0"/><card:address-data-type content-type="text/vcard" version="4.0"/>',
                $card.'max-resource-size' => (string) VCard::MAX_BYTES,
                '{DAV:}supported-report-set' => $this->reports(['card:addressbook-query', 'card:addressbook-multiget', 'd:sync-collection']),
            ];
        }

        return $props;
    }

    private function privileges(bool $writable): string
    {
        $list = ['read', 'read-current-user-privilege-set'];
        if ($writable) {
            array_push($list, 'write', 'write-content', 'bind', 'unbind');
        }

        return implode('', array_map(fn ($p) => '<d:privilege><d:'.$p.'/></d:privilege>', $list));
    }

    private function reports(array $names): string
    {
        return implode('', array_map(fn ($n) => '<d:supported-report><d:report><'.$n.'/></d:report></d:supported-report>', $names));
    }

    /**
     * Splits the properties of an item into the ones asked for that it has and the ones it lacks.
     * With no list, every property except the item text.
     *
     * @return array{0: array<string, string>, 1: list<string>}
     */
    private function pick(array $props, ?array $wanted): array
    {
        if ($wanted === null) {
            return [$props, []];
        }
        $found = [];
        $missing = [];
        foreach ($wanted as $clark) {
            if (array_key_exists($clark, $props)) {
                $found[$clark] = $props[$clark];
            } else {
                $missing[] = $clark;
            }
        }

        return [$found, $missing];
    }

    /** The responses of many items of one collection, with their kept texts read in one query. */
    private function objectResponses(array $node, iterable $rows, ?array $wanted): string
    {
        $rows = collect($rows);
        $davs = $this->store->davFor($node['coll'], $rows->pluck('id')->map(fn ($v) => (string) $v)->all());
        $out = '';
        foreach ($rows as $row) {
            $dav = $davs[(string) $row->id] ?? null;
            $out .= $this->objectResponse($node['coll'], $node['href'].$this->store->nameOf($node['coll'], $row, $dav), $row, $dav, $wanted);
        }

        return $out;
    }

    private function objectResponse(array $coll, string $href, object $row, ?object $dav, ?array $wanted): string
    {
        $dataKey = $coll['kind'] === 'event' ? '{'.DavXml::CALDAV.'}calendar-data' : '{'.DavXml::CARDDAV.'}address-data';
        $props = [
            '{DAV:}getetag' => DavXml::e($this->store->etag($coll, $row, $dav)),
            '{DAV:}getcontenttype' => $coll['kind'] === 'event' ? 'text/calendar; charset=utf-8; component=vevent' : 'text/vcard; charset=utf-8',
            '{DAV:}resourcetype' => '',
            '{DAV:}getlastmodified' => DavXml::e($this->httpDate($row->updated_at ?? null)),
        ];
        if ($wanted !== null && in_array($dataKey, $wanted, true)) {
            $props[$dataKey] = DavXml::e($this->store->text($coll, $row, $dav));
        }
        [$found, $missing] = $this->pick($props, $wanted);

        return DavXml::response($href, $found, $missing);
    }

    // ── REPORT ───────────────────────────────────────────────────────────────────────────────

    private function report(Request $r, User $user, array $node)
    {
        [$root, $problem] = $this->body($r);
        if ($problem !== null) {
            return $problem;
        }
        if ($root === null) {
            return $this->plain(400, __('The report request is empty.'));
        }
        if ($node['type'] !== 'collection') {
            // A report on a person or a home lists nothing here.
            return $this->multi('');
        }
        $coll = $node['coll'];
        $kind = DavXml::clark($root);
        $wanted = DavXml::wanted($root) ?? ['{DAV:}getetag'];
        $c = '{'.DavXml::CALDAV.'}';
        $card = '{'.DavXml::CARDDAV.'}';
        $isEvent = $coll['kind'] === 'event';

        if (($kind === $c.'calendar-multiget' && $isEvent) || ($kind === $card.'addressbook-multiget' && ! $isEvent)) {
            return $this->multiget($node, $root, $wanted);
        }
        if ($kind === $c.'calendar-query' && $isEvent) {
            // A filter for to-dos or journal entries finds nothing: this calendar keeps events only.
            foreach (DavXml::all($root, $c.'comp-filter') as $f) {
                if (in_array(strtoupper((string) $f->getAttribute('name')), ['VTODO', 'VJOURNAL', 'VFREEBUSY'], true)) {
                    return $this->multi('');
                }
            }
            $range = null;
            $tr = DavXml::all($root, $c.'time-range')[0] ?? null;
            if ($tr !== null) {
                $range = [$this->rangeTime((string) $tr->getAttribute('start')), $this->rangeTime((string) $tr->getAttribute('end'))];
            }

            return $this->multi($this->objectResponses($node, $this->store->list($coll, $range), $wanted));
        }
        if ($kind === $card.'addressbook-query' && ! $isEvent) {
            $rows = $this->store->list($coll)->filter(fn ($row) => $this->cardMatches($root, $row))->values();

            return $this->multi($this->objectResponses($node, $rows, $wanted));
        }
        if ($kind === '{DAV:}sync-collection') {
            return $this->sync($node, $root, $wanted);
        }

        return response('<?xml version="1.0" encoding="utf-8"?>'."\n".'<d:error xmlns:d="DAV:"><d:supported-report/></d:error>', 403, ['Content-Type' => 'application/xml; charset=utf-8']);
    }

    private function multiget(array $node, \DOMElement $root, array $wanted)
    {
        $out = '';
        $hrefs = array_slice(DavXml::all($root, '{DAV:}href'), 0, DavStore::MULTIGET_LIMIT);
        $base = $node['href'];
        foreach ($hrefs as $el) {
            $raw = trim($el->textContent);
            $path = rawurldecode((string) (parse_url($raw, PHP_URL_PATH) ?? ''));
            $name = str_starts_with($path, $base) ? substr($path, strlen($base)) : '';
            $row = null;
            $dav = null;
            if ($name !== '' && $this->validName($name)) {
                [$row, $dav] = $this->store->find($node['coll'], $name);
            }
            $out .= $row === null
                ? DavXml::statusResponse($path !== '' ? $path : $raw, 404, 'Not Found')
                : $this->objectResponse($node['coll'], $path, $row, $dav, $wanted);
        }

        return $this->multi($out);
    }

    private function sync(array $node, \DOMElement $root, array $wanted)
    {
        $tokenEl = DavXml::child($root, '{DAV:}sync-token');
        $cursor = $this->store->cursor($tokenEl !== null ? (string) $tokenEl->textContent : '');
        if ($cursor === false) {
            return response('<?xml version="1.0" encoding="utf-8"?>'."\n".'<d:error xmlns:d="DAV:"><d:valid-sync-token/></d:error>', 403, ['Content-Type' => 'application/xml; charset=utf-8']);
        }
        $page = $this->store->changes($node['coll'], $cursor);
        $rows = $page['rows'];
        $davs = $this->store->davFor($node['coll'], $rows->pluck('id')->map(fn ($v) => (string) $v)->all());
        $out = '';
        foreach ($rows as $row) {
            $dav = $davs[(string) $row->id] ?? null;
            $href = $node['href'].$this->store->nameOf($node['coll'], $row, $dav);
            $out .= ($row->deleted_at ?? null) !== null
                ? DavXml::statusResponse($href, 404, 'Not Found')
                : $this->objectResponse($node['coll'], $href, $row, $dav, $wanted);
        }
        if ($page['more']) {
            // RFC 6578: the answer is cut short. The app asks again with the token below.
            $out .= DavXml::statusResponse($node['href'], 507, 'Insufficient Storage');
        }

        return $this->multi($out.'<d:sync-token>'.DavXml::e($page['next']).'</d:sync-token>');
    }

    /** A text-match filter of an addressbook-query, checked against the stored values of one card. */
    private function cardMatches(\DOMElement $root, object $row): bool
    {
        $filter = DavXml::child($root, '{'.DavXml::CARDDAV.'}filter');
        if ($filter === null) {
            return true;
        }
        $allOf = strtolower((string) $filter->getAttribute('test')) === 'allof';
        $columns = ['FN' => 'name', 'N' => 'name', 'EMAIL' => 'email', 'TEL' => 'phone', 'ORG' => 'organization'];
        $results = [];
        foreach (DavXml::children($filter) as $pf) {
            if (DavXml::clark($pf) !== '{'.DavXml::CARDDAV.'}prop-filter') {
                continue;
            }
            $column = $columns[strtoupper((string) $pf->getAttribute('name'))] ?? null;
            $match = DavXml::child($pf, '{'.DavXml::CARDDAV.'}text-match');
            if ($column === null || $match === null) {
                continue;
            }
            $value = mb_strtolower((string) ($row->{$column} ?? ''));
            $needle = mb_strtolower(trim($match->textContent));
            $hit = match (strtolower((string) $match->getAttribute('match-type'))) {
                'equals' => $value === $needle,
                'starts-with' => str_starts_with($value, $needle),
                'ends-with' => str_ends_with($value, $needle),
                default => str_contains($value, $needle),
            };
            $results[] = strtolower((string) $match->getAttribute('negate-condition')) === 'yes' ? ! $hit : $hit;
        }
        if ($results === []) {
            return true;
        }

        return $allOf ? ! in_array(false, $results, true) : in_array(true, $results, true);
    }

    /** A time of a time-range filter (20270105T000000Z) as a stored time, or null. */
    private function rangeTime(string $v): ?string
    {
        if (! preg_match('/^(\d{8}T\d{6})Z$/', strtoupper(trim($v)), $m)) {
            return null;
        }
        $t = CarbonImmutable::createFromFormat('Ymd\THis', $m[1], 'UTC');

        return $t ? $t->format('Y-m-d H:i:s') : null;
    }

    // ── GET, PUT, DELETE ─────────────────────────────────────────────────────────────────────

    private function get(array $node, bool $head)
    {
        if ($node['type'] !== 'object') {
            return $this->plain(200, __('This is the calendar and contacts address of this box. Add it in a calendar or contacts app.'));
        }
        [$row, $dav] = $this->store->find($node['coll'], $node['name']);
        if ($row === null) {
            return $this->plain(404, __('Not found.'));
        }
        $text = $this->store->text($node['coll'], $row, $dav);

        return response($head ? '' : $text, 200, [
            'Content-Type' => $node['coll']['kind'] === 'event' ? 'text/calendar; charset=utf-8' : 'text/vcard; charset=utf-8',
            'ETag' => $this->store->etag($node['coll'], $row, $dav),
            'Last-Modified' => $this->httpDate($row->updated_at ?? null),
        ]);
    }

    private function put(Request $r, User $user, array $node)
    {
        if ($node['type'] !== 'object') {
            return $this->plain(405, __('Send one event or one card to its own file address.'));
        }
        $coll = $node['coll'];
        if (! $coll['writable']) {
            return $this->plain(403, $coll['kind'] === 'event' ? __('You may read this calendar but not change it.') : __('You may read these cards but not change them.'));
        }
        $max = $coll['kind'] === 'event' ? ICalendar::MAX_BYTES : VCard::MAX_BYTES;
        if ((int) $r->header('Content-Length', '0') > $max) {
            return $this->plain(413, __('The item is too large.'));
        }
        $body = (string) $r->getContent();
        if (strlen($body) > $max) {
            return $this->plain(413, __('The item is too large.'));
        }
        [$row, $dav] = $this->store->find($coll, $node['name']);
        if (($precondition = $this->preconditions($r, $coll, $row, $dav)) !== null) {
            return $precondition;
        }
        $read = $coll['kind'] === 'event' ? ICalendar::read($body, (string) ($user->timezone ?: 'UTC')) : VCard::read($body);
        if (! $read['ok']) {
            $tag = $coll['kind'] === 'event' ? '<c:valid-calendar-data/>' : '<card:valid-address-data/>';

            return response('<?xml version="1.0" encoding="utf-8"?>'."\n".'<d:error xmlns:d="DAV:" xmlns:c="'.DavXml::CALDAV.'" xmlns:card="'.DavXml::CARDDAV.'">'.$tag
                .'<d:message>'.DavXml::e((string) $read['error']).'</d:message></d:error>', 403, ['Content-Type' => 'application/xml; charset=utf-8']);
        }
        // One UID names one item in a collection. A new file with the UID of another item is refused.
        if ($row === null) {
            $other = DB::table('dav_objects')->where('collection_id', $coll['collection_id'])->where('kind', $coll['kind'])
                ->where('uid', $read['uid'])->where('name', '!=', $node['name'])->first();
            if ($other !== null && $this->store->items($coll)->where('id', $other->item_id)->whereNull('deleted_at')->exists()) {
                $tag = $coll['kind'] === 'event' ? '<c:no-uid-conflict/>' : '<card:no-uid-conflict/>';

                return response('<?xml version="1.0" encoding="utf-8"?>'."\n".'<d:error xmlns:d="DAV:" xmlns:c="'.DavXml::CALDAV.'" xmlns:card="'.DavXml::CARDDAV.'">'.$tag.'</d:error>', 409, ['Content-Type' => 'application/xml; charset=utf-8']);
            }
        }
        $done = $coll['kind'] === 'event'
            ? $this->writes->putEvent($user, $coll, $row, $node['name'], $read, $body)
            : $this->writes->putContact($user, $coll, $row, $node['name'], $read, $body);
        if (! isset($done['row'])) {
            return $this->plain($done['status'], (string) ($done['message'] ?? __('The item was not saved.')));
        }

        return response('', $done['status'], ['ETag' => $this->store->etag($coll, $done['row'], $done['dav'])]);
    }

    private function delete(Request $r, User $user, array $node)
    {
        if ($node['type'] !== 'object') {
            return $this->plain(403, __('The box does not remove whole calendars or address books here. Use the app for that.'));
        }
        $coll = $node['coll'];
        if (! $coll['writable']) {
            return $this->plain(403, __('You may read this but not remove it.'));
        }
        [$row, $dav] = $this->store->find($coll, $node['name']);
        if ($row === null) {
            return $this->plain(404, __('Not found.'));
        }
        if (($precondition = $this->preconditions($r, $coll, $row, $dav)) !== null) {
            return $precondition;
        }
        $done = $this->writes->remove($user, $coll, $row);

        return response('', $done['status']);
    }

    /** If-Match and If-None-Match: an app that read an older version may not write over a newer one. */
    private function preconditions(Request $r, array $coll, ?object $row, ?object $dav)
    {
        $ifNone = $r->header('If-None-Match');
        if ($ifNone !== null && trim((string) $ifNone) === '*' && $row !== null) {
            return $this->plain(412, __('An item already has this address.'));
        }
        $ifMatch = $r->header('If-Match');
        if ($ifMatch !== null) {
            if ($row === null) {
                return $this->plain(412, __('The item is gone.'));
            }
            $tags = array_map(fn ($t) => preg_replace('/^W\//', '', trim($t)), explode(',', (string) $ifMatch));
            if (! in_array('*', $tags, true) && ! in_array($this->store->etag($coll, $row, $dav), $tags, true)) {
                return $this->plain(412, __('The item changed since your app read it. Sync again first.'));
            }
        }

        return null;
    }

    // ── PROPPATCH ────────────────────────────────────────────────────────────────────────────

    /** Properties of a calendar or a book are set in the app. Each one asked for answers "forbidden". */
    private function proppatch(Request $r, array $node)
    {
        [$root, $problem] = $this->body($r);
        if ($problem !== null) {
            return $problem;
        }
        $names = [];
        if ($root !== null) {
            foreach (DavXml::all($root, '{DAV:}prop') as $prop) {
                foreach (DavXml::children($prop) as $el) {
                    $names[] = DavXml::clark($el);
                }
            }
        }
        $inner = '';
        foreach (array_unique($names) as $clark) {
            $inner .= DavXml::element($clark, '');
        }
        $out = '<d:response>'.DavXml::hrefEl($node['href']).'<d:propstat><d:prop>'.$inner.'</d:prop><d:status>HTTP/1.1 403 Forbidden</d:status></d:propstat></d:response>';

        return $this->multi($out);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    /**
     * The XML body of a request, read safely.
     *
     * @return array{0: ?\DOMElement, 1: mixed}
     */
    private function body(Request $r): array
    {
        if ((int) $r->header('Content-Length', '0') > DavXml::MAX_BYTES) {
            return [null, $this->plain(413, __('The request is too large.'))];
        }
        $content = (string) $r->getContent();
        $loaded = DavXml::load($content);
        if ($loaded['error'] !== null) {
            return [null, $this->plain(strlen($content) > DavXml::MAX_BYTES ? 413 : 400, $loaded['error'])];
        }

        return [$loaded['doc']?->documentElement, null];
    }

    private function multi(string $inner)
    {
        return response(DavXml::open().$inner.'</d:multistatus>', 207, ['Content-Type' => 'application/xml; charset=utf-8']);
    }

    private function plain(int $status, string $text)
    {
        return response($text, $status, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function httpDate(mixed $at): string
    {
        try {
            $t = CarbonImmutable::parse((string) ($at ?? 'now'), 'UTC');
        } catch (\Throwable) {
            $t = CarbonImmutable::now('UTC');
        }

        return gmdate('D, d M Y H:i:s', $t->getTimestamp()).' GMT';
    }
}
