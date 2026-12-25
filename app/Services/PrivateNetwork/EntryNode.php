<?php

namespace App\Services\PrivateNetwork;

use App\Models\FederationPeer;
use App\Services\Federation\FederationClient;
use App\Services\Federation\NearestNodeService;
use App\Services\Federation\NodeRecords;
use App\Services\Node\BundlePrograms;
use App\Services\Node\DirectPath;
use App\Services\Node\PublicAccess;
use App\Services\Node\RelayPlan;
use App\Services\Node\ResourceOffers;
use App\Services\Node\TlsSites;
use App\Services\Node\ZoneData;
use App\Services\Sites\SiteHosts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1112 - the way in through a linked box.
 *
 * A box that nobody can reach from outside asks a linked box that can be reached. The visitor opens the name of
 * the home box, and the name leads to the linked box. That box reads only the name in the opening of the
 * encrypted stream and passes the stream on over the private network. The home box opens it with its own
 * certificate. The linked box holds no key for it.
 *
 * The first half of this class is the home box: enter(), stopEntering(), keep(). The second half is the box that
 * carries: carry(), receive(), the files of its two programs. HAProxy ("entry-pass") reads the name, by the
 * same settings as the passer of the WireGuard relay (RelayPlan::streams). It cannot use the way out of the
 * client program, so a small script ("entry-way", docker/private-net/way.php) takes the stream from it.
 *
 * Methods that change something return null when they succeed, or one sentence that says why they did not.
 */
class EntryNode
{
    public const TABLE = 'node_network_entries';

    /** The program of the box that carries. */
    public const PROGRAM = 'entry';

    /** The first port of the script inside the box network. Each carried box has one. */
    private const FIRST_PORT = 20001;

    private const MAX_BOXES = 200;

    private const MAX_NAMES = 20;

    /** A box that did not ask for this many days is not carried any more. */
    private const FORGET_DAYS = 7;

    /** Seconds between two questions to a linked box about its open door. */
    private const ASK_EVERY = 3600;

    public function __construct(
        private readonly NetworkStore $store,
        private readonly PrivatePath $path,
        private readonly MeetingPoint $meeting,
        private readonly FederationClient $client,
        private readonly BundlePrograms $programs,
        private readonly TlsSites $sites,
    ) {}

    // ── The home box ─────────────────────────────────────────────────────────────────────────

    /** This box comes in through a linked box from now on. */
    public function enter(string $userId, string $serverId): ?string
    {
        if (! PrivatePath::ready()) {
            return __('This box needs a database update first.');
        }
        $serverId = strtolower($serverId);
        $links = $this->store->links();
        if (! isset($links[$serverId])) {
            return __('That box is not linked with this box.');
        }
        if ($this->store->row()->address === null) {
            return __('This box is not on the private network yet. Join it first, then try again.');
        }
        if ($this->names() === []) {
            return __('This box has no name with a certificate yet. Get the certificate first, on the page "Names and certificates".');
        }
        $door = $this->door($links[$serverId]);
        if (! $door['open']) {
            return __('That box lets no linked box come in through it. Ask its owner to switch it on.');
        }
        $old = $this->store->row()->way_server_id;
        if ($old !== null && $old !== $serverId && isset($links[$old])) {
            $this->tell($links[$old], ['type' => 'entry_end']);
        }
        // The meeting point must hear of it before the way opens, so the next minute says hello again.
        $this->store->write(['way_server_id' => $serverId, 'way_name' => (string) $links[$serverId]->name, 'way_host' => $door['host'], 'way_port' => $door['port'], 'way_state' => 'asked', 'way_dns' => null,
            'way_at' => null, 'hello_at' => null, 'updated_by' => $userId]);
        // Port 443 of this box opens the streams with the certificate of this box.
        return $this->programs->request(DirectPath::PROGRAM, 'start', $userId) ?? $this->writeNames();
    }

    /** This box does not come in through a linked box any more. */
    public function stopEntering(?string $userId = null): ?string
    {
        if (! PrivatePath::ready()) {
            return __('This box needs a database update first.');
        }
        $row = $this->store->row();
        if ($row->way_server_id === null) {
            return null;
        }
        $links = $this->store->links();
        if (isset($links[$row->way_server_id])) {
            // When that box is away it forgets this box by itself after some days, and its rules end at the meeting point now.
            $this->tell($links[$row->way_server_id], ['type' => 'entry_end']);
        }
        $this->store->write(['way_server_id' => null, 'way_name' => null, 'way_host' => null, 'way_port' => null, 'way_state' => null, 'way_dns' => null, 'way_at' => null, 'hello_at' => null]
            + ($userId === null ? [] : ['updated_by' => $userId]));

        return $this->writeNames();
    }

