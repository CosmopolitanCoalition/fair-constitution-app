<?php

namespace App\Services\Sites;

use App\Services\Sites\Toolkit\ToolkitParcel;
use App\Services\Sites\Toolkit\ToolkitPrint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1050: the toolkit requests of a node site.
 *
 * A person asks for a toolkit with a form of the site that the owner marked as the toolkit request
 * (FormBlock, SiteForms). The request names a place: one of the existing place rows of this box.
 * This class reads the id and the name of a place row. It changes no place row and reads no shape.
 *
 * The officers of the site see each request, its state and its private tracking code, and change
 * the state. The public sees counts by place only (the toolkit map block): no name, no address, no
 * point of a person, and a place with fewer than MIN_SHOWN requests is not shown.
 *
 * How a toolkit is made and sent is the work of Toolkit\ToolkitPrint: the print service of the site, the
 * list for a print shop, the parcel address and the orders.
 *
 * Old requests come in from a list of the owner, IMPORT_CHUNK rows a call. Each call is complete in
 * itself, and a row that came in before is skipped, so a stopped import goes on where it stopped.
 */
class SiteToolkits
{
    public const STATES = ['asked', 'approved', 'sent', 'received', 'refused'];

    /** The states an officer may set from each state. */
    public const NEXT = [
        'asked' => ['approved', 'refused'],
        'approved' => ['sent', 'refused', 'asked'],
        'sent' => ['received', 'approved'],
        'received' => ['sent'],
        'refused' => ['asked'],
    ];

    /** The public map shows a place only with this many requests or more. */
    public const MIN_SHOWN = 5;

    public const PAGE = 50;

    public const IMPORT_CHUNK = 200;

    public const MAX_KEPT = 50000;

    public const MAX_PLACES = 400;

    /** What the owner matches the columns of an old list to. */
    public const COLUMNS = ['name', 'email', 'company', 'address', 'city', 'region', 'postcode', 'place', 'state', 'asked_on', 'tracking', 'note'];

    /** The words of an old list for each state. A word this list does not hold counts as "asked". */
    private const STATE_WORDS = [
        'asked' => 'asked', 'requested' => 'asked', 'pending' => 'asked', 'new' => 'asked', 'open' => 'asked',
        'approved' => 'approved', 'accepted' => 'approved', 'processing' => 'approved',
        'sent' => 'sent', 'shipped' => 'sent', 'mailed' => 'sent', 'posted' => 'sent',
        'received' => 'received', 'delivered' => 'received', 'complete' => 'received', 'completed' => 'received',
        'refused' => 'refused', 'denied' => 'refused', 'rejected' => 'refused', 'cancelled' => 'refused', 'canceled' => 'refused',
    ];

    /** @var list<array{id: string, name: string, code: string}>|null */
    private ?array $places = null;

    /** True when this box has the table of requests. Only a true answer is kept. */
    public static function ready(): bool
    {
        $app = app();
        if ($app->bound('sites.toolkits.ready')) {
            return true;
        }
        $ok = Schema::hasTable('site_toolkit_requests');
        if ($ok) {
            $app->instance('sites.toolkits.ready', true);
        }

        return $ok;
    }

