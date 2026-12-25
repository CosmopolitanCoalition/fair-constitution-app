<?php

namespace App\Services\Node;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Credentials\CredentialAccess;
use App\Services\Credentials\PersonalSecrets;
use App\Services\Federation\FederationClient;
use App\Support\CredentialVault;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * W-0499 - a relay for a box that cannot be reached from outside.
 *
 * A box that can be reached offers to relay for a box it is linked with. The link is an approved
 * community join request (JoinLinks). The box behind the router then asks. The two boxes exchange
 * tunnel public keys and an address plan over the signed peer channel. Each box then holds what it
 * needs to write its own tunnel settings file in WireGuard format.
 *
 * Each box makes its own private key and seals it in the credential vault. A private key is
 * never part of a message and never part of a web response. Only the command `node:relay-config`
 * opens it, to write the settings file on the box.
 *
 * This class starts no tunnel. The operator starts the tunnel service with a compose profile.
 *
 * A relay lives only while its link is active. sync() ends the relays of ended links. The zone
 * and the settings file are built from live relays only.
 *
 * Methods that change something return null when they succeed, or one plain sentence that says
 * why they did not.
 */
class RelayPlan
{
    /** The path on the other box that takes every relay message. */
    public const WIRE_PATH = '/api/federation/relay';

    public const PROVIDER = 'wireguard_relay';

    /** The vault names of the two tunnel keys of a box: one to serve relays, one to use a relay. */
    public const SECRET_NAMES = ['relay' => 'Relay tunnel key', 'client' => 'Relay uplink key'];

    /** Where the settings files are written, under the storage folder of the app. */
    public const CONFIG_DIR = 'app/relay';

    /** The file of each role. The tunnel service names the interface after the file. */
    public const FILES = ['relay' => 'cgarelay.conf', 'client' => 'cgauplink.conf'];

    /** The settings file of the stream passer. It holds no secret. */
    public const PASS_FILE = 'cgapass.cfg';

    /** The port a relayed box answers TLS on, inside the tunnel. */
    public const TLS_PORT = 443;

    /** The port the stream passer of a relaying box takes public TLS on. The compose file publishes it. */
    public const PUBLIC_PORT = 8443;

    public const COMMANDS = [
        'write' => 'docker compose exec app php artisan node:relay-config',
        'start' => 'docker compose --profile relay up -d relay relay-pass',
        'restart' => 'docker compose --profile relay restart relay relay-pass',
        'logs' => 'docker compose --profile relay logs --tail 40 relay',
        'stop' => 'docker compose --profile relay stop relay relay-pass',
        'remove' => 'docker compose exec app php artisan node:relay-config --remove',
    ];

    /** Seconds between the small packets that keep the path through a home router open. */
    private const KEEPALIVE = 25;

    private const LIVE = ['offered', 'asked', 'active'];

    public function __construct(
        private readonly FederationClient $client,
        private readonly ZoneData $zone,
    ) {}

    /** True when this node holds the tables and the vault. */
    public function ready(): bool
    {
        return Schema::hasTable('node_relays') && Schema::hasTable('node_zone') && Schema::hasTable('peer_links') && Schema::hasTable('user_secrets');
    }

    // ── Settings of the relaying box ─────────────────────────────────────────────────────────

    /** The public host a relayed box connects to: the saved one, or the public address of this box. */
    public function host(): ?string
    {
        $saved = PublicAccess::host((string) ($this->zone->row()->relay_host ?? ''));

        return $saved ?? $this->zone->ipv4();
    }

    public function port(): int
    {
        $port = (int) ($this->zone->row()->relay_port ?? 0);
        if ($port < 1 || $port > 65535) {
            $port = (int) config('cga.relay.port', 51820);
        }

        return $port >= 1 && $port <= 65535 ? $port : 51820;
    }

    /** The private range the tunnels of this box use, as "a.b.c.d/n" on its first address. */
    public function network(): string
    {
        return self::cidr((string) ($this->zone->row()->relay_network ?? ''))
            ?? self::cidr((string) config('cga.relay.network', '10.88.0.0/24'))
            ?? '10.88.0.0/24';
    }

    /**
     * Saves where relayed boxes connect and the private range of the tunnels.
     *
     * @param  array{relay_host?: string|null, relay_port?: int|string|null, relay_network?: string|null}  $d
     */
    public function saveSettings(string $userId, array $d): void
    {
        $values = ['updated_by' => $userId, 'updated_at' => now()];
        if (array_key_exists('relay_host', $d)) {
            $text = trim((string) ($d['relay_host'] ?? ''));
            $host = $text === '' ? null : PublicAccess::host($text);
            if ($text !== '' && $host === null) {
                throw ValidationException::withMessages(['relay_host' => __('Give the address as a name or as numbers, for example relay.example.org.')]);
            }
            $values['relay_host'] = $host;
        }
        if (array_key_exists('relay_port', $d)) {
            $port = (int) ($d['relay_port'] ?? 0);
            if ($d['relay_port'] !== null && $d['relay_port'] !== '' && ($port < 1 || $port > 65535)) {
                throw ValidationException::withMessages(['relay_port' => __('Give a port number from 1 to 65535.')]);
            }
            $values['relay_port'] = $port >= 1 ? $port : null;
        }
        if (array_key_exists('relay_network', $d)) {
            $text = trim((string) ($d['relay_network'] ?? ''));
            $network = $text === '' ? null : self::cidr($text);
            if ($text !== '' && $network === null) {
                throw ValidationException::withMessages(['relay_network' => __('Give a private range, for example 10.88.0.0/24.')]);
            }
            // The range in use after this save. An empty field means the range of the node settings.
            $next = $network ?? self::cidr((string) config('cga.relay.network', '10.88.0.0/24')) ?? '10.88.0.0/24';
            if ($next !== $this->network() && DB::table('node_relays')->where('role', 'relay')->whereIn('status', ['offered', 'active'])->exists()) {
                throw ValidationException::withMessages(['relay_network' => __('End the relays this box serves before you change the range.')]);
            }
            $uplink = $this->uplink();
            if ($network !== null && $uplink !== null && $uplink->network !== null && self::overlaps($network, (string) $uplink->network)) {
                throw ValidationException::withMessages(['relay_network' => __('That range is in use by the relay this box connects to. Choose another range.')]);
            }
            $values['relay_network'] = $network;
        }
        $this->zone->write($values);
    }

