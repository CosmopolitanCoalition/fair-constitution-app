<?php

namespace App\Services\Node;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * W-0497 - the DNS zone of this node.
 *
 * The community tree is the DNS tree. This node holds the zone for its own name in the tree
 * (ReachDocument::treeName). The zone has four groups of records:
 *
 *   self     the address records of this box and its name server
 *   service  the service records the operator switched on
 *   child    one delegation for each box whose community join request this node approved
 *   relay    the public address of this box for each box it relays for
 *   tree     the address of this box for every place below its name that no other box holds
 *
 * The child and relay groups are built from the approved links and the live relays every time
 * the zone is read. A record appears when the link is approved and is gone when the link ends.
 *
 * This class makes the zone as data, as a standard zone file, and as a file for a resolver
 * inside the home. It starts no DNS server. The operator's own DNS server reads the file.
 */
class ZoneData
{
    /**
     * The service records an operator can switch on. Each is a way that outside software finds
     * this box. Switching one on publishes the record only. The service itself must run on the box.
     */
    public const SERVICES = ['mail', 'mail_apps', 'calls', 'chat', 'turn', 'live', 'calendar', 'contacts'];

    public const INTERNAL_FORMATS = ['hosts', 'dnsmasq', 'unbound'];

    /** Where the export command writes its files, under the storage folder of the app. */
    public const EXPORT_DIR = 'app/zone';

    public const COMMANDS = [
        'export' => 'docker compose exec app php artisan node:zone-export',
        'internal' => 'docker compose exec app php artisan node:zone-export --internal --format=dnsmasq',
    ];

    private const TTL_MIN = 60;

    private const TTL_MAX = 86400;

    /** Names this box uses for itself in its zone. A box below this one cannot hold one of them. */
    private const OWN_LABELS = ['ns', 'mail', 'turn', 'live'];

    private bool $isReady = false;

    public function __construct(private readonly ReachDocument $reach) {}

    /** True when this node holds the zone table. A box before its database update has none. */
    public function ready(): bool
    {
        return $this->isReady = $this->isReady || Schema::hasTable('node_zone');
    }

    public function row(): ?object
    {
        return $this->ready() ? DB::table('node_zone')->orderBy('created_at')->first() : null;
    }

    /** The tree name of this box, or null when the operator has not set one. */
    public function name(): ?string
    {
        return $this->reach->treeName();
    }

    /**
     * The full DNS name of the zone: the tree name with the mesh root after it. A tree name that
     * already ends with the root is used as it is. Null when this box has no tree name.
     */
    public function origin(?string $root = null): ?string
    {
        $name = $this->name();
        if ($name === null) {
            return null;
        }
        $root = ReachDocument::normalizeName($root ?? $this->meshRoot());
        if ($root === null || $name === $root || str_ends_with($name, '.'.$root)) {
            return $name;
        }

        return $name.'.'.$root;
    }

    /** The first mesh root of this node, or null when none is set. */
    public function meshRoot(): ?string
    {
        $roots = (array) config('cga.reach.mesh_roots', []);

        return isset($roots[0]) && is_string($roots[0]) && $roots[0] !== '' ? $roots[0] : null;
    }

    /** The public IPv4 address of this box: the saved one, or the public address of the Reach page when it is a number. */
    public function ipv4(): ?string
    {
        $row = $this->row();
        $saved = self::ip($row->ipv4 ?? null, 4);
        if ($saved !== null) {
            return $saved;
        }
        if (! Schema::hasTable('node_public_access')) {
            return null;
        }

        return self::ip(DB::table('node_public_access')->orderByDesc('created_at')->value('public_host'), 4);
    }

    public function ipv6(): ?string
    {
        return self::ip($this->row()->ipv6 ?? null, 6);
    }