    /**
     * The places a person chooses from: the place rows one level below the whole map (the
     * countries), by name. Read only, id and name.
     *
     * @return list<array{id: string, name: string, code: string}>
     */
    public function places(): array
    {
        if ($this->places !== null) {
            return $this->places;
        }

        return $this->places = (array) rescue(function () {
            if (! Schema::hasTable('jurisdictions') || ! Schema::hasColumn('jurisdictions', 'parent_id') || ! Schema::hasColumn('jurisdictions', 'adm_level')) {
                return [];
            }
            $root = DB::table('jurisdictions')->whereNull('parent_id')->where('adm_level', 0)->whereNull('deleted_at')->orderBy('id')->value('id');
            if ($root === null) {
                return [];
            }

            return DB::table('jurisdictions')->where('parent_id', $root)->whereNull('deleted_at')->orderBy('name')->limit(self::MAX_PLACES)->get(['id', 'name', 'iso_code'])
                ->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) $r->name, 'code' => (string) ($r->iso_code ?? '')])->all();
        }, [], false);
    }

    /** The name of a place of the list, or null. */
    public function placeName(string $id): ?string
    {
        foreach ($this->places() as $p) {
            if ($p['id'] === strtolower($id)) {
                return $p['name'];
            }
        }

        return null;
    }

    /** A person sent the toolkit request form of a site (SiteForms). Returns the id of the request, or null when the site takes no more. */
    public function fromEntry(object $site, string $entryId, ?string $placeId, array $answers): ?string
    {
        if (! self::ready() || DB::table('site_toolkit_requests')->where('site_id', $site->id)->count() >= self::MAX_KEPT) {
            return null;
        }
        $id = (string) Str::uuid();
        DB::table('site_toolkit_requests')->insert([
            'id' => $id, 'site_id' => $site->id, 'entry_id' => $entryId, 'place_id' => $placeId, 'place_name' => $placeId !== null ? $this->placeName($placeId) : null,
            'state' => 'asked', 'details' => Crypt::encryptString(json_encode($answers, JSON_UNESCAPED_UNICODE)), 'source' => 'form',
            'asked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /**
     * What the person who asked sees at the private address of their request: the state, the place
     * and the two days. The random id of the request is the proof. No name, no address and no
     * tracking code leaves this method.
     *
     * @return array{state: string, place: string, asked: string, changed: ?string, making: bool}|null
     */
    public function publicState(string $siteId, string $id): ?array
    {
        $r = self::ready() && Str::isUuid($id) ? DB::table('site_toolkit_requests')->where('site_id', $siteId)->where('id', strtolower($id))->where('source', 'form')
            ->first(['state', 'place_name', 'asked_at', 'state_at']) : null;

        return $r === null ? null : ['state' => (string) $r->state, 'place' => (string) ($r->place_name ?? ''), 'asked' => substr((string) $r->asked_at, 0, 10),
            'changed' => $r->state_at !== null ? substr((string) $r->state_at, 0, 10) : null,
            'making' => (string) $r->state === 'approved' && app(ToolkitPrint::class)->isOpen(strtolower($id))];
    }

    /**
     * What the editor shows before it reads the list.
     *
     * @return array<string, mixed>
     */
    public function view(object $site): array
    {
        if (! self::ready()) {
            return ['ready' => false];
        }
        $by = DB::table('site_toolkit_requests')->where('site_id', $site->id)->groupBy('state')->selectRaw('state, count(*) as n')->pluck('n', 'state');
        $counts = [];
        foreach (self::STATES as $s) {
            $counts[$s] = (int) ($by[$s] ?? 0);
        }
        $service = app()->bound(ToolkitFulfilment::class) ? app(ToolkitFulfilment::class) : null;

        return ['ready' => true, 'counts' => $counts, 'total' => array_sum($counts), 'states' => self::STATES, 'next' => self::NEXT, 'columns' => self::COLUMNS,
            'chunk' => self::IMPORT_CHUNK, 'min_shown' => self::MIN_SHOWN, 'places' => count($this->places()),
            'service' => $service?->name() ?? app(ToolkitPrint::class)->serviceName((string) $site->id),
            'mode' => $service !== null ? 'prod' : app(ToolkitPrint::class)->settings((string) $site->id)['mode'], 'parts' => ToolkitParcel::PARTS];
    }

    /**
     * One page of the requests of a site for its officers, newest first.
     *
     * @return array{requests: list<array<string, mixed>>, more: bool}
     */
    public function list(object $site, ?string $state = null, ?string $before = null): array
    {
        if (! self::ready()) {
            return ['requests' => [], 'more' => false];
        }
        $q = DB::table('site_toolkit_requests')->where('site_id', $site->id);
        if (in_array($state, self::STATES, true)) {
            $q->where('state', $state);
        }
        if ($before !== null && Str::isUuid($before)) {
            $last = strtolower($before);
            $at = DB::table('site_toolkit_requests')->where('site_id', $site->id)->where('id', $last)->value('asked_at');
            if ($at !== null) {
                // Rows of an old list often share one day: the id decides between them, as in the order below.
                $q->where(fn ($w) => $w->where('asked_at', '<', $at)->orWhere(fn ($e) => $e->where('asked_at', $at)->where('id', '<', $last)));
            }
        }
        $rows = $q->orderByDesc('asked_at')->orderByDesc('id')->limit(self::PAGE + 1)->get()->all();

        return ['more' => count($rows) > self::PAGE, 'requests' => $this->rows(array_slice($rows, 0, self::PAGE))];
    }

    /** An officer changes the state of one request. The tracking code goes with "sent" and "received". */
    public function setState(object $site, string $userId, string $id, string $state, ?string $tracking = null): void
    {
        // The row is held from the read to the write, so an order and a refusal of one request cannot pass each other.
        DB::transaction(fn () => $this->changeState($site, $userId, $id, $state, $tracking));
    }

    private function changeState(object $site, string $userId, string $id, string $state, ?string $tracking): void
    {
        $r = $this->find($site, $id, true);
        if (! in_array($state, self::STATES, true) || ($state !== (string) $r->state && ! in_array($state, self::NEXT[(string) $r->state] ?? [], true))) {
            throw new SiteRefused(__('A request that is ":state" cannot go to that state.', ['state' => $r->state]));
        }
        $print = app(ToolkitPrint::class);
        if (in_array($state, ['asked', 'refused'], true) && $print->isOpen((string) $r->id)) {
            throw new SiteRefused(__('This toolkit is ordered. Cancel the order first, then change the request.'));
        }
        $set = ['state' => $state, 'state_at' => now(), 'state_by' => $userId, 'updated_at' => now()];
        if ($tracking !== null) {
            $tracking = trim((string) preg_replace('/\s+/u', ' ', TextMarks::plain($tracking, 240)));
            if ($tracking !== '' && ! in_array($state, ['sent', 'received'], true)) {
                throw new SiteRefused(__('A tracking code goes with a request that is sent.'));
            }
            $set['tracking'] = $tracking === '' ? null : Crypt::encryptString(mb_substr($tracking, 0, 120));
        }
        if (in_array($state, ['asked', 'approved', 'refused'], true)) {
            $set['tracking'] = null; // the parcel is not on its way
        }
        DB::table('site_toolkit_requests')->where('id', $r->id)->update($set);
        if (in_array($state, ['sent', 'received'], true)) {
            $print->close((string) $r->id);
        }
    }

    /**
     * An officer orders the toolkit of an approved request from the connected print service.
     * $mode is what the officer confirmed: "test", or "prod" for a real order that costs money.
     */
    public function send(object $site, string $userId, string $id, string $mode = 'test'): string
    {
        $r = $this->find($site, $id);
        $print = app(ToolkitPrint::class);
        if (! app()->bound(ToolkitFulfilment::class) && $print->serviceName((string) $site->id) !== null) {
            if ((string) $r->state !== 'approved') {
                throw new SiteRefused(__('Approve the request first.'));
            }
            $details = $this->details($r);

            // The request stays approved. It is "sent" when the service says that the parcel left.
            return $print->order($site, $userId, $r, $details, $print->parcel($r, $details, $this->placeCode($r)), $mode);
        }
        if (! app()->bound(ToolkitFulfilment::class)) {
            throw new SiteRefused(__('No print service is connected on this box yet. Send the toolkit yourself, then mark the request as sent.'));
        }
        if ((string) $r->state !== 'approved') {
            throw new SiteRefused(__('Approve the request first.'));
        }
        $service = app(ToolkitFulfilment::class);
        try {
            $out = $service->send(['id' => (string) $r->id, 'place' => (string) ($r->place_name ?? ''), 'details' => $this->details($r)]);
        } catch (\Throwable) {
            $out = ['ok' => false, 'tracking' => null, 'message' => __('The print service did not answer.')];
        }
        if (! ($out['ok'] ?? false)) {
            throw new SiteRefused(__('The print service did not take the order: :message', ['message' => (string) ($out['message'] ?? __('no answer.'))]));
        }
        $this->setState($site, $userId, (string) $r->id, 'sent', (string) ($out['tracking'] ?? ''));

        return (string) ($out['message'] ?? '');
    }

    /** The first guess of the parcel address of a request, from its answers. */
    public function parcelGuess(object $request): array
    {
        return ToolkitParcel::guess($this->details($request), $this->placeCode($request), (string) ($request->place_name ?? ''));
    }

    /** An officer corrects the parcel address of one request. */
    public function saveParcel(object $site, string $id, array $parts): array
    {
        $r = $this->find($site, $id);

        return app(ToolkitPrint::class)->saveParcel($site, (string) $r->id, $parts);
    }

    /**
     * One request of the site, as the list shows it.
     *
     * @return array<string, mixed>
     */
    public function one(object $site, string $id): array
    {
        return $this->rows([$this->find($site, $id)])[0];
    }

    /**
     * One chunk of an old list. $columns says which column of the list is the name, the place and
     * so on. Returns what happened to the rows of this chunk.
     *
     * @param  array<string, string>  $columns  one of COLUMNS => the heading of the list
     * @param  list<array<string, mixed>>  $rows  heading => value
     * @return array{added: int, same: int, empty: int, no_place: int, state_unknown: int}
     */
    public function import(object $site, array $columns, array $rows): array
    {
        if (! self::ready()) {
            throw new SiteRefused(__('This box is not ready for toolkit requests yet.'));
        }
        if (count($rows) > self::IMPORT_CHUNK) {
            throw new SiteRefused(trans_choice('{1} Send up to :import_chunk row in one call.|[2,*] Send up to :import_chunk rows in one call.', self::IMPORT_CHUNK, ['import_chunk' => self::IMPORT_CHUNK]));
        }
        $map = [];
        foreach (self::COLUMNS as $key) {
            $heading = is_string($columns[$key] ?? null) ? trim($columns[$key]) : '';
            if ($heading !== '') {
                $map[$key] = mb_substr($heading, 0, 120);
            }
        }
        if (! isset($map['place']) || (! isset($map['name']) && ! isset($map['email']) && ! isset($map['address']))) {
            throw new SiteRefused(__('Match the place column, and the name, the email or the address column.'));
        }
        $byName = [];
        foreach ($this->places() as $p) {
            $byName[mb_strtolower($p['name'])] = $p;
            if ($p['code'] !== '') {
                $byName[mb_strtolower($p['code'])] ??= $p;
            }
        }
        $kept = DB::table('site_toolkit_requests')->where('site_id', $site->id)->count();
        $out = ['added' => 0, 'same' => 0, 'empty' => 0, 'no_place' => 0, 'state_unknown' => 0];
        $new = [];
        foreach ($rows as $row) {
            $get = function (string $key) use ($row, $map): string {
                $v = is_array($row) && isset($map[$key]) ? ($row[$map[$key]] ?? '') : '';

                return is_scalar($v) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', TextMarks::plain((string) $v, 1000))), 0, 400) : '';
            };
            $details = [];
            $parts = [];
            foreach (['name', 'email', 'company', 'address', 'city', 'region', 'postcode', 'note'] as $key) {
                if (($v = $get($key)) !== '') {
                    $details[] = ['label' => $map[$key], 'value' => $v];
                    $parts[] = $key;
                }
            }
            $placeText = $get('place');
            if ($details === [] && $placeText === '') {
                $out['empty']++;

                continue;
            }
            $key = hash('sha256', $site->id.'|'.json_encode([$details, $placeText, $get('asked_on'), $get('tracking')], JSON_UNESCAPED_UNICODE));
            if (isset($new[$key])) {
                $out['same']++;

                continue;
            }
            // The part of the address each answer is. It is not in the key above, so an old row stays known.
            $details = array_map(fn ($d, $part) => $part === 'note' ? $d : $d + ['part' => $part], $details, $parts);
            $place = $byName[mb_strtolower($placeText)] ?? null;
            $word = mb_strtolower($get('state'));
            $state = self::STATE_WORDS[$word] ?? 'asked';
            $tracking = $get('tracking');
            $new[$key] = [
                'id' => (string) Str::uuid(), 'site_id' => $site->id, 'place_id' => $place['id'] ?? null, 'place_name' => $place['name'] ?? ($placeText !== '' ? mb_substr($placeText, 0, 160) : null),
                'state' => $state, 'details' => Crypt::encryptString(json_encode($details, JSON_UNESCAPED_UNICODE)),
                'tracking' => $tracking !== '' && in_array($state, ['sent', 'received'], true) ? Crypt::encryptString(mb_substr($tracking, 0, 120)) : null,
                'source' => 'import', 'import_key' => $key, 'asked_at' => $this->when($get('asked_on')), 'created_at' => now(), 'updated_at' => now(),
                '_no_place' => $place === null, '_unknown' => $word !== '' && ! isset(self::STATE_WORDS[$word]),
            ];
        }
        $known = $new === [] ? [] : DB::table('site_toolkit_requests')->where('site_id', $site->id)->whereIn('import_key', array_keys($new))->pluck('import_key')->all();
        $insert = [];
        foreach ($new as $key => $r) {
            if (in_array($key, $known, true)) {
                $out['same']++;

                continue;
            }
            if ($kept + count($insert) >= self::MAX_KEPT) {
                throw new SiteRefused(trans_choice('{1} A site keeps up to :max_kept toolkit request.|[2,*] A site keeps up to :max_kept toolkit requests.', self::MAX_KEPT, ['max_kept' => self::MAX_KEPT]));
            }
            $out['no_place'] += $r['_no_place'] ? 1 : 0;
            $out['state_unknown'] += $r['_unknown'] ? 1 : 0;
            unset($r['_no_place'], $r['_unknown']);
            $insert[] = $r;
        }
        // One chunk is one write: the chunk is in, or it is not.
        if ($insert !== []) {
            DB::transaction(fn () => DB::table('site_toolkit_requests')->insert($insert));
        }
        $out['added'] = count($insert);

        return $out;
    }

    /**
     * What the public map shows: the count of each place with MIN_SHOWN requests or more, and the
     * count of all. A refused request is not counted. No name, no address and no point of a person
     * leaves this method.
     *
     * @return array{total: int, places: list<array{name: string, count: int, x: ?float, y: ?float}>, hidden: bool, max: int}
     */
    public function counts(string $siteId): array
    {
        if (! self::ready()) {
            return ['total' => 0, 'places' => [], 'hidden' => false, 'max' => 0];
        }
        $rows = DB::table('site_toolkit_requests')->where('site_id', $siteId)->where('state', '!=', 'refused')->whereNotNull('place_id')
            ->groupBy('place_id')->selectRaw('place_id, max(place_name) as name, count(*) as n')->orderByDesc('n')->limit(self::MAX_PLACES)->get();
        $total = DB::table('site_toolkit_requests')->where('site_id', $siteId)->where('state', '!=', 'refused')->count();
        $shown = $rows->filter(fn ($r) => (int) $r->n >= self::MIN_SHOWN)->values();
        $points = $this->points($shown->pluck('place_id')->map(fn ($v) => (string) $v)->all());
        $places = $shown->map(function ($r) use ($points) {
            $p = $points[(string) $r->place_id] ?? null;

            return ['name' => (string) $r->name, 'count' => (int) $r->n,
                // The middle of the place on a plain world sheet of 720 by 360: the place, never a person.
                'x' => $p ? round(($p[0] + 180) * 2, 1) : null, 'y' => $p ? round((90 - $p[1]) * 2, 1) : null];
        })->all();
        usort($places, fn ($a, $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);
        // The count of all is shown from MIN_SHOWN up. It names no place, so it tells nothing of a place that is left out.
        $inShown = array_sum(array_column($places, 'count'));

        return ['total' => $total >= self::MIN_SHOWN ? $total : 0, 'places' => $places, 'hidden' => $total > $inShown, 'max' => $places === [] ? 0 : max(array_column($places, 'count'))];
    }

    /** The requests leave with the site. */
    public function removeAll(string $siteId): void
    {
        if (self::ready()) {
            app(ToolkitPrint::class)->removeAll($siteId);
            DB::table('site_toolkit_requests')->where('site_id', $siteId)->delete();
        }
    }

    /**
     * The middle point of each place, as [east, north], read from the stored middle point of the
     * place row. Read only, for the ids given and no other row.
     *
     * @param  list<string>  $ids
     * @return array<string, array{0: float, 1: float}>
     */
    private function points(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        if (app()->bound('sites.toolkits.points')) {
            return (array) app('sites.toolkits.points')($ids);
        }
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return [];
        }

        return (array) rescue(function () use ($ids) {
            $out = [];
            foreach (DB::table('jurisdictions')->whereIn('id', $ids)->whereNotNull('centroid')->selectRaw('id, ST_X(centroid) as x, ST_Y(centroid) as y')->get() as $r) {
                $out[(string) $r->id] = [(float) $r->x, (float) $r->y];
            }

            return $out;
        }, [], false);
    }

    private function find(object $site, string $id, bool $hold = false): object
    {
        $r = self::ready() && Str::isUuid($id) ? DB::table('site_toolkit_requests')->where('site_id', $site->id)->where('id', strtolower($id))->when($hold, fn ($q) => $q->lockForUpdate())->first() : null;
        if ($r === null) {
            throw new SiteRefused(__('That request was not found.'));
        }

        return $r;
    }

    /** The code of the place of a request, or null. */
    private function placeCode(object $r): ?string
    {
        foreach ($r->place_id !== null ? $this->places() : [] as $p) {
            if ($p['id'] === (string) $r->place_id) {
                return $p['code'];
            }
        }

        return null;
    }

    /** @return list<array{label: string, value: string, part?: string}> */
    private function details(object $r): array
    {
        try {
            return json_decode(Crypt::decryptString((string) $r->details), true) ?: [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param  list<object>  $rows
     * @return list<array<string, mixed>>
     */
    private function rows(array $rows): array
    {
        $about = app(ToolkitPrint::class)->about(array_map(fn ($r) => (string) $r->id, $rows));

        return array_map(function ($r) use ($about) {
            $parcel = $about['parcels'][(string) $r->id] ?? $this->parcelGuess($r);

            return $this->row($r) + ['parcel' => $parcel, 'parcel_missing' => ToolkitParcel::missing($parcel), 'order' => $about['orders'][(string) $r->id] ?? null];
        }, $rows);
    }

    private function row(object $r): array
    {
        $tracking = '';
        if ($r->tracking !== null) {
            try {
                $tracking = Crypt::decryptString((string) $r->tracking);
            } catch (\Throwable) {
            }
        }

        return ['id' => (string) $r->id, 'place' => (string) ($r->place_name ?? ''), 'place_known' => $r->place_id !== null, 'state' => (string) $r->state,
            'next' => self::NEXT[(string) $r->state] ?? [], 'asked_at' => (string) $r->asked_at, 'source' => (string) $r->source,
            'details' => $this->details($r), 'tracking' => $tracking];
    }

    /** The day of an old row, or now when the list gives none. */
    private function when(string $text): Carbon
    {
        if ($text !== '') {
            try {
                $at = Carbon::parse($text, 'UTC');
                if ($at->year >= 2000 && $at->lessThanOrEqualTo(now())) {
                    return $at;
                }
            } catch (\Throwable) {
            }
        }

        return now();
    }
}