    /** Port 443 and the way in serve the same names. The list is written again when one of the two changed. */
    private function writeNames(): ?string
    {
        try {
            $this->sites->write();
        } catch (\Throwable $e) {
            report($e);
        }

        return null;
    }

    /**
     * The names this box answers with its own certificate. A name covers every name under it.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $names = array_values(array_unique(array_column($this->sites->served(), 'name')));

        // A name under another one of the list goes with it.
        return array_slice(array_values(array_filter($names, fn ($n) => array_filter($names, fn ($o) => $o !== $n && self::under($n, $o)) === [])), 0, self::MAX_NAMES);
    }

    /**
     * The work of each minute.
     *
     * @param  array<string, FederationPeer>  $links
     */
    public function keep(array $links): void
    {
        if (! PrivatePath::ready()) {
            return;
        }
        $row = $this->store->row();
        if ($row->way_server_id !== null) {
            $this->keepWay($row, $links);
        }
        // The ways in are asked for only while this box is on the network and has none of its own.
        if ($row->address !== null && $this->host() === null) {
            $asked = 0;
            foreach ($links as $peer) {
                if ($asked >= 3) {
                    break;
                }
                $asked += $this->askDoor($peer) ? 1 : 0;
            }
        }
        $this->keepCarrying($links);
    }

    private function keepWay(object $row, array $links): void
    {
        if (! isset($links[$row->way_server_id])) {
            // The link ended. The names still lead to that box, so the page says it.
            if ($row->way_state !== 'link_ended') {
                $this->store->write(['way_state' => 'link_ended', 'way_at' => now(), 'hello_at' => null]);
            }

            return;
        }
        if ($row->way_state === 'on' && $row->way_at !== null && Carbon::parse($row->way_at)->greaterThan(now()->subSeconds(290))) {
            return;
        }
        $names = $this->names();
        $answer = $names === [] ? null : $this->tell($links[$row->way_server_id], ['type' => 'entry', 'names' => $names]);
        $state = match (true) {
            $names === [] => 'no_names',
            $answer === null => 'no_answer',
            in_array($answer[1]['state'] ?? null, ['carried', 'closed', 'name_taken', 'not_on_network', 'refused', 'full'], true) => $answer[1]['state'] === 'carried' ? 'on' : $answer[1]['state'],
            default => 'closed',
        };
        $values = ['way_state' => $state];
        if ($state === 'on') {
            $values['way_at'] = now();
            $place = self::place($answer[1]);
            if ($place !== null && ($place['host'] !== $row->way_host || $place['port'] !== (int) $row->way_port)) {
                // That box has another name or port now. The records follow it.
                $values += ['way_host' => $place['host'], 'way_port' => $place['port'], 'way_dns' => null];
            }
        }
        $row = $this->store->write($values);
        if ($state === 'on' && $row->way_dns === null) {
            $this->records($row, $names);
        }
    }

    /** Points the names of this box at the box it comes in through, when this box may change them. Else the page shows the records to copy. */
    private function records(object $row, array $names): void
    {
        $records = array_map(fn ($n) => ['type' => self::recordType((string) $row->way_host), 'host' => $n, 'value' => (string) $row->way_host], $names);
        try {
            $ok = app(NodeRecords::class)->publish($records)['ok'];
        } catch (\Throwable $e) {
            report($e);
            $ok = false;
        }
        $this->store->write(['way_dns' => $ok ? 'made' : 'copy']);
    }

    private static function recordType(string $host): string
    {
        return filter_var($host, FILTER_VALIDATE_IP) === false ? 'CNAME' : 'A';
    }

    /** Asks a linked box whether it lets boxes in, at most once an hour. True when it was asked. */
    private function askDoor(FederationPeer $peer): bool
    {
        $id = strtolower((string) $peer->server_id);
        $at = $this->store->row()->doors[$id]['at'] ?? 0;
        if ($at > now()->getTimestamp() - self::ASK_EVERY) {
            return false;
        }
        $this->door($peer);

        return true;
    }