    /**
     * Saves the addresses, the service switches and the child addresses. Only the keys that are
     * given change.
     *
     * @param  array<string, mixed>  $d
     */
    public function save(string $userId, array $d): void
    {
        $values = ['updated_by' => $userId, 'updated_at' => now()];

        foreach (['ipv4' => 4, 'ipv6' => 6, 'lan_ipv4' => 4] as $key => $family) {
            if (! array_key_exists($key, $d)) {
                continue;
            }
            $text = trim((string) ($d[$key] ?? ''));
            $clean = self::ip($text, $family);
            if ($text !== '' && $clean === null) {
                throw ValidationException::withMessages([$key => __('That is not a valid address.')]);
            }
            $values[$key] = $clean;
        }
        if (array_key_exists('services', $d)) {
            $chosen = array_filter(is_array($d['services']) ? $d['services'] : [], 'is_string');
            $values['services'] = json_encode(array_values(array_intersect(self::SERVICES, $chosen)));
        }
        if (array_key_exists('ttl', $d) && $d['ttl'] !== null && $d['ttl'] !== '') {
            $values['ttl'] = max(self::TTL_MIN, min(self::TTL_MAX, (int) $d['ttl']));
        }
        if (array_key_exists('child_addresses', $d)) {
            $kept = [];
            foreach (is_array($d['child_addresses']) ? $d['child_addresses'] : [] as $serverId => $address) {
                $text = trim((string) $address);
                if ($text === '') {
                    continue;
                }
                $clean = self::ip($text, 4) ?? self::ip($text, 6);
                if (! Str::isUuid((string) $serverId) || $clean === null) {
                    throw ValidationException::withMessages(['child_addresses' => __('That is not a valid address.')]);
                }
                $kept[strtolower((string) $serverId)] = $clean;
            }
            $values['child_addresses'] = json_encode($kept);
        }

        $this->write($values);
    }

    /**
     * Writes values to the one zone row. Makes the row when the node has none.
     *
     * @param  array<string, mixed>  $values
     */
    public function write(array $values): void
    {
        $values += ['updated_at' => now()];
        $row = $this->row();
        if ($row) {
            DB::table('node_zone')->where('id', $row->id)->update($values);
        } else {
            DB::table('node_zone')->insert($values + ['id' => (string) Str::uuid(), 'created_at' => now()]);
        }
    }

    /**
     * The service records that are on.
     *
     * @return list<string>
     */
    public function servicesOn(): array
    {
        $raw = $this->row()->services ?? null;
        $list = is_string($raw) ? json_decode($raw, true) : $raw;

        return array_values(array_intersect(self::SERVICES, array_filter(is_array($list) ? $list : [], 'is_string')));
    }

    /**
     * The boxes below this one: every box whose community join request this node approved and
     * whose link is active. `state` says what the zone does for it:
     *
     *   delegated      the zone hands the child's name to the child's own name server
     *   relayed        this box relays for the child, so the child's name points at this box
     *   needs_address  the child's name server sits under the child's own name and no address is saved for it
     *   no_name        the child has not published a tree name, or this box has none
     *   outside        the child's name is not below the name of this box
     *   taken          the name is one this box uses for itself, or a box with an older link holds it or a name above or below it
     *
     * @return list<array<string, mixed>>
     */
    public function children(): array
    {
        if (! Schema::hasTable('peer_links')) {
            return [];
        }
        $self = $this->name();
        $origin = $this->origin();
        $pinned = $this->reach->pinnedPeers();
        $relays = $this->liveRelays();
        $saved = $this->childAddresses();

        // One community link per box. The list is capped: one zone file names at most this many children.
        $links = DB::table('peer_links')->where('direction', 'incoming')->where('kind', 'community')->where('status', 'active')
            ->whereNotNull('peer_server_id')->orderBy('created_at')->orderBy('id')->limit(2000)->get();

        $out = [];
        $seen = [];
        // The names that boxes with older links hold. Each box states its own name, so the oldest link keeps a name.
        $held = [];
        foreach ($links as $link) {
            $server = strtolower((string) $link->peer_server_id);
            if (isset($seen[$server])) {
                continue;
            }
            $seen[$server] = true;
            $peer = $pinned[$server] ?? null;
            $relay = $relays[(string) $link->wire_id] ?? null;
            $name = $peer['name'] ?? null;
            if ($relay !== null && ReachDocument::normalizeName($relay->relayed_name ?? null) !== null) {
                $name = ReachDocument::normalizeName($relay->relayed_name);
            }
            $child = [
                'link_id' => (string) $link->id, 'wire_id' => (string) $link->wire_id, 'server_id' => $server,
                'label' => (string) ($link->peer_name ?: $link->requester_name), 'name' => $name,
                'relative' => null, 'state' => 'no_name', 'server' => null, 'address' => null, 'saved_address' => $saved[$server] ?? null,
            ];

            if ($self === null || $name === null) {
                $out[] = $child;

                continue;
            }
            if ($name === $self || ! str_ends_with($name, '.'.$self)) {
                $out[] = ['state' => 'outside'] + $child;

                continue;
            }
            $child['relative'] = substr($name, 0, -strlen('.'.$self));
            if (self::nameTaken($child['relative'], $held)) {
                $out[] = ['state' => 'taken'] + $child;

                continue;
            }
            $held[] = $child['relative'];
            // W-1112: a box that comes in through this box over the private network is passed on the same way.
            if ($relay !== null || app(\App\Services\PrivateNetwork\EntryNode::class)->carries($server, $child['relative'].'.'.$origin)) {
                $out[] = ['state' => 'relayed'] + $child;

                continue;
            }

            $host = $this->hostOf($peer);
            $address = ($saved[$server] ?? null) ?? ($host !== null ? (self::ip($host, 4) ?? self::ip($host, 6)) : null);
            $childFqdn = $child['relative'].'.'.$origin;
            if ($address !== null) {
                // The name server of the child sits under the child's name. The zone carries its address.
                $out[] = ['state' => 'delegated', 'server' => 'ns.'.$child['relative'], 'address' => $address] + $child;
            } elseif ($host !== null && $host !== $childFqdn && ! str_ends_with($host, '.'.$childFqdn) && $host !== $name && ! str_ends_with($host, '.'.$name)) {
                // The child is served from a name outside its own zone. The zone points at that name.
                $out[] = ['state' => 'delegated', 'server' => $host.'.'] + $child;
            } else {
                $out[] = ['state' => 'needs_address'] + $child;
            }
        }

        return $out;
    }