    // ── The relaying box offers ──────────────────────────────────────────────────────────────

    /** The operator of a box that can be reached offers to relay for one linked box. */
    public function offer(User $by, string $linkId): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready for relays yet.');
        }
        if (! $this->isOperator($by)) {
            return __('Only the operator of this box can offer a relay.');
        }
        $this->sync();
        $link = Str::isUuid($linkId) ? DB::table('peer_links')->where('id', $linkId)->first() : null;
        if ($link === null || $link->status !== 'active' || $link->direction !== 'incoming' || $link->kind !== 'community' || $link->peer_server_id === null) {
            return __('A relay needs an approved link with that box first.');
        }
        if ($this->host() === null) {
            return __('Save the public address of this box first. A relayed box connects to it.');
        }
        $uplink = $this->uplink();
        if ($uplink !== null && $uplink->network !== null && self::overlaps($this->network(), (string) $uplink->network)) {
            return __('The private range of this box is in use by the relay it connects to. Change the range first.');
        }
        $key = $this->servingKey($by);
        if ($key === null) {
            return __('This box cannot make tunnel keys.');
        }

        $existing = DB::table('node_relays')->where('wire_id', $link->wire_id)->where('role', 'relay')->first();
        if ($existing !== null && in_array($existing->status, ['offered', 'active'], true)) {
            return __('This box already offers a relay to that box.');
        }
        $values = [
            'link_id' => $link->id, 'peer_server_id' => $link->peer_server_id, 'peer_name' => $link->peer_name,
            'status' => 'offered', 'public_key' => $key['public'], 'secret_id' => $key['secret_id'],
            'peer_public_key' => null, 'network' => $this->network(), 'my_address' => null, 'peer_address' => null,
            'endpoint' => null, 'relayed_name' => null, 'owed' => null, 'created_by' => (string) $by->id, 'ended_at' => null, 'updated_at' => now(),
        ];
        if ($existing !== null) {
            DB::table('node_relays')->where('id', $existing->id)->update($values);
        } else {
            DB::table('node_relays')->insert($values + ['id' => (string) Str::uuid(), 'wire_id' => $link->wire_id, 'role' => 'relay', 'created_at' => now()]);
        }

        return null;
    }

    // ── The box behind the router asks ───────────────────────────────────────────────────────

    /**
     * The operator of a box that cannot be reached asks the box it is linked with for a relay.
     * The box makes its tunnel key here. Only the public half is sent.
     */
    public function ask(User $by, string $linkId): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready for relays yet.');
        }
        if (! $this->isOperator($by)) {
            return __('Only the operator of this box can ask for a relay.');
        }
        $this->sync();
        $link = Str::isUuid($linkId) ? DB::table('peer_links')->where('id', $linkId)->first() : null;
        if ($link === null || $link->status !== 'active' || $link->direction !== 'outgoing' || $link->kind !== 'community' || $link->peer_server_id === null) {
            return __('A relay needs an approved link with that box first.');
        }
        if (! $this->federationOn()) {
            return __('Links to other boxes are switched off on this box.');
        }
        $peer = FederationPeer::query()->where('server_id', $link->peer_server_id)->first();
        if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
            return __('This box does not know that box yet.');
        }
        $other = DB::table('node_relays')->where('role', 'client')->whereIn('status', self::LIVE)->where('wire_id', '!=', $link->wire_id)->first();
        if ($other !== null) {
            return __('This box already uses a relay. End that one first.');
        }

        // A waiting ask keeps its key, so asking again sends the same public key.
        $row = DB::table('node_relays')->where('wire_id', $link->wire_id)->where('role', 'client')->first();
        if ($row !== null && $row->status === 'active') {
            return __('This box already uses that relay.');
        }
        if ($row === null || $row->status !== 'asked' || $this->secretRow($row) === null) {
            $pair = self::keyPair();
            if ($pair === null) {
                return __('This box cannot make tunnel keys.');
            }
            $secretId = $this->seal((string) $by->id, 'client', $pair['private']);
            $values = [
                'link_id' => $link->id, 'peer_server_id' => $link->peer_server_id, 'peer_name' => $link->peer_name,
                'status' => 'asked', 'public_key' => $pair['public'], 'secret_id' => $secretId,
                'peer_public_key' => null, 'network' => null, 'my_address' => null, 'peer_address' => null, 'endpoint' => null,
                'relayed_name' => $this->zone->name(), 'owed' => null, 'created_by' => (string) $by->id, 'ended_at' => null, 'updated_at' => now(),
            ];
            if ($row !== null) {
                DB::table('node_relays')->where('id', $row->id)->update($values);
            } else {
                DB::table('node_relays')->insert($values + ['id' => (string) Str::uuid(), 'wire_id' => $link->wire_id, 'role' => 'client', 'created_at' => now()]);
            }
            $row = DB::table('node_relays')->where('wire_id', $link->wire_id)->where('role', 'client')->first();
        }

        // The ranges this box uses for the boxes it relays for. The plan of the relay must stay clear of them.
        $avoid = DB::table('node_relays')->where('role', 'relay')->whereIn('status', ['offered', 'active'])->exists() ? [$this->network()] : [];
        $answer = $this->tell($peer, [
            'type' => 'ask', 'wire_id' => $link->wire_id, 'public_key' => $row->public_key,
            'name' => (string) ($this->zone->name() ?? ''), 'avoid' => $avoid,
        ]);
        if ($answer === null) {
            return __('The other box did not answer. Your request is kept. Ask again later.');
        }
        [$status, $body] = $answer;
        $state = is_string($body['state'] ?? null) ? $body['state'] : '';
        if ($status !== 200 || $state !== 'active') {
            return match ($state) {
                'not_offered' => __('The other box has not offered a relay to this box yet. Ask its operator to offer one.'),
                'no_link' => __('The other box holds no approved link with this box.'),
                'address_conflict' => __('The private range of the other box is in use on this box. One side must change its range.'),
                'full' => __('The other box has no free tunnel address.'),
                default => __('The other box did not take the request. Ask again later.'),
            };
        }

        $plan = $this->cleanPlan($body);
        if ($plan === null) {
            return __('The other box sent a plan this box cannot use.');
        }
        foreach ($avoid as $range) {
            if (self::overlaps($range, $plan['network'])) {
                return __('The private range of the other box is in use on this box. One side must change its range.');
            }
        }
        // The tunnel must not take the addresses of the home network of this box.
        $lan = ZoneData::ip($this->zone->row()->lan_ipv4 ?? null, 4);
        if ($lan !== null && self::overlaps($lan.'/32', $plan['network'])) {
            return __('The private range of the other box is the range of the home network of this box. The other box must change its range.');
        }
        DB::table('node_relays')->where('id', $row->id)->update([
            'status' => 'active', 'peer_public_key' => $plan['public_key'], 'network' => $plan['network'],
            'my_address' => $plan['client_address'], 'peer_address' => $plan['relay_address'], 'endpoint' => $plan['endpoint'], 'updated_at' => now(),
        ]);

        return null;
    }

    // ── Ending ───────────────────────────────────────────────────────────────────────────────

    /** The operator of either box ends a relay. It stops on this box in this step and the other box is told. */
    public function end(User $by, string $relayId): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready for relays yet.');
        }
        if (! $this->isOperator($by)) {
            return __('Only the operator of this box can end a relay.');
        }
        $row = Str::isUuid($relayId) ? DB::table('node_relays')->where('id', $relayId)->first() : null;
        if ($row === null || ! in_array($row->status, self::LIVE, true)) {
            return __('This relay has already ended.');
        }
        // An offer that nobody took and an ask that was never delivered are not known to the other box.
        $this->close($row, $row->status === 'active' || $row->status === 'asked' ? 'end' : null);
        $this->deliverEnd((string) $row->id);

        return null;
    }

    /**
     * Ends every relay whose link is no longer active. Returns how many ended. The other box
     * ended its side by the same rule when it learned that the link ended.
     */
    public function sync(): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $ended = 0;
        $rows = DB::table('node_relays')->whereIn('status', self::LIVE)->orderBy('created_at')->limit(2000)->get();
        foreach ($rows->chunk(200) as $chunk) {
            // One read of the links for each group of relays.
            $active = DB::table('peer_links')->whereIn('id', $chunk->pluck('link_id')->all())->where('status', 'active')->pluck('id')
                ->mapWithKeys(fn ($id) => [(string) $id => true])->all();
            foreach ($chunk as $row) {
                if (! isset($active[(string) $row->link_id])) {
                    $this->close($row, null);
                    $ended++;
                }
            }
        }

        return $ended;
    }

    /** Sends every "relay ended" message another box has not received yet. Returns how many were delivered. */
    public function resend(int $limit = 200): int
    {
        if (! $this->ready() || ! $this->federationOn()) {
            return 0;
        }
        $sent = 0;
        foreach (DB::table('node_relays')->where('owed', 'end')->orderBy('updated_at')->limit($limit)->pluck('id') as $id) {
            $sent += $this->deliverEnd((string) $id) ? 1 : 0;
        }

        return $sent;
    }

    // ── Messages from another box ────────────────────────────────────────────────────────────

    /**
     * Takes one relay message from a trusted box. The signature is already checked. The sender is
     * the box the signature names, never a value in the body.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        $wire = (string) ($body['wire_id'] ?? '');
        if (! Str::isUuid($wire)) {
            return [422, ['state' => 'invalid']];
        }
        $this->sync();
        $server = (string) $peer->server_id;

        return match ((string) ($body['type'] ?? '')) {
            'ask' => $this->receiveAsk($server, $wire, $body),
            'end' => $this->receiveEnd($server, $wire),
            default => [422, ['state' => 'invalid']],
        };
    }

    private function receiveAsk(string $server, string $wire, array $body): array
    {
        // Only the box on the other end of an approved, active link can ask.
        $link = DB::table('peer_links')->where('wire_id', $wire)->where('direction', 'incoming')->where('kind', 'community')
            ->where('peer_server_id', $server)->where('status', 'active')->first();
        if ($link === null) {
            return [403, ['state' => 'no_link']];
        }
        $row = DB::table('node_relays')->where('wire_id', $wire)->where('role', 'relay')->where('peer_server_id', $server)->first();
        if ($row === null || ! in_array($row->status, ['offered', 'active'], true)) {
            return [409, ['state' => 'not_offered']];
        }
        $key = is_string($body['public_key'] ?? null) ? trim($body['public_key']) : '';
        if (! self::validKey($key) || $key === (string) $row->public_key) {
            return [422, ['state' => 'invalid']];
        }
        $host = $this->host();
        if ($host === null || $this->secretRow($row) === null) {
            return [409, ['state' => 'not_offered']];
        }
        $network = self::cidr((string) $row->network) ?? $this->network();
        foreach (is_array($body['avoid'] ?? null) ? array_slice($body['avoid'], 0, 8) : [] as $range) {
            $range = is_string($range) ? self::cidr($range) : null;
            if ($range !== null && self::overlaps($range, $network)) {
                return [409, ['state' => 'address_conflict']];
            }
        }
        // The name of the relayed box must sit below the name of this box. Another name is not published.
        $self = $this->zone->name();
        $name = ReachDocument::normalizeName(is_string($body['name'] ?? null) ? $body['name'] : null);
        if ($name !== null && ($self === null || ! str_ends_with($name, '.'.$self))) {
            $name = null;
        }

        $relayAddress = self::hostAddress($network, 1);
        $clientAddress = DB::transaction(function () use ($row, $network, $key, $name, $relayAddress, $host) {
            // The rows are read under a lock, so two asks at the same moment get two addresses.
            $used = DB::table('node_relays')->where('role', 'relay')->whereIn('status', ['offered', 'active'])->where('id', '!=', $row->id)
                ->whereNotNull('peer_address')->lockForUpdate()->pluck('peer_address')->all();
            $address = $row->peer_address !== null && self::inside((string) $row->peer_address, $network) && ! in_array($row->peer_address, $used, true)
                ? (string) $row->peer_address
                : self::freeAddress($network, $used);
            if ($address === null) {
                return null;
            }
            DB::table('node_relays')->where('id', $row->id)->update([
                'status' => 'active', 'peer_public_key' => $key, 'network' => $network, 'my_address' => $relayAddress, 'peer_address' => $address,
                'endpoint' => $host.':'.$this->port(), 'relayed_name' => $name, 'updated_at' => now(),
            ]);

            return $address;
        });
        if ($clientAddress === null) {
            return [409, ['state' => 'full']];
        }

        return [200, [
            'state' => 'active', 'public_key' => (string) $row->public_key, 'endpoint' => $host.':'.$this->port(),
            'network' => $network, 'relay_address' => $relayAddress, 'client_address' => $clientAddress, 'keepalive' => self::KEEPALIVE,
        ]];
    }

    private function receiveEnd(string $server, string $wire): array
    {
        $rows = DB::table('node_relays')->where('wire_id', $wire)->where('peer_server_id', $server)->get();
        if ($rows->isEmpty()) {
            return [404, ['state' => 'not_found']];
        }
        foreach ($rows as $row) {
            if (in_array($row->status, self::LIVE, true)) {
                $this->close($row, null);
            }
        }

        return [200, ['state' => 'ended']];
    }

    // ── The settings file ────────────────────────────────────────────────────────────────────

    /**
     * The tunnel settings file of one role, in WireGuard format, or null when this box has no
     * live relay of that role. It holds the private key of this box. Never call this for a web
     * response. The opening is written to the use log of the credential.
     */
    public function configFor(string $role): ?string
    {
        if (! $this->ready() || ! isset(self::FILES[$role])) {
            return null;
        }
        $this->sync();
        $rows = DB::table('node_relays')->where('role', $role)->where('status', 'active')->orderBy('created_at')->limit(2000)->get();
        if ($rows->isEmpty()) {
            return null;
        }
        $secret = $this->secretRow($rows->first());
        $private = $secret !== null ? CredentialVault::open($secret) : null;
        // The scheduler opens the key every few minutes to keep the file in step. One line an hour for each outcome is enough.
        $outcome = $private === null ? 'refused' : 'ok';
        if ($secret !== null && Cache::add('relay-file-use:'.$secret->id.':'.$outcome, 1, 3600)) {
            try {
                app(CredentialAccess::class)->log($secret, null, 'relay_file', $outcome);
            } catch (\Throwable) {
                // The file is still written when the use log cannot be.
            }
        }
        if ($private === null) {
            return null;
        }

        $lines = ['# Relay tunnel of this box. This file is generated. It holds a private key. Keep it on this box.', '[Interface]'];
        if ($role === 'relay') {
            $first = $rows->first();
            $prefix = (int) substr((string) $first->network, strpos((string) $first->network, '/') + 1);
            $lines[] = 'Address = '.$first->my_address.'/'.$prefix;
            $lines[] = 'ListenPort = '.$this->port();
            $lines[] = 'PrivateKey = '.$private;
            foreach ($rows as $row) {
                if (! self::validKey((string) $row->peer_public_key) || self::ip4((string) $row->peer_address) === null) {
                    continue;
                }
                $lines[] = '';
                $lines[] = '[Peer]';
                $lines[] = '# '.self::comment((string) ($row->relayed_name ?: $row->peer_name ?: $row->peer_server_id));
                $lines[] = 'PublicKey = '.$row->peer_public_key;
                $lines[] = 'AllowedIPs = '.$row->peer_address.'/32';
            }
        } else {
            $row = $rows->first();
            if (! self::validKey((string) $row->peer_public_key) || self::ip4((string) $row->my_address) === null || self::ip4((string) $row->peer_address) === null) {
                return null;
            }
            $lines[] = 'Address = '.$row->my_address.'/32';
            $lines[] = 'PrivateKey = '.$private;
            $lines[] = '';
            $lines[] = '[Peer]';
            $lines[] = '# '.self::comment((string) ($row->peer_name ?: $row->peer_server_id));
            $lines[] = 'PublicKey = '.$row->peer_public_key;
            $lines[] = 'Endpoint = '.$row->endpoint;
            $lines[] = 'AllowedIPs = '.$row->peer_address.'/32';
            $lines[] = 'PersistentKeepalive = '.self::KEEPALIVE;
        }

        return implode("\n", $lines)."\n";
    }

    // ── Public traffic through the tunnel ────────────────────────────────────────────────────

    /**
     * The public names this box carries for the boxes it relays for, each with the tunnel
     * address of the box that answers it. A name is carried only while the zone of this box
     * gives it to that box. The relayed box answers the name with its own certificate.
     *
     * @return array<string, string> full DNS name => "tunnel address:443"
     */
    public function passthroughRoutes(): array
    {
        if (! $this->ready()) {
            return [];
        }
        $relays = [];
        foreach (DB::table('node_relays')->where('role', 'relay')->where('status', 'active')->limit(2000)->get() as $row) {
            if (self::ip4((string) $row->peer_address) !== null) {
                $relays[(string) $row->wire_id] = (string) $row->peer_address;
            }
        }
        if ($relays === []) {
            return [];
        }
        $roots = array_values(array_filter((array) config('cga.reach.mesh_roots', []), fn ($r) => is_string($r) && $r !== ''));
        $origins = array_values(array_unique(array_filter(array_map(fn ($r) => $this->zone->origin($r), $roots === [] ? [null] : $roots))));
        $out = [];
        foreach ($this->zone->children() as $child) {
            $address = $relays[(string) ($child['wire_id'] ?? '')] ?? null;
            if (($child['state'] ?? '') !== 'relayed' || $address === null || ! is_string($child['relative'] ?? null)) {
                continue;
            }
            foreach ($origins as $origin) {
                $name = ReachDocument::normalizeName($child['relative'].'.'.$origin);
                if ($name !== null) {
                    $out[$name] = $address.':'.self::TLS_PORT;
                }
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * The box that answers a name a client asked for in the opening of its TLS stream, or null.
     * The name itself and every name under it go to the same box.
     */
    public function routeFor(string $serverName): ?string
    {
        $asked = ReachDocument::normalizeName($serverName);
        if ($asked === null) {
            return null;
        }
        foreach ($this->passthroughRoutes() as $name => $target) {
            if ($asked === $name || str_ends_with($asked, '.'.$name)) {
                return $target;
            }
        }

        return null;
    }

    /**
     * W-0506: the ceiling of each relayed box, by its tunnel address, from the relay offer its link
     * took. An address with no ceiling is not in the list. Zero means that nothing passes now.
     *
     * @return array<string, int> "tunnel address:443" => kilobits each second
     */
    public function ceilings(): array
    {
        if (! $this->ready()) {
            return [];
        }
        $offers = app(ResourceOffers::class);
        $out = [];
        foreach (DB::table('node_relays')->where('role', 'relay')->where('status', 'active')->orderBy('created_at')->limit(2000)->get(['link_id', 'peer_address']) as $row) {
            $ceiling = self::ip4((string) $row->peer_address) === null ? null : $offers->relayCeiling((string) $row->link_id);
            if ($ceiling !== null) {
                $out[$row->peer_address.':'.self::TLS_PORT] = $ceiling;
            }
        }

        return $out;
    }

    /**
     * The settings file of the stream passer (HAProxy), or null when this box has no live relay.
     *
     * On the relaying box it reads only the name a client asks for in the opening of its TLS
     * stream and passes the whole stream, as it came, through the tunnel to the relayed box. It
     * holds no certificate and no key for these names, so it carries ciphertext it cannot read.
     * Every other name goes to the own TLS service of this box.
     *
     * On the relayed box it takes the streams that arrive through the tunnel and passes them to
     * the own TLS service of this box, which opens them with its own certificate.
     *
     * W-0506: a relayed box that took a relay offer with a speed limit gets a ceiling here, one for
     * each direction, shared by all its streams. Outside the hours of the offer its streams are refused.
     *
     * The file holds no secret.
     */
    public function passthroughConfig(): ?string
    {
        if (! $this->ready()) {
            return null;
        }
        $this->sync();
        $routes = $this->passthroughRoutes();
        $uplink = $this->uplink();
        $own = self::target((string) config('cga.relay.own_tls', 'tlsproxy:443')) ?? 'tlsproxy:443';
        // W-0501: the mail of a box that a linked box carries goes through the same tunnel, on ports of its own.
        $mail = rescue(fn () => app(\App\Services\NodeMail\MailPath::class)->tunnelStreams(), [], false);
        if ($routes === [] && $mail === [] && ($uplink === null || self::ip4((string) $uplink->my_address) === null)) {
            return null;
        }
        $lines = [
            '# Stream passer of this box (W-0499). This file is generated. It holds no secret.',
            '# It reads the name in the opening of a TLS stream and passes the stream on unopened.',
            'global',
            '    log stdout format raw local0',
            // After a change of this file the old process ends its streams in this time, so a new ceiling holds for all.
            '    hard-stop-after 60s',
            '',
            'defaults',
            '    log global',
            '    mode tcp',
            '    timeout connect 5s',
            '    timeout client 1h',
            '    timeout server 1h',
        ];
        // W-1112: a box that comes in through this box over the private network stands on the same public port.
        $ways = app(\App\Services\PrivateNetwork\EntryNode::class);
        $entry = $routes === [] ? [] : $ways->routes();
        if ($routes !== []) {
            array_push($lines, '', '# Public names of the boxes this box relays for. This box cannot open these streams.',
                ...self::streams('relayed_public', $routes + $entry, $this->ceilings() + $ways->ceilings()));
            if ($entry !== []) {
                array_push($lines, '', ...self::RESOLVERS);
            }
        }
        if ($uplink !== null && self::ip4((string) $uplink->my_address) !== null) {
            $lines[] = '';
            $lines[] = '# Streams that arrive through the tunnel. The own TLS service of this box opens them.';
            $lines[] = 'frontend tunnel_in';
            $lines[] = '    bind '.$uplink->my_address.':'.self::TLS_PORT;
            $lines[] = '    default_backend own_tls';
        }
        if ($mail !== [] && $entry === []) {
            array_push($lines, '', ...self::RESOLVERS);
        }
        foreach ($mail as $stream) {
            $lines[] = '';
            $lines[] = '# Mail between two linked boxes. It is encrypted by the two mail servers.';
            $lines[] = 'listen '.$stream['name'];
            $lines[] = '    bind '.$stream['bind'];
            $lines[] = '    server next '.$stream['to'].($stream['name'] === 'mail_in' ? ' resolvers box resolve-prefer ipv4 init-addr last,libc,none' : '');
        }
        $lines[] = '';
        $lines[] = 'backend own_tls';
        $lines[] = '    server own '.$own.' init-addr last,libc,none';

        return implode("\n", $lines)."\n";
    }

    /** The name server of the box network. It finds a program again after a restart. */
    public const RESOLVERS = ['# The name server of the box network. It finds the other program again after a restart.', 'resolvers box', '    nameserver box 127.0.0.11:53'];

    /**
     * The part of the settings of a stream passer that reads the name in the opening of a TLS stream and
     * passes the stream on unopened. Every other name goes to the backend own_tls.
     *
     * @param  array<string, string>  $routes  name => "address:port", or "entry-way:port" for a box on the private network
     * @param  array<string, int>  $ceilings  target => kilobits each second
     * @return list<string>
     */
    public static function streams(string $frontend, array $routes, array $ceilings): array
    {
        $lines = [
            'frontend '.$frontend,
            '    bind :'.self::PUBLIC_PORT,
            '    tcp-request inspect-delay 5s',
            '    tcp-request content accept if { req.ssl_hello_type 1 }',
        ];
        $backends = [];
        foreach ($routes as $name => $target) {
            $backend = $backends[$target] ??= 'box_'.(count($backends) + 1);
            $lines[] = '    use_backend '.$backend.' if { req.ssl_sni -i '.$name.' }';
            $lines[] = '    use_backend '.$backend.' if { req.ssl_sni -m end .'.$name.' }';
        }
        $lines[] = '    default_backend own_tls';
        foreach ($backends as $target => $backend) {
            $lines[] = '';
            $lines[] = 'backend '.$backend;
            $kbps = $ceilings[$target] ?? null;
            if ($kbps === 0) {
                $lines[] = '    # The relay offer of this box is closed now.';
                $lines[] = '    tcp-request content reject';
            } elseif ($kbps !== null) {
                // The ceiling counts bytes. One counter for all streams of the box, one for each direction.
                $bytes = max(1, intdiv($kbps * 1000, 8));
                $lines[] = '    # At most '.$kbps.' kilobits each second in each direction, for all streams of this box together.';
                $lines[] = '    stick-table type integer size 1 expire 1m store bytes_in_rate(1s),bytes_out_rate(1s)';
                $lines[] = '    filter bwlim-in up limit '.$bytes.' key int(1)';
                $lines[] = '    filter bwlim-out down limit '.$bytes.' key int(1)';
                $lines[] = '    tcp-request content set-bandwidth-limit up';
                $lines[] = '    tcp-response content set-bandwidth-limit down';
            }
            // The address of the visitor goes along to a box on the private network. Its own TLS service reads it.
            $lines[] = '    server '.$backend.' '.$target.(str_starts_with($target, 'entry-way:') ? ' send-proxy-v2 resolvers box resolve-prefer ipv4 init-addr last,libc,none' : '');
        }

        return $lines;
    }

    /** "host:port" with a plain host name or address, or null. */
    private static function target(string $text): ?string
    {
        if (preg_match('/^([A-Za-z0-9][A-Za-z0-9.-]{0,252}):(\d{1,5})$/', trim($text), $m) !== 1 || (int) $m[2] < 1 || (int) $m[2] > 65535) {
            return null;
        }

        return strtolower($m[1]).':'.(int) $m[2];
    }

    // ── What the page shows ──────────────────────────────────────────────────────────────────

    /**
     * The relay settings, the relays of this box, and the links a relay can be offered to or
     * asked from. No private key is part of it.
     *
     * @return array<string, mixed>
     */
    public function state(bool $canManage): array
    {
        $out = [
            'ready' => $this->ready(), 'can_manage' => $canManage, 'host' => null, 'port' => null, 'network' => null,
            'saved' => ['host' => null, 'port' => null, 'network' => null],
            'relays' => [], 'can_offer' => [], 'can_ask' => [], 'commands' => self::COMMANDS,
            'folder' => 'storage/'.self::CONFIG_DIR, 'files' => self::FILES,
        ];
        if (! $out['ready']) {
            return $out;
        }
        $this->sync();
        $out['host'] = $this->host();
        $out['port'] = $this->port();
        $out['network'] = $this->network();
        // What the operator saved. The three values above fall back to the address of this box and to the node settings.
        $saved = $this->zone->row();
        $out['saved'] = ['host' => $saved->relay_host ?? null, 'port' => $saved->relay_port ?? null, 'network' => $saved->relay_network ?? null];

        $rows = DB::table('node_relays')->orderByDesc('updated_at')->limit(200)->get();
        $taken = [];
        $ceilings = $this->ceilings();
        foreach ($rows as $row) {
            if (in_array($row->status, self::LIVE, true)) {
                $taken[$row->role.':'.$row->wire_id] = true;
            }
            $out['relays'][] = [
                'id' => (string) $row->id, 'role' => $row->role, 'node' => $row->peer_name, 'name' => $row->relayed_name, 'status' => $row->status,
                'my_address' => $row->my_address, 'peer_address' => $row->peer_address, 'endpoint' => $row->endpoint,
                'not_told' => $row->owed !== null, 'can_end' => $canManage && in_array($row->status, self::LIVE, true),
                // W-0506: the speed limit from the relay offer. Null: none. Zero: closed now.
                'rate_kbps' => $row->role === 'relay' && $row->status === 'active' ? ($ceilings[$row->peer_address.':'.self::TLS_PORT] ?? null) : null,
            ];
        }
        if ($canManage) {
            $links = DB::table('peer_links')->where('kind', 'community')->where('status', 'active')->whereNotNull('peer_server_id')
                ->whereIn('direction', ['incoming', 'outgoing'])->orderBy('created_at')->limit(200)->get();
            foreach ($links as $link) {
                $role = $link->direction === 'incoming' ? 'relay' : 'client';
                if (! isset($taken[$role.':'.$link->wire_id])) {
                    $out[$role === 'relay' ? 'can_offer' : 'can_ask'][] = ['link_id' => (string) $link->id, 'node' => (string) ($link->peer_name ?: $link->requester_name)];
                }
            }
        }

        return $out;
    }

    // ── Keys and addresses ───────────────────────────────────────────────────────────────────

    /**
     * A new tunnel key pair (Curve25519), both halves in base64. Null when the box cannot make one.
     *
     * @return array{private: string, public: string}|null
     */
    public static function keyPair(): ?array
    {
        if (! function_exists('sodium_crypto_scalarmult_base')) {
            return null;
        }
        $secret = random_bytes(32);
        // The fixed bits of a Curve25519 private key.
        $secret[0] = chr(ord($secret[0]) & 248);
        $secret[31] = chr((ord($secret[31]) & 127) | 64);

        return ['private' => base64_encode($secret), 'public' => base64_encode(sodium_crypto_scalarmult_base($secret))];
    }

    /** True when the text is 32 bytes in base64, the form of a tunnel public key. */
    public static function validKey(string $key): bool
    {
        $raw = base64_decode($key, true);

        return $raw !== false && strlen($raw) === 32 && base64_encode($raw) === $key;
    }

    /**
     * A private IPv4 range on its first address, as "a.b.c.d/n". The range holds from 4 to 65536
     * addresses. Null when the text is not such a range.
     */
    public static function cidr(string $text): ?string
    {
        if (preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', trim($text), $m) !== 1) {
            return null;
        }
        $prefix = (int) $m[2];
        $long = self::ip4($m[1]);
        if ($long === null || $prefix < 16 || $prefix > 30) {
            return null;
        }
        // Only the ranges set aside for private networks.
        if (filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE) !== false) {
            return null;
        }
        $base = $long & self::mask($prefix);

        return long2ip($base).'/'.$prefix;
    }

    /** True when two ranges share at least one address. */
    public static function overlaps(string $a, string $b): bool
    {
        $ra = self::span($a);
        $rb = self::span($b);

        return $ra !== null && $rb !== null && $ra[0] <= $rb[1] && $rb[0] <= $ra[1];
    }

    /** True when the address is a host address of the range. */
    public static function inside(string $address, string $network): bool
    {
        $long = self::ip4($address);
        $span = self::span($network);

        return $long !== null && $span !== null && $long > $span[0] && $long < $span[1];
    }

    /** The host address number $n of a range, counted from its first address. */
    public static function hostAddress(string $network, int $n): ?string
    {
        $span = self::span($network);
        if ($span === null || $n < 1 || $span[0] + $n >= $span[1]) {
            return null;
        }

        return long2ip($span[0] + $n);
    }

    /**
     * The first host address of the range that is not in use. Address 1 belongs to the relaying box.
     *
     * @param  list<string>  $used
     */
    public static function freeAddress(string $network, array $used): ?string
    {
        $span = self::span($network);
        if ($span === null) {
            return null;
        }
        $taken = array_flip(array_filter($used, 'is_string'));
        for ($long = $span[0] + 2; $long < $span[1]; $long++) {
            $address = long2ip($long);
            if (! isset($taken[$address])) {
                return $address;
            }
        }

        return null;
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /** The live relay this box uses to be reached, or null. */
    private function uplink(): ?object
    {
        return Schema::hasTable('node_relays')
            ? DB::table('node_relays')->where('role', 'client')->where('status', 'active')->first()
            : null;
    }

    /**
     * The key this box serves relays with. One key serves every relayed box. It is made the first
     * time an operator offers a relay and sealed in that operator's vault.
     *
     * @return array{public: string, secret_id: string}|null
     */
    private function servingKey(User $by): ?array
    {
        foreach (DB::table('node_relays')->where('role', 'relay')->whereNotNull('secret_id')->whereNotNull('public_key')->orderByDesc('updated_at')->limit(50)->get() as $row) {
            if ($this->secretRow($row) !== null) {
                return ['public' => (string) $row->public_key, 'secret_id' => (string) $row->secret_id];
            }
        }
        $pair = self::keyPair();
        if ($pair === null) {
            return null;
        }

        return ['public' => $pair['public'], 'secret_id' => $this->seal((string) $by->id, 'relay', $pair['private'])];
    }

    /** Seals a private tunnel key in the vault of the operator who made it. Returns the id of the vault row. */
    private function seal(string $userId, string $role, string $private): string
    {
        $id = PersonalSecrets::keep($userId, self::SECRET_NAMES[$role], self::PROVIDER, $private);
        // The vault keeps the last characters of a secret as a reminder. No part of a key is kept in the open.
        DB::table('user_secrets')->where('id', $id)->update(['hint' => '']);

        return $id;
    }

    /** The vault row that holds the private key of a relay row, or null. */
    private function secretRow(object $row): ?object
    {
        if (! $row->secret_id) {
            return null;
        }

        return DB::table('user_secrets')->where('id', $row->secret_id)->where('provider', self::PROVIDER)->first();
    }

    /**
     * Ends one relay row on this box: the peer and the address plan are gone from it. The uplink
     * key is removed from the vault. The serving key stays, because other relayed boxes use it.
     */
    private function close(object $row, ?string $owed): void
    {
        DB::table('node_relays')->where('id', $row->id)->update([
            'status' => 'ended', 'peer_public_key' => null, 'my_address' => null, 'peer_address' => null, 'endpoint' => null,
            'secret_id' => $row->role === 'client' ? null : $row->secret_id,
            'owed' => $owed, 'ended_at' => now(), 'updated_at' => now(),
        ]);
        if ($row->role === 'client' && $row->secret_id) {
            DB::table('user_secrets')->where('id', $row->secret_id)->where('provider', self::PROVIDER)->delete();
        }
    }

    /** Tells the other box that a relay ended. True when the other box has it, or when nothing is owed. */
    private function deliverEnd(string $id): bool
    {
        $row = DB::table('node_relays')->where('id', $id)->first();
        if ($row === null || $row->owed !== 'end') {
            return false;
        }
        $peer = FederationPeer::query()->where('server_id', $row->peer_server_id)->first();
        $answer = $peer !== null && $this->federationOn() ? $this->tell($peer, ['type' => 'end', 'wire_id' => $row->wire_id]) : null;
        // "not_found" is the relay endpoint saying it holds no such relay. Nothing more is owed.
        if ($answer !== null && (($answer[0] >= 200 && $answer[0] < 300) || ($answer[1]['state'] ?? null) === 'not_found')) {
            DB::table('node_relays')->where('id', $id)->update(['owed' => null]);

            return true;
        }

        return false;
    }

    /**
     * Posts one signed message to a trusted box. Returns the HTTP status and the answer, or null
     * when the box was not reached.
     *
     * @return array{0: int, 1: array<string, mixed>}|null
     */
    private function tell(FederationPeer $peer, array $payload): ?array
    {
        try {
            if (! $peer->isTrusted() || trim((string) $peer->url) === '') {
                return null;
            }
            $response = $this->client->post((string) $peer->url, self::WIRE_PATH, $payload);
            $body = $response->json();

            return [$response->status(), is_array($body) ? $body : []];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The plan the relaying box sent, with every field checked. Null when a field is wrong.
     *
     * @return array{public_key: string, endpoint: string, network: string, relay_address: string, client_address: string}|null
     */
    private function cleanPlan(array $body): ?array
    {
        $key = is_string($body['public_key'] ?? null) ? $body['public_key'] : '';
        $network = is_string($body['network'] ?? null) ? self::cidr($body['network']) : null;
        $relay = is_string($body['relay_address'] ?? null) ? $body['relay_address'] : '';
        $client = is_string($body['client_address'] ?? null) ? $body['client_address'] : '';
        $endpoint = is_string($body['endpoint'] ?? null) ? trim($body['endpoint']) : '';
        if (! self::validKey($key) || $network === null || ! self::inside($relay, $network) || ! self::inside($client, $network) || $relay === $client) {
            return null;
        }
        if (preg_match('/^(.+):(\d{1,5})$/', $endpoint, $m) !== 1 || PublicAccess::host($m[1]) === null || (int) $m[2] < 1 || (int) $m[2] > 65535) {
            return null;
        }

        return ['public_key' => $key, 'endpoint' => PublicAccess::host($m[1]).':'.(int) $m[2], 'network' => $network, 'relay_address' => $relay, 'client_address' => $client];
    }

    private function federationOn(): bool
    {
        if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', 'federation_enabled')) {
            return false;
        }

        return (bool) DB::table('instance_settings')->whereNull('deleted_at')->value('federation_enabled');
    }

    private function isOperator(User $by): bool
    {
        return (bool) ($by->is_operator ?? false);
    }

    /** One line of text that is safe after "#" in the settings file. */
    private static function comment(string $text): string
    {
        return mb_substr((string) preg_replace('/[^\p{L}\p{N} ._-]+/u', ' ', $text), 0, 80);
    }

    private static function ip4(string $address): ?int
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return null;
        }
        $long = ip2long($address);

        return $long === false ? null : $long;
    }

    private static function mask(int $prefix): int
    {
        return (0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF;
    }

    /** @return array{0: int, 1: int}|null the first and the last address of a range */
    private static function span(string $network): ?array
    {
        if (preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', trim($network), $m) !== 1) {
            return null;
        }
        $long = self::ip4($m[1]);
        $prefix = (int) $m[2];
        if ($long === null || $prefix < 1 || $prefix > 32) {
            return null;
        }
        $base = $long & self::mask($prefix);

        return [$base, $base + (2 ** (32 - $prefix)) - 1];
    }
}
