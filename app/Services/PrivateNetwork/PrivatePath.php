<?php

namespace App\Services\PrivateNetwork;

use App\Models\FederationPeer;
use App\Models\FederationTransport;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-1112 - the way of a signed message over the private network.
 *
 * Which address belongs to which box comes from the meeting point only, never from a box about itself. Before
 * the first use the other box proves it: it signs its address and the key of its network program with the key
 * this box pinned when they were linked, and the network program of this box must see the same key there. So a
 * meeting point that names a wrong address gets no message.
 *
 * A proven address becomes a transport row (federation_transports, "tailnet"), so the ladder of
 * MultiplexClient has it. FederationClient asks routeFor() for each message to the saved address of a box, and
 * goes on over that saved address when the private network has no connection.
 */
class PrivatePath
{
    /** Higher than an address a person wrote down, so the private network is tried first. */
    private const PRIORITY = 200;

    /** The signed messages of the private network. It stands here, so that the client of all signed messages names no class that writes files. */
    public const WIRE_PATH = '/api/federation/private-network';

    /** Seconds a box is not tried over the private network after a connection failed. */
    private const REST = 60;

    /** The most boxes that are asked for their proof in one minute. */
    private const PROOFS = 5;

    /** Whether this box has the columns, kept for each application instance. Only a yes is kept. */
    private static ?\WeakMap $ready = null;

    public function __construct(private readonly NetworkStore $store, private readonly InstanceIdentityService $identity) {}

    public static function ready(): bool
    {
        $app = app();
        self::$ready ??= new \WeakMap;
        if (! isset(self::$ready[$app])) {
            try {
                $there = Schema::hasTable(NetworkStore::TABLE) && Schema::hasColumn(NetworkStore::TABLE, 'places') && Schema::hasTable('node_network_entries');
            } catch (\Throwable) {
                $there = false;
            }
            if (! $there) {
                return false;
            }
            self::$ready[$app] = true;
        }

        return true;
    }

    // ── Addresses ────────────────────────────────────────────────────────────────────────────

    public static function urlOf(string $address): string
    {
        return 'http://'.$address.':'.(int) config('private_network.mesh_port');
    }

    /** The address on the private network in a web address of this form, or null for every other web address. */
    public static function addressIn(string $url): ?string
    {
        $p = parse_url(trim($url));
        if (! is_array($p) || ($p['scheme'] ?? '') !== 'http' || ($p['port'] ?? 0) !== (int) config('private_network.mesh_port') || ! self::inRange($p['host'] ?? '')) {
            return null;
        }

        return $p['host'];
    }

    /** 100.64.0.0/10, the range of the private network. */
    public static function inRange(string $address): bool
    {
        return preg_match('/^100\.(\d{1,3})\.\d{1,3}\.\d{1,3}$/D', $address, $m) === 1 && (int) $m[1] >= 64 && (int) $m[1] <= 127 && filter_var($address, FILTER_VALIDATE_IP) !== false;
    }

    /** The web address of a linked box on the private network, proven, while this box is on the network. */
    public function confirmed(string $serverId): ?string
    {
        if (! self::ready()) {
            return null;
        }
        $row = $this->store->row();
        $place = $row->address === null ? null : ($row->places[strtolower($serverId)] ?? null);

        return is_array($place) && ($place['proven_at'] ?? null) !== null ? self::urlOf((string) $place['address']) : null;
    }

    /**
     * May this address be kept or dialled for this box? A "tailnet" address of the private network only when the
     * meeting point gave it to that box and the box proved it. A box that is on the private network takes no
     * other address of that range either. Every other address is not the business of this class.
     */
    public function allowed(string $serverId, string $transport, string $url): bool
    {
        $host = trim((string) parse_url(trim($url), PHP_URL_HOST), '[]');
        if (($transport !== 'tailnet' && ! self::inRange($host)) || ($own = self::addressIn($url)) === null && (! self::inRange($host) || ! self::ready() || $this->store->row()->address === null)) {
            return true;
        }

        return $own !== null && $this->confirmed($serverId) === self::urlOf($own);
    }

    // ── One message ──────────────────────────────────────────────────────────────────────────

    /**
     * The address on the private network for a message to the box with this saved address, or null: this box or
     * that box is not on the network, the path is not one the guard lets in, or the last try found no connection.
     */
    public function routeFor(string $baseUrl, string $target): ?string
    {
        $path = explode('?', $target, 2)[0];
        // The same rule as the guard of the other box (docker/private-net/pass.cfg).
        if (! str_starts_with($path, '/api/federation/') || preg_match('#\.\.|//|%#', $path) === 1 || ! self::ready()) {
            return null;
        }
        $row = $this->store->row();
        if ($row->address === null || $row->places === []) {
            return null;
        }
        $url = rtrim($baseUrl, '/');
        $server = DB::table('federation_peers')->whereNull('deleted_at')->whereIn('url', [$url, $url.'/'])->value('server_id');
        $way = $server === null ? null : $this->confirmed((string) $server);

        return $way === null || Cache::has(self::restKey($way)) ? null : $way;
    }

    /** No connection over the private network: the next messages take the saved address for a while. */
    public function rest(string $url): void
    {
        Cache::put(self::restKey($url), 1, self::REST);
    }

    private static function restKey(string $url): string
    {
        return 'private-path-rest:'.$url;
    }

    /** The way out of this box onto the private network: the client program takes connections there. */
    public static function proxy(): string
    {
        return (string) config('private_network.proxy');
    }

    // ── What the meeting point says, and the proof ───────────────────────────────────────────