    /**
     * Every record of the zone. `name` is relative to the zone, and "@" is the zone itself.
     * `group` is self, service, child, relay or tree. `about` names the service or the child.
     *
     * @return list<array{name: string, type: string, value: string, group: string, about: string|null}>
     */
    public function records(): array
    {
        if ($this->name() === null) {
            return [];
        }
        $v4 = $this->ipv4();
        $v6 = $this->ipv6();
        $out = [];
        $add = function (string $name, string $type, string $value, string $group, ?string $about = null) use (&$out) {
            $out[] = ['name' => $name, 'type' => $type, 'value' => $value, 'group' => $group, 'about' => $about];
        };
        // The address records of one name: this box.
        $here = function (string $name, string $group, ?string $about = null) use ($add, $v4, $v6) {
            if ($v4 !== null) {
                $add($name, 'A', $v4, $group, $about);
            }
            if ($v6 !== null) {
                $add($name, 'AAAA', $v6, $group, $about);
            }
        };

        $add('@', 'NS', 'ns', 'self');
        $here('ns', 'self');
        $here('@', 'self');

        foreach ($this->servicesOn() as $service) {
            switch ($service) {
                case 'mail':
                    // W-0501: when another box or a relay service takes the mail of this box, its hosts stand here.
                    $way = rescue(fn () => app(\App\Services\NodeMail\MailWay::class), null, false);
                    $others = $way?->mxHosts();
                    $spf = '"'.($way?->spf() ?? 'v=spf1 mx -all').'"';
                    $mx = function (string $at) use ($add, $others, $service) {
                        foreach ($others ?? ['mail'] as $i => $host) {
                            $add($at, 'MX', (10 * ($i + 1)).' '.$host.($others === null ? '' : '.'), 'service', $service);
                        }
                    };
                    $mx('@');
                    $here('mail', 'service', $service);
                    $add('@', 'TXT', $spf, 'service', $service);
                    $add('_dmarc', 'TXT', '"v=DMARC1; p=quarantine"', 'service', $service);
                    // Lane node-mail (W-0501): the public half of the mail signing key of this zone, once one is made.
                    $dkim = rescue(fn () => app(\App\Services\NodeMail\NodeMailKeys::class)->record((string) $this->origin()), null, false);
                    if (is_array($dkim)) {
                        $add($dkim['host'], 'TXT', implode(' ', array_map(fn ($p) => '"'.$p.'"', $dkim['pieces'])), 'service', $service);
                    }
                    // W-0501: a household or an organization with a name here has mail addresses under its own name.
                    // A name with a record of its own is no longer covered by "*", so it gets its address records too.
                    foreach ($this->groupNames() as $label) {
                        $here($label, 'service', $service);
                        $here('*.'.$label, 'service', $service);
                        $mx($label);
                        $add($label, 'TXT', $spf, 'service', $service);
                        $add('_dmarc.'.$label, 'TXT', '"v=DMARC1; p=quarantine"', 'service', $service);
                    }
                    break;
                case 'mail_apps':
                    $add('_imaps._tcp', 'SRV', '0 1 993 mail', 'service', $service);
                    if (! in_array('mail', $this->servicesOn(), true)) {
                        $here('mail', 'service', $service);
                    }
                    break;
                case 'calls':
                    $add('_sips._tcp', 'SRV', '0 1 5061 @', 'service', $service);
                    $add('@', 'NAPTR', '10 50 "s" "SIPS+D2T" "" _sips._tcp', 'service', $service);
                    break;
                case 'chat':
                    $add('_matrix-fed._tcp', 'SRV', '0 10 443 @', 'service', $service);
                    break;
                case 'turn':
                    $here('turn', 'service', $service);
                    $add('_turns._tcp', 'SRV', '0 1 5349 turn', 'service', $service);
                    break;
                case 'live':
                    $here('live', 'service', $service);
                    break;
                case 'calendar':
                    $add('_caldavs._tcp', 'SRV', '0 1 443 @', 'service', $service);
                    break;
                case 'contacts':
                    $add('_carddavs._tcp', 'SRV', '0 1 443 @', 'service', $service);
                    break;
            }
        }

        foreach ($this->children() as $child) {
            if ($child['state'] === 'delegated') {
                $add($child['relative'], 'NS', (string) $child['server'], 'child', $child['name']);
                if ($child['address'] !== null) {
                    $add((string) $child['server'], str_contains((string) $child['address'], ':') ? 'AAAA' : 'A', (string) $child['address'], 'child', $child['name']);
                }
            } elseif ($child['state'] === 'relayed') {
                // The relayed box cannot be reached, so its name and the names under it point at this box.
                $here($child['relative'], 'relay', $child['name']);
                $here('*.'.$child['relative'], 'relay', $child['name']);
            }
        }

        // A box serves every place below its name that no child box holds (the rule of BoxResolver).
        // The name of such a place answers with this box. A delegation or a relay above is more exact and wins.
        $here('*', 'tree');

        return $out;
    }

