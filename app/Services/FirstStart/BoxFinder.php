<?php

namespace App\Services\FirstStart;

use App\Services\Federation\FederationDiscoveryService;
use App\Services\Links\NodeConnect;
use App\Services\Node\BoxAddress;

/**
 * Lane start-point (S3): find a Statecraft box on the home network at the first start.
 *
 * What a box announces today is its public descriptor at GET /.well-known/cga-federation
 * (FederationDiscoveryService). No box announces itself over mDNS. This search reads that
 * descriptor, so every row shows the name, the address and the kind exactly as the box reported
 * them. A box that reports no name shows its address. No room name or label is made up here.
 *
 * Where it looks: the /24 of the home-network address the installer wrote (BoxAddress::lan), the /24 of
 * the device that asks (the phone or TV on the home network), and the /24 of each private IPv4 address
 * of this machine. When the installer's address is not on this machine, the app runs in a container:
 * the container's own ranges hold no box and are left out.
 * At most `cga.first_start.max_subnets` of them (hard cap 4). Each sweep is the existing bounded sweep:
 * RFC1918 only, a /24 at most, at most four ports, the well-known path only, no redirect, 64 requests at
 * a time. The whole search stops at one deadline (`cga.first_start.find_seconds`, between 2 and 30 seconds).
 *
 * A typed address is read once (FederationDiscoveryService::probeTyped): loopback, link-local and
 * other reserved addresses are refused.
 */
class BoxFinder
{
    /** The most subnets one search reads, whatever the setting says. */
    private const MAX_SUBNETS = 4;

    /** The most rows one search returns. */
    private const MAX_ROWS = 50;

    public function __construct(private readonly FederationDiscoveryService $discovery) {}

    /** The home-network ranges one search reads, in order. */
    public function subnets(?string $callerIp): array
    {
        $range = fn (string $ip) => implode('.', array_slice(explode('.', $ip), 0, 3)).'.0/24';
        $own = $this->ownAddresses();
        $lan = trim((string) parse_url((string) BoxAddress::lan(), PHP_URL_HOST), '[]');
        $inContainer = filter_var($lan, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && ! in_array($lan, $own, true);
        // The box's own screen reaches the app through the container gateway, so its caller is in this list too.
        $skip = $inContainer ? array_diff(array_map($range, $own), [$range($lan)]) : [];
        $ips = [$lan, (string) $callerIp, ...$own];
        $out = [];
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || str_starts_with($ip, '127.') || ! StartPointAccess::privateAddress($ip)) {
                continue;
            }
            $cidr = $range($ip);
            if (! in_array($cidr, $skip, true)) {
                $out[$cidr] = $cidr;
            }
        }
        $limit = max(1, min(self::MAX_SUBNETS, (int) config('cga.first_start.max_subnets', 2)));

        return array_slice(array_values($out), 0, $limit);
    }

    /** Seconds one search may take. */
    public function budget(): int
    {
        return max(2, min(30, (int) config('cga.first_start.find_seconds', 10)));
    }

    /**
     * Searches the home network once.
     *
     * @return array{boxes: list<array<string, mixed>>, looked_at: list<string>, seconds: float, stopped_early: bool}
     */
    public function search(?string $callerIp): array
    {
        $started = microtime(true);
        $deadline = $started + $this->budget();
        $subnets = $this->subnets($callerIp);
        $found = [];
        $stopped = false;
        foreach ($subnets as $cidr) {
            if (microtime(true) >= $deadline) {
                $stopped = true;
                break;
            }
            try {
                foreach ($this->discovery->discoverOnLan($cidr, $deadline) as $candidate) {
                    $found[] = $candidate;
                }
            } catch (\InvalidArgumentException) {
                // A range the sweep refuses is skipped. subnets() only gives private /24 ranges.
            }
        }

        return ['boxes' => $this->rows($found), 'looked_at' => $subnets, 'seconds' => round(microtime(true) - $started, 2),
            'stopped_early' => $stopped || microtime(true) >= $deadline];
    }

    /**
     * Reads the box at one typed address. Without a scheme it tries https, then http, then http on
     * the sweep port. At most three reads.
     *
     * @return array{boxes: list<array<string, mixed>>, error: ?string}
     */
    public function typed(string $address): array
    {
        $address = trim($address);
        if ($address === '' || strlen($address) > 300) {
            return ['boxes' => [], 'error' => 'address'];
        }
        $hasScheme = preg_match('#^[a-z][a-z0-9+.-]*://#i', $address) === 1;
        $first = NodeConnect::baseUrl($address);
        if ($first === null) {
            return ['boxes' => [], 'error' => 'address'];
        }
        $tries = [$first];
        if (! $hasScheme) {
            $p = parse_url($first);
            $host = (string) ($p['host'] ?? '');
            $port = isset($p['port']) ? ':'.(int) $p['port'] : '';
            $tries[] = 'http://'.$host.$port;
            if ($port === '') {
                $sweep = (int) (((array) config('cga.federation_lan_discovery_ports', ['8080']))[0] ?? 8080);
                $tries[] = 'http://'.$host.':'.($sweep >= 1 && $sweep <= 65535 ? $sweep : 8080);
            }
        }
        foreach (array_slice(array_values(array_unique($tries)), 0, 3) as $base) {
            $candidate = $this->discovery->probeTyped($base, 3);
            if ($candidate !== null) {
                return ['boxes' => $this->rows([$candidate]), 'error' => null];
            }
        }

        return ['boxes' => [], 'error' => 'no_box'];
    }

    /**
     * One row per box: the name and kind the box reported, the address this box reached it at, and the
     * address the box states for itself. This box itself is left out. Deduped by box id.
     *
     * @param  list<array<string, mixed>>  $candidates
     * @return list<array{server_id: ?string, name: ?string, address: string, stated_address: ?string, kind: ?string, accepting_joins: bool}>
     */
    private function rows(array $candidates): array
    {
        $self = '';
        try {
            $self = strtolower((string) (\App\Models\InstanceSettings::query()->value('server_id') ?? ''));
        } catch (\Throwable) {
            // A fresh box with no identity yet lists every box it finds.
        }
        $out = [];
        foreach ($candidates as $c) {
            $id = strtolower((string) ($c['server_id'] ?? ''));
            if ($self !== '' && $id === $self) {
                continue;
            }
            $key = $id !== '' ? $id : (string) ($c['reached'] ?? $c['url']);
            if (isset($out[$key])) {
                continue;
            }
            $out[$key] = [
                'server_id' => $id !== '' ? $id : null,
                'name' => $c['reported_name'] ?? null,
                'address' => (string) ($c['reached'] ?? $c['url']),
                'stated_address' => ($c['url'] ?? null) !== ($c['reached'] ?? null) ? (string) $c['url'] : null,
                'kind' => $c['node_kind'] ?? null,
                'accepting_joins' => (bool) ($c['accepting_joins'] ?? false),
            ];
            if (count($out) >= self::MAX_ROWS) {
                break;
            }
        }

        return array_values($out);
    }

    /** The private IPv4 addresses of this machine. Empty when PHP cannot read them. */
    protected function ownAddresses(): array
    {
        if (! function_exists('net_get_interfaces')) {
            return [];
        }
        $out = [];
        foreach ((array) (@net_get_interfaces() ?: []) as $iface) {
            foreach ((array) ($iface['unicast'] ?? []) as $u) {
                $ip = (string) ($u['address'] ?? '');
                if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                    $out[] = $ip;
                }
            }
        }

        return $out;
    }
}