    /**
     * Writes down the addresses the meeting point gave. A box with the same address keeps its proof.
     *
     * @param  array<mixed>  $given  box => address
     * @param  array<string, FederationPeer>  $links
     */
    public function take(array $given, array $links): void
    {
        if (! self::ready()) {
            return;
        }
        $row = $this->store->row();
        $places = [];
        foreach ($given as $id => $address) {
            $id = strtolower((string) $id);
            if (isset($links[$id]) && is_string($address) && self::inRange($address) && $address !== $row->address) {
                $old = $row->places[$id] ?? null;
                $places[$id] = is_array($old) && ($old['address'] ?? null) === $address ? $old : ['address' => $address, 'key' => null, 'proven_at' => null];
            }
        }
        // One address belongs to one box.
        $count = array_count_values(array_column($places, 'address'));
        $places = array_filter($places, fn ($p) => $count[$p['address']] === 1);
        if ($places !== $row->places) {
            $this->store->write(['places' => $places]);
        }
    }

    /**
     * The work of each minute: proofs that do not hold any more end, some boxes are asked for theirs, and the
     * transport rows follow.
     *
     * @param  array<string, FederationPeer>  $links
     * @param  array{own: ?string, keys: array<string, string>}  $seen  what the client program sees
     */
    public function keep(array $links, array $seen, FederationClient $client): void
    {
        if (! self::ready()) {
            return;
        }
        $row = $this->store->row();
        $places = array_intersect_key($row->places, $links);
        $asked = 0;
        // While this box is off the network nothing is asked. No address is used then.
        foreach ($row->address === null ? [] : $places as $id => $place) {
            $key = $seen['keys'][$place['address']] ?? null;
            if ($key !== null && $key === $place['key'] && $place['proven_at'] !== null) {
                continue;
            }
            $places[$id] = ['address' => $place['address'], 'key' => null, 'proven_at' => null];
            if ($key === null || $asked >= self::PROOFS || Cache::has(self::restKey(self::urlOf($place['address'])))) {
                continue;
            }
            $asked++;
            if ($this->proves($links[$id], (string) $id, $place['address'], $key, $client)) {
                $places[$id] = ['address' => $place['address'], 'key' => $key, 'proven_at' => now()->toIso8601String()];
            } else {
                $this->rest(self::urlOf($place['address']));
            }
        }
        if ($places !== $row->places) {
            $row = $this->store->write(['places' => $places]);
        }
        $this->transports($row);
    }

    /** Asks the box at this address for its proof, straight over the private network. */
    private function proves(FederationPeer $peer, string $id, string $address, string $key, FederationClient $client): bool
    {
        $nonce = bin2hex(random_bytes(16));
        try {
            $r = $client->post(self::urlOf($address), self::WIRE_PATH, ['type' => 'prove', 'nonce' => $nonce], 10, ['exact' => true]);
            $sign = $r->status() === 200 ? $r->json('proof') : null;
        } catch (\Throwable) {
            return false;
        }

        return is_string($sign) && InstanceIdentityService::verify((string) $peer->public_key, self::proofText($nonce, $id, $this->store->serverId(), $address, $key), $sign);
    }

    /**
     * The proof of this box for a linked box that asks: this box, that box, the address and the key in one signature.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function answer(string $to, mixed $nonce, ?string $address, ?string $key): array
    {
        if (! is_string($nonce) || preg_match('/^[0-9a-f]{32}$/D', $nonce) !== 1) {
            return [422, ['state' => 'invalid']];
        }
        if ($address === null || $key === null) {
            return [409, ['state' => 'not_on_network']];
        }

        return [200, ['state' => 'here', 'proof' => $this->identity->sign(self::proofText($nonce, $this->store->serverId(), $to, $address, $key))]];
    }

    /** The first line keeps this signature apart from the signature of a request. */
    public static function proofText(string $nonce, string $from, string $to, string $address, string $key): string
    {
        return implode("\n", ['private-network-proof', $nonce, strtolower($from), strtolower($to), $address, $key]);
    }

    /**
     * One "tailnet" transport row for this box and for each proven box. A row a person wrote for another
     * network of the same kind is left alone.
     */
    private function transports(object $row): void
    {
        if (! Schema::hasTable('federation_transports')) {
            return;
        }
        $want = $row->address === null ? [] : [$this->store->serverId() => self::urlOf($row->address)];
        foreach ($row->address === null ? [] : $row->places as $id => $place) {
            if ($place['proven_at'] !== null) {
                $want[$id] = self::urlOf($place['address']);
            }
        }
        $have = [];
        foreach (FederationTransport::query()->where('transport', 'tailnet')->limit(2000)->get() as $t) {
            $id = strtolower((string) $t->server_id);
            $have[$id] = true;
            if (self::addressIn((string) $t->address) === null) {
                continue;
            }
            if (! isset($want[$id])) {
                // Gone for good: a kept row would name an address that another box can get later.
                $t->forceDelete();
            } elseif ($t->address !== $want[$id]) {
                $t->update(['address' => $want[$id]]);
            }
        }
        foreach (array_diff_key($want, $have) as $id => $url) {
            FederationTransport::query()->create(['server_id' => $id, 'transport' => 'tailnet', 'address' => $url, 'is_self' => $id === $this->store->serverId(), 'priority' => self::PRIORITY, 'enabled' => true]);
        }
    }

    /**
     * The linked boxes, and whether messages to each go over the private network now.
     *
     * @param  array<string, FederationPeer>  $links
     * @return list<array{id: string, name: string, private: bool}>
     */
    public function paths(array $links): array
    {
        $out = [];
        foreach (array_slice($links, 0, 100, true) as $id => $peer) {
            $way = $this->confirmed((string) $id);
            $out[] = ['id' => (string) $id, 'name' => (string) $peer->name, 'private' => $way !== null && ! Cache::has(self::restKey($way))];
        }

        return $out;
    }
}