    /**
     * The names of the households and organizations directly under this box, without a name that a box
     * below this one holds. NodeMailDomains::all() takes mail for the same names.
     *
     * @return list<string>
     */
    private function groupNames(): array
    {
        if (! Schema::hasTable('addresses')) {
            return [];
        }
        $held = array_values(array_filter(array_column($this->children(), 'relative')));

        return DB::table('addresses')->where('zone', $this->name())->where('sub', '')->whereIn('owner_type', ['household', 'organization'])
            ->orderBy('local')->limit(500)->pluck('local')->map(fn ($v) => (string) $v)
            ->reject(fn ($label) => self::nameTaken($label, $held))->unique()->values()->all();
    }

    /**
     * The zone number. A resolver takes a zone again only when this number rises. It is the time
     * of the last change to the zone row, to a community link or to a relay.
     */
    public function serial(): int
    {
        $latest = [];
        if ($this->ready()) {
            $latest[] = DB::table('node_zone')->max('updated_at');
        }
        if (Schema::hasTable('peer_links')) {
            $latest[] = DB::table('peer_links')->where('direction', 'incoming')->where('kind', 'community')->max('updated_at');
        }
        if (Schema::hasTable('node_relays')) {
            $latest[] = DB::table('node_relays')->where('role', 'relay')->max('updated_at');
        }
        // The name and the address of a child come from its peer row. The name of this box comes from the node settings.
        foreach (['federation_peers', 'instance_settings', 'node_public_access'] as $table) {
            if (Schema::hasTable($table)) {
                $latest[] = DB::table($table)->max('updated_at');
            }
        }
        // The households and organizations with a name here have mail records in the zone.
        if ($this->name() !== null && Schema::hasTable('addresses')) {
            $latest[] = DB::table('addresses')->where('zone', $this->name())->whereIn('owner_type', ['household', 'organization'])->max('updated_at');
        }
        $serial = 1;
        foreach ($latest as $at) {
            if ($at !== null && $at !== '') {
                try {
                    $serial = max($serial, Carbon::parse($at)->timestamp);
                } catch (\Throwable) {
                    // A date that cannot be read does not raise the number.
                }
            }
        }

        return $serial;
    }