    /** @return array{open: bool, host: ?string, port: ?int, ms: ?int, at: int} what the box says now, written down */
    private function door(FederationPeer $peer): array
    {
        $since = hrtime(true);
        $answer = $this->tell($peer, ['type' => 'way']);
        $place = $answer !== null && $answer[0] === 200 && ($answer[1]['state'] ?? null) === 'open' ? self::place($answer[1]) : null;
        $door = ['open' => $place !== null, 'host' => $place['host'] ?? null, 'port' => $place['port'] ?? null,
            'ms' => $answer === null ? null : (int) round((hrtime(true) - $since) / 1e6), 'at' => now()->getTimestamp()];
        $doors = array_intersect_key($this->store->row()->doors, $this->store->links());
        $doors[strtolower((string) $peer->server_id)] = $door;
        $this->store->write(['doors' => $doors]);

        return $door;
    }

    /** @return array{host: string, port: int}|null */
    private static function place(array $in): ?array
    {
        $host = is_string($in['host'] ?? null) ? PublicAccess::host($in['host']) : null;
        $port = $in['port'] ?? null;
        if ($host === null || $host !== ($in['host'] ?? null) || ! is_int($port) || $port < 1 || $port > 65535
            || (filter_var($host, FILTER_VALIDATE_IP) !== false && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false)) {
            return null;
        }

        return ['host' => $host, 'port' => $port];
    }

    // ── The box that carries ─────────────────────────────────────────────────────────────────

    /** The name or address visitors reach this box at from outside, or null. A name behind a Cloudflare tunnel cannot carry a stream. */
    public function host(): ?string
    {
        $public = MeetingPoint::publicHostname();
        if ($public !== null) {
            return $public;
        }
        $row = app(PublicAccess::class)->row();
        if ($row !== null && $row->method === 'address' && ($host = PublicAccess::host((string) $row->public_host)) !== null) {
            return $host;
        }
        $mine = $this->store->row();
        if ($mine->serving && ($host = $this->meeting->host($mine)) !== null) {
            return $host;
        }
        $zone = app(ZoneData::class);

        return $zone->ipv4() === null ? null : $zone->origin();
    }

    /** The port visitors use on this box for the boxes it carries. */
    public function port(): int
    {
        return (int) config('private_network.entry_public_port') ?: (MeetingPoint::publicHostname() === null ? 443 : (int) config('private_network.entry_tls_port'));
    }

    public function carry(string $userId, bool $on): ?string
    {
        if (! PrivatePath::ready()) {
            return __('This box needs a database update first.');
        }
        if ($on && $this->host() === null) {
            return __('Nobody can reach this box from outside yet, so no other box can come in through it. Give this box a public address first.');
        }
        $this->store->write(['carries' => $on, 'updated_by' => $userId]);
        $this->writeNames();
        if (! $on) {
            return $this->programs->request(self::PROGRAM, 'stop', $userId);
        }
        $this->filesNow();
        if (MeetingPoint::publicHostname() === null) {
            $this->programs->request(DirectPath::PROGRAM, 'start', $userId);
        }

        return $this->programs->request(self::PROGRAM, 'start', $userId);
    }

    /** The owner stops one box, or lets it in again. */
    public function allow(string $userId, string $serverId, bool $on): ?string
    {
        if (! PrivatePath::ready() || DB::table(self::TABLE)->where('server_id', strtolower($serverId))->update(['status' => $on ? 'active' : 'refused', 'updated_at' => now()]) === 0) {
            return __('That box does not come in through this box.');
        }
        $this->store->write(['updated_by' => $userId]);
        $this->filesNow();

        return null;
    }