    public function ttl(): int
    {
        return max(self::TTL_MIN, min(self::TTL_MAX, (int) ($this->row()->ttl ?? 3600)));
    }

    /**
     * The zone as a standard zone file (RFC 1035 master file). Null when this box has no tree name.
     * With $root the file is written for another mesh root, for a domain that is an alias of the first.
     */
    public function zoneFile(?string $root = null): ?string
    {
        $origin = $this->origin($root);
        if ($origin === null) {
            return null;
        }
        $ttl = $this->ttl();
        $lines = [
            '; Zone of '.$origin.'. This file is generated. Make changes on the page "Names of this box".',
            '$ORIGIN '.$origin.'.',
            '$TTL '.$ttl,
            sprintf('@ IN SOA ns.%s. hostmaster.%s. ( %d 3600 900 1209600 300 )', $origin, $origin, $this->serial()),
        ];
        if ($this->ipv4() === null && $this->ipv6() === null) {
            $lines[] = '; '.__('This box has no public address saved. The zone has no address records yet.');
        }
        $titles = ['self' => __('This box'), 'service' => __('Services'), 'child' => __('Boxes below this one'), 'relay' => __('Boxes this box relays for'), 'tree' => __('Places below this box that no other box holds')];
        $group = null;
        foreach ($this->records() as $record) {
            if ($record['group'] !== $group) {
                $group = $record['group'];
                $lines[] = '';
                $lines[] = '; '.$titles[$group];
            }
            $lines[] = sprintf('%s IN %s %s', $record['name'], $record['type'], $record['value']);
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * The same names for a resolver inside the home. Every name of this box answers with the
     * address of the box inside the home. A child with its own name server is handed to that
     * server. Null when the box has no tree name or no home address.
     */
    public function internalFile(string $format = 'hosts', ?string $root = null): ?string
    {
        $origin = $this->origin($root);
        $lan = self::ip($this->row()->lan_ipv4 ?? null, 4);
        if ($origin === null || $lan === null || ! in_array($format, self::INTERNAL_FORMATS, true)) {
            return null;
        }

        // Names that answer with the home address of this box.
        $names = [$origin];
        foreach ($this->records() as $record) {
            if (in_array($record['group'], ['self', 'service', 'relay'], true) && in_array($record['type'], ['A', 'AAAA'], true)
                && $record['name'] !== '@' && ! str_starts_with($record['name'], '*')) {
                $names[] = $record['name'].'.'.$origin;
            }
        }
        $names = array_values(array_unique($names));
        // Children with their own name server at a known address.
        $forwards = [];
        foreach ($this->children() as $child) {
            if ($child['state'] === 'delegated' && $child['address'] !== null) {
                $forwards[$child['relative'].'.'.$origin] = (string) $child['address'];
            }
        }

        $lines = ['# Names of '.$origin.' for a resolver inside the home. This file is generated.'];
        if ($format === 'hosts') {
            $lines[] = $lan.' '.implode(' ', $names);
            foreach ($forwards as $name => $address) {
                $lines[] = $address.' '.$name;
            }
        } elseif ($format === 'dnsmasq') {
            // The first line covers the zone and every name under it. The server lines are more exact, so they win for a child.
            $lines[] = 'address=/'.$origin.'/'.$lan;
            foreach ($forwards as $name => $address) {
                $lines[] = 'server=/'.$name.'/'.$address;
            }
        } else {
            $lines[] = 'server:';
            $lines[] = '    local-zone: "'.$origin.'." transparent';
            foreach ($names as $name) {
                $lines[] = '    local-data: "'.$name.'. IN A '.$lan.'"';
            }
            foreach ($forwards as $name => $address) {
                $lines[] = 'stub-zone:';
                $lines[] = '    name: "'.$name.'."';
                $lines[] = '    stub-addr: '.$address;
            }
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * What the page shows.
     *
     * @return array<string, mixed>
     */
    public function state(bool $canManage): array
    {
        $row = $this->row();
        $children = array_map(fn (array $c) => [
            'server_id' => $c['server_id'], 'label' => $c['label'], 'name' => $c['name'], 'state' => $c['state'],
            'server' => $c['server'], 'address' => $c['address'], 'saved_address' => $c['saved_address'],
        ], $this->children());

        return [
            'ready' => $this->ready(),
            'can_manage' => $canManage,
            'name' => $this->name(),
            'origin' => $this->origin(),
            'ipv4' => $this->ipv4(),
            // The address the operator saved. `ipv4` can also come from the Reach page.
            'ipv4_saved' => self::ip($row->ipv4 ?? null, 4),
            'ipv6' => $this->ipv6(),
            'lan_ipv4' => self::ip($row->lan_ipv4 ?? null, 4),
            'ttl' => $this->ttl(),
            'services' => self::SERVICES,
            'services_on' => $this->servicesOn(),
            'children' => $children,
            'records' => $this->records(),
            'zone_file' => $this->zoneFile(),
            'export_dir' => 'storage/'.self::EXPORT_DIR,
            'commands' => self::COMMANDS,
        ];
    }

    /**
     * Lane join (W-0780, design S3.5): a suggestion for the name of this box in the community tree,
     * for example home.riverside.example. Reads only, a few bounded rows:
     *
     *   1. a community box this box is linked to: its tree name is the place above this box;
     *   2. else the home place of the person ($userId): the place and up to two places above it,
     *      from the place tree, with the mesh root after them;
     *   3. else the mesh root alone.
     *
     * The first label is the box name in letters and numbers ('home' when it has none). Null when
     * no valid name can be made. The zone stays data and files; nothing is saved here.
     */
    public function suggestName(?string $userId = null): ?string
    {
        $label = $this->ownLabel();
        $root = ReachDocument::normalizeName($this->meshRoot());
        // A linked community box already names its full place in the tree.
        $parent = $this->linkedCommunityName();
        if ($parent === null) {
            $place = $this->placeChain($userId);
            $parent = $place === null ? $root : ($root === null || str_ends_with($place, '.'.$root) ? $place : $place.'.'.$root);
        }
        $name = $parent === null ? $label : $label.'.'.$parent;

        return ReachDocument::normalizeName($name);
    }

    /** The first label of a suggested name: the box name as one label, or 'home'. */
    private function ownLabel(): string
    {
        try {
            $name = Schema::hasTable('instance_settings') ? (string) DB::table('instance_settings')->whereNull('deleted_at')->value('instance_name') : '';
        } catch (\Throwable) {
            $name = '';
        }
        $slug = trim(substr(Str::slug($name), 0, 40), '-');

        return ReachDocument::normalizeName($slug) !== null && ! str_contains($slug, '.') && $slug !== '' ? $slug : 'home';
    }

    /** The tree name of the newest community box this box has an active link to, or null. */
    private function linkedCommunityName(): ?string
    {
        try {
            if (! Schema::hasTable('peer_links')) {
                return null;
            }
            $servers = DB::table('peer_links')->where('kind', 'community')->where('direction', 'outgoing')->where('status', 'active')
                ->whereNotNull('peer_server_id')->orderByDesc('created_at')->limit(5)->pluck('peer_server_id')->map(fn ($v) => strtolower((string) $v))->all();
        } catch (\Throwable) {
            return null;
        }
        if ($servers === []) {
            return null;
        }
        $peers = $this->reach->pinnedPeers();
        foreach ($servers as $server) {
            foreach ($peers as $id => $peer) {
                if (strtolower((string) $id) === $server && $peer['name'] !== null) {
                    return $peer['name'];
                }
            }
        }

        return null;
    }

    /** The home place of the person and up to two places above it, as tree labels, or null. */
    private function placeChain(?string $userId): ?string
    {
        if ($userId === null || $userId === '') {
            return null;
        }
        try {
            if (! Schema::hasTable('residency_confirmations') || ! Schema::hasTable('jurisdictions')) {
                return null;
            }
            // The ancestor sweep writes one row per level with the same time. Depth 0 is the
            // declared home place; a row with no depth comes last.
            $id = DB::table('residency_confirmations')->where('user_id', $userId)->where('is_active', true)
                ->orderByRaw('CASE WHEN depth IS NULL THEN 1 ELSE 0 END')->orderBy('depth')
                ->orderByDesc('confirmed_at')->value('jurisdiction_id');
            $labels = [];
            // Up the place tree, one row at a time, at most a few rows. The planet at the top is left out.
            for ($i = 0; $id !== null && $i < 6 && count($labels) < 3; $i++) {
                $row = DB::table('jurisdictions')->where('id', $id)->first(['name', 'parent_id']);
                if ($row === null || $row->parent_id === null) {
                    break;
                }
                $slug = trim(substr(Str::slug((string) $row->name), 0, 40), '-');
                if ($slug !== '' && ReachDocument::normalizeName($slug) !== null) {
                    $labels[] = $slug;
                }
                $id = $row->parent_id;
            }
        } catch (\Throwable) {
            return null;
        }

        return $labels === [] ? null : implode('.', $labels);
    }

    /** A valid IPv4 (family 4) or IPv6 (family 6) address as text, or null. */
    public static function ip(mixed $value, int $family): ?string
    {
        $text = is_string($value) ? strtolower(trim($value)) : '';
        if ($text === '') {
            return null;
        }
        $flag = $family === 6 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4;

        return filter_var($text, FILTER_VALIDATE_IP, $flag) !== false ? $text : null;
    }

    /**
     * True when a box cannot hold this name below this box: the first place of the name is one
     * this box uses for itself, or the name is the same as, above or below a name that is held.
     *
     * @param  list<string>  $held
     */
    private static function nameTaken(string $relative, array $held): bool
    {
        $labels = explode('.', $relative);
        if (in_array(end($labels), self::OWN_LABELS, true)) {
            return true;
        }
        foreach ($held as $other) {
            if ($other === $relative || str_ends_with($relative, '.'.$other) || str_ends_with($other, '.'.$relative)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The relays this box serves that are live: the relay is active and its link is active.
     * Keyed by the wire_id of the link.
     *
     * @return array<string, object>
     */
    private function liveRelays(): array
    {
        if (! Schema::hasTable('node_relays')) {
            return [];
        }
        $out = [];
        foreach (DB::table('node_relays')->where('role', 'relay')->where('status', 'active')->limit(2000)->get() as $relay) {
            $out[(string) $relay->wire_id] = $relay;
        }

        return $out;
    }

    /** @return array<string, string> box id => saved address of that child's name server */
    private function childAddresses(): array
    {
        $raw = $this->row()->child_addresses ?? null;
        $list = is_string($raw) ? json_decode($raw, true) : $raw;
        $out = [];
        foreach (is_array($list) ? $list : [] as $serverId => $address) {
            $clean = self::ip($address, 4) ?? self::ip($address, 6);
            if ($clean !== null) {
                $out[strtolower((string) $serverId)] = $clean;
            }
        }

        return $out;
    }

    /** The host of the first public address of a peer, in lower case. Null when there is none. */
    private function hostOf(?array $peer): ?string
    {
        if ($peer === null) {
            return null;
        }
        $urls = array_map(fn ($a) => (string) ($a['url'] ?? ''), $peer['addresses'] ?? []);
        $urls[] = (string) ($peer['url'] ?? '');
        foreach ($urls as $url) {
            $host = parse_url($url, PHP_URL_HOST);
            $host = is_string($host) ? strtolower(trim($host, '[]')) : '';
            // The other box wrote this address. Only an address in numbers or a plain host name goes into the zone.
            if ($host !== '' && (self::ip($host, 4) ?? self::ip($host, 6) ?? ReachDocument::normalizeName($host)) !== null) {
                return $host;
            }
        }

        return null;
    }
}