    /**
     * One message of a linked box.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        if (! PrivatePath::ready()) {
            return [200, ['state' => 'closed']];
        }
        $from = strtolower((string) $peer->server_id);
        if ($body['type'] === 'entry_end') {
            if (DB::table(self::TABLE)->where('server_id', $from)->where('status', 'active')->delete() > 0) {
                $this->filesNow();
            }

            return [200, ['state' => 'ended']];
        }
        $host = $this->store->row()->carries ? $this->host() : null;
        if ($host === null) {
            return [200, ['state' => 'closed']];
        }
        $here = ['host' => $host, 'port' => $this->port()];

        return $body['type'] === 'way' ? [200, ['state' => 'open'] + $here] : $this->takeEntry($peer, $from, $body, $here);
    }

    private function takeEntry(FederationPeer $peer, string $from, array $body, array $here): array
    {
        $names = is_array($body['names'] ?? null) ? array_values(array_unique($body['names'], SORT_REGULAR)) : [];
        if ($names === [] || count($names) > self::MAX_NAMES || array_filter($names, fn ($n) => ! is_string($n) || ! TlsSites::isName($n)) !== []) {
            return [422, ['state' => 'invalid']];
        }
        if ($this->path->confirmed($from) === null) {
            return [200, ['state' => 'not_on_network']];
        }

        return Cache::lock('private-network-entries', 20)->block(5, function () use ($peer, $from, $names, $here) {
            $row = DB::table(self::TABLE)->where('server_id', $from)->first();
            if ($row !== null && $row->status !== 'active') {
                return [200, ['state' => 'refused']];
            }
            if ($this->taken($from, $names)) {
                return [200, ['state' => 'name_taken']];
            }
            $values = ['name' => mb_substr((string) $peer->name, 0, 200), 'names' => json_encode($names), 'asked_at' => now(), 'updated_at' => now()];
            if ($row === null) {
                $used = DB::table(self::TABLE)->pluck('port')->map(fn ($p) => (int) $p)->all();
                $free = array_values(array_diff(range(self::FIRST_PORT, self::FIRST_PORT + self::MAX_BOXES - 1), $used));
                if ($free === []) {
                    return [200, ['state' => 'full']];
                }
                DB::table(self::TABLE)->insert($values + ['id' => (string) Str::uuid(), 'server_id' => $from, 'port' => $free[0], 'status' => 'active', 'created_at' => now()]);
            } else {
                DB::table(self::TABLE)->where('id', $row->id)->update($values);
            }
            $this->filesNow();

            return [200, ['state' => 'carried'] + $here];
        });
    }

    /**
     * Is one of the names a name of this box, of a site on it, or of another box it carries? A name takes every
     * name under it, so a name above another one is taken too. The name this box gave the box in its own
     * part of the name tree belongs to that box.
     */
    private function taken(string $from, array $names): bool
    {
        $zone = app(ZoneData::class);
        $origin = $zone->origin();
        $given = $theirs = [];
        foreach ($origin === null ? [] : $zone->children() as $child) {
            if (is_string($child['relative'] ?? null) && $child['state'] !== 'taken') {
                $name = $child['relative'].'.'.$origin;
                $child['server_id'] === $from ? $given[] = $name : $theirs[] = $name;
            }
        }
        $own = array_filter([...array_column($this->sites->served(), 'name'), $origin, MeetingPoint::publicHostname(), $this->meeting->host(), $this->host(), app(DirectPath::class)->name()]);
        foreach (DB::table(self::TABLE)->where('server_id', '!=', $from)->limit(self::MAX_BOXES)->get(['names']) as $other) {
            array_push($theirs, ...array_filter((array) json_decode((string) $other->names, true), 'is_string'));
        }
        array_push($theirs, ...array_keys(app(RelayPlan::class)->passthroughRoutes()));
        $theirs = array_diff($theirs, $given);
        if (Schema::hasTable('site_hosts')) {
            foreach ($names as $name) {
                if (DB::table('site_hosts')->where('state', 'verified')->where(fn ($q) => $q->where('host', $name)->orWhere('host', 'like', '%.'.$name))->exists() || app(SiteHosts::class)->certificateAllowed($name)) {
                    return true;
                }
            }
        }
        foreach ($names as $name) {
            $mine = array_filter($given, fn ($g) => self::under($name, $g)) !== [];
            foreach ($own as $o) {
                if (self::under($o, $name) || (! $mine && self::under($name, $o))) {
                    return true;
                }
            }
            foreach ($theirs as $o) {
                if (self::under($o, $name) || self::under($name, $o)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function under(string $name, string $above): bool
    {
        return $name === $above || str_ends_with($name, '.'.$above);
    }

    /** The boxes that are carried now, each with its address on the private network. @return list<object> */
    private function carried(): array
    {
        if (! PrivatePath::ready() || ! $this->store->row()->carries) {
            return [];
        }
        $out = [];
        foreach (DB::table(self::TABLE)->where('status', 'active')->orderBy('port')->limit(self::MAX_BOXES)->get() as $row) {
            $way = $this->path->confirmed((string) $row->server_id);
            if ($way !== null) {
                $row->to = parse_url($way, PHP_URL_HOST).':'.(int) config('private_network.entry_port');
                $row->names = array_values(array_filter((array) json_decode((string) $row->names, true), fn ($n) => is_string($n) && TlsSites::isName($n)));
                $out[] = $row;
            }
        }

        return $out;
    }

    /** Does this box carry the box with this name? The name tree of this box then points the name at this box (ZoneData). */
    public function carries(string $serverId, string $name): bool
    {
        foreach ($this->carried() as $row) {
            if ($row->server_id === strtolower($serverId)) {
                return array_filter($row->names, fn ($n) => self::under($name, $n)) !== [];
            }
        }

        return false;
    }

    /** @return array<string, string> name => the port of the script that takes its stream */
    public function routes(): array
    {
        $out = [];
        foreach ($this->carried() as $row) {
            foreach ($row->names as $name) {
                $out[$name] = 'entry-way:'.$row->port;
            }
        }
        ksort($out);

        return $out;
    }

    /** The ceilings of the relay offers hold here too. @return array<string, int> */
    public function ceilings(): array
    {
        $out = [];
        $offers = app(ResourceOffers::class);
        foreach ($this->carried() as $row) {
            foreach (DB::table('peer_links')->where('kind', 'community')->where('status', 'active')->where('peer_server_id', $row->server_id)->limit(5)->pluck('id') as $link) {
                $ceiling = $offers->relayCeiling((string) $link);
                if ($ceiling !== null) {
                    $out['entry-way:'.$row->port] = min($ceiling, $out['entry-way:'.$row->port] ?? $ceiling);
                }
            }
        }

        return $out;
    }

    /** The settings of the program that reads the names. It holds no certificate and no key. */
    public function passConfig(): string
    {
        $routes = $this->routes();
        $lines = ['# The way in for linked boxes (W-1112). This file is generated. It holds no secret.',
            '# It reads the name in the opening of a TLS stream and passes the stream on unopened.',
            // Without a ceiling the program keeps room for every connection the host allows, and its memory limit leaves little for the streams.
            'global', '    log stdout format raw local0 warning', '    maxconn 2000', '    hard-stop-after 60s', '',
            'defaults', '    log global', '    mode tcp', '    timeout connect 15s', '    timeout client 1h', '    timeout server 1h', '',
            ...RelayPlan::RESOLVERS, '', ...RelayPlan::streams('linked_boxes', $routes, $this->ceilings()), '',
            '# The names of this box itself. The address of the visitor goes along.', 'backend own_tls',
            // A public box answers its own names on port 443 with its own front. Nothing of it is behind this port.
            MeetingPoint::publicHostname() === null ? '    server own tlsproxy:7482 send-proxy-v2 resolvers box resolve-prefer ipv4 init-addr last,libc,none' : '    tcp-request content reject'];

        return implode("\n", $lines)."\n";
    }

    /** Writes the files of the two programs. They read them again by themselves. */
    public function writeFiles(): void
    {
        $dir = rtrim((string) config('private_network.entry_dir'), '/\\');
        MeetingPoint::folder($dir);
        $ways = ['ways' => array_map(fn ($r) => ['port' => (int) $r->port, 'to' => $r->to], $this->carried())];
        foreach (['ways.json' => (string) json_encode($ways, JSON_UNESCAPED_SLASHES), 'pass.cfg' => $this->passConfig()] as $name => $text) {
            if (! is_file($dir.'/'.$name) || (string) @file_get_contents($dir.'/'.$name) !== $text) {
                MeetingPoint::put($dir.'/'.$name, $text, 0644);
            }
        }
    }

    private function keepCarrying(array $links): void
    {
        $gone = DB::table(self::TABLE)->where(fn ($q) => $q->whereNotIn('server_id', array_keys($links) ?: [$this->store->serverId()])->orWhere(fn ($o) => $o->where('status', 'active')->where('asked_at', '<', now()->subDays(self::FORGET_DAYS))))->delete();
        if ($this->store->row()->carries || $gone > 0) {
            $this->giveBack();
            $this->filesNow();
        }
    }

    /**
     * A name that belongs to this box or to a site on it NOW is not passed on any more, also when the linked box
     * had it first. Without this the linked box would get the streams of the new site, and could even get a
     * certificate for its name.
     */
    private function giveBack(): void
    {
        foreach (DB::table(self::TABLE)->where('status', 'active')->orderBy('port')->limit(self::MAX_BOXES)->get(['id', 'server_id', 'names']) as $row) {
            $names = array_values(array_filter((array) json_decode((string) $row->names, true), 'is_string'));
            $kept = array_values(array_filter($names, fn ($n) => ! $this->taken((string) $row->server_id, [$n])));
            if ($kept !== $names) {
                DB::table(self::TABLE)->where('id', $row->id)->update(['names' => json_encode($kept), 'updated_at' => now()]);
            }
        }
    }

    /** Writes the files now. When that fails the next minute does it, so a choice that is saved is not answered with a fault. */
    private function filesNow(): void
    {
        try {
            $this->writeFiles();
        } catch (\RuntimeException $e) {
            report($e);
        }
    }

    // ── What the page and the assistant show ─────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function state(): array
    {
        if (! PrivatePath::ready()) {
            return ['ready' => false, 'way' => null, 'doors' => [], 'near' => [], 'carries' => false, 'host' => null, 'carried' => []];
        }
        $row = $this->store->row();
        $links = $this->store->links();
        $names = $this->names();
        $near = $this->near();
        $km = array_column($near, 'km', 'id');
        $doors = [];
        foreach ($links as $id => $peer) {
            $door = $row->doors[$id] ?? null;
            if ($door !== null && $door['open']) {
                $doors[] = ['id' => $id, 'name' => (string) $peer->name, 'ms' => $door['ms'], 'km' => $km[$id] ?? null];
            }
        }
        // The nearest one first: by the distance on the map when it is known, then by the time of its answer.
        usort($doors, fn ($a, $b) => [$a['km'] ?? INF, $a['ms'] ?? INF] <=> [$b['km'] ?? INF, $b['ms'] ?? INF]);
        $carried = [];
        foreach (DB::table(self::TABLE)->orderBy('port')->limit(self::MAX_BOXES)->get() as $e) {
            $carried[] = ['id' => (string) $e->server_id, 'name' => (string) $e->name, 'names' => (array) json_decode((string) $e->names, true), 'allowed' => $e->status === 'active',
                'on' => $e->status === 'active' && $this->path->confirmed((string) $e->server_id) !== null];
        }
        $program = $this->programs->ready() ? $this->programs->health(self::PROGRAM) : ['state' => 'unknown', 'waiting' => null];

        return [
            'ready' => true, 'names' => $names,
            'way' => $row->way_server_id === null ? null : ['id' => $row->way_server_id, 'name' => $row->way_name, 'state' => $row->way_state, 'dns' => $row->way_dns,
                'urls' => array_map(fn ($n) => 'https://'.$n.((int) $row->way_port === 443 ? '' : ':'.$row->way_port), $names),
                'records' => array_map(fn ($n) => ['type' => self::recordType((string) $row->way_host), 'host' => $n, 'value' => (string) $row->way_host], $names)],
            // A box with a public address of its own needs no other box.
            'needed' => $this->host() === null, 'doors' => $doors,
            'near' => array_slice(array_values(array_filter($near, fn ($n) => ! isset($links[$n['id']]))), 0, 3),
            'carries' => $row->carries, 'host' => $this->host(), 'port' => $this->port(), 'forward' => MeetingPoint::publicHostname() === null ? (int) config('private_network.entry_tls_port') : null,
            'program' => ['state' => $program['state'], 'waiting' => $program['waiting'] !== null], 'carried' => $carried,
        ];
    }

    /**
     * The boxes in the public directory, the nearest first, from the place of this box. It is kept for a day.
     *
     * @return list<array{id: string, name: string, url: string, km: float}>
     */
    private function near(): array
    {
        return Cache::remember('private-network-near', 86400, fn () => rescue(function () {
            $self = $this->store->serverId();
            $place = DB::table('directory_entries')->where('server_id', $self)->whereNull('deleted_at')->value('jurisdiction_id')
                ?? DB::table('residency_confirmations')->where('user_id', $this->store->row()->updated_by)->where('is_active', true)->orderByRaw('CASE WHEN depth IS NULL THEN 1 ELSE 0 END')->orderBy('depth')->value('jurisdiction_id');
            $out = [];
            foreach ($place === null ? [] : app(NearestNodeService::class)->nearestToJurisdiction((string) $place, 10) as $n) {
                $id = strtolower($n['server_id']);
                if ($id !== $self && str_starts_with($n['url'], 'https://')) {
                    $out[$id] ??= ['id' => $id, 'name' => (string) parse_url($n['url'], PHP_URL_HOST), 'url' => $n['url'], 'km' => $n['distance_km']];
                }
            }

            return array_values($out);
        }, [], false));
    }

    /** One signed message to a linked box: the HTTP status and the answer, or null when it was not reached. @return array{0: int, 1: array<string, mixed>}|null */
    public function tell(FederationPeer $peer, array $payload): ?array
    {
        try {
            $r = $this->client->post((string) $peer->url, PrivateNetwork::WIRE_PATH, $payload, 10);
            $body = $r->json();

            return [$r->status(), is_array($body) ? $body : []];
        } catch (\Throwable) {
            return null;
        }
    }
}
