<?php

namespace App\Services\Reach;

use App\Jobs\Node\RunNetworkCheckJob;
use App\Services\Node\BoxAddress;
use App\Services\Node\BoxControl;
use App\Services\Node\PublicAccess;
use App\Support\ReaderLanguage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane S2 (wn-reach-check) - "can this box be reached from outside, and what do I do".
 *
 * Like the firewall checker a phone-system installer runs, in plain words. The checks run on the
 * queue one after the other, each bounded by a timeout, and each row is written as soon as it ends,
 * so the page shows progress. Each check ends pass, fail or unknown with a reason key and values.
 * The verdict names ONE way for this box: already reachable, open two ports, or use a tunnel.
 *
 * Nothing here opens a port. UPnP and NAT-PMP are only asked for the router's outside address.
 */
class NetworkCheck
{
    /** The checks, in the order they run. Later checks read what earlier ones found. */
    public const CHECKS = ['local', 'gateway', 'public', 'upnp', 'cgnat', 'double_nat', 'dns', 'ports', 'tunnel'];

    public const WAYS = ['reachable', 'open_ports', 'tunnel'];

    public function __construct(
        private readonly NetworkProbe $probe,
        private readonly PeerPortCheck $peers,
        private readonly PublicAccess $access,
        private readonly RouterGuide $guide,
        private readonly BoxControl $box,
    ) {}

    public function ready(): bool
    {
        return Schema::hasTable('node_network_checks');
    }

    /**
     * Starts a run on the queue and returns its id. A run that is still going is returned instead of
     * a second one. A run older than the stale limit never blocks: it is closed as failed first.
     */
    public function start(?string $userId): string
    {
        $staleBefore = now()->subMinutes(max(1, (int) config('cga.network_check.stale_minutes', 5)));
        DB::table('node_network_checks')->whereIn('status', ['queued', 'running'])->where('created_at', '<', $staleBefore)
            ->update(['status' => 'failed', 'finished_at' => now(), 'updated_at' => now()]);
        $open = DB::table('node_network_checks')->whereIn('status', ['queued', 'running'])->orderByDesc('created_at')->value('id');
        if ($open !== null) {
            return (string) $open;
        }
        $id = (string) Str::uuid();
        DB::table('node_network_checks')->insert([
            'id' => $id, 'started_by' => $userId, 'status' => 'queued',
            'checks' => json_encode(array_map(fn ($c) => ['id' => $c, 'state' => 'waiting', 'reason' => null, 'params' => []], self::CHECKS)),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        RunNetworkCheckJob::dispatch($id);

        return $id;
    }

    /** Runs every check of one run, writing each row as it ends, then the verdict. */
    public function run(string $id): void
    {
        $row = DB::table('node_network_checks')->where('id', $id)->first();
        if (! $row || in_array($row->status, ['done', 'failed'], true)) {
            return;
        }
        $rows = json_decode((string) $row->checks, true) ?: [];
        DB::table('node_network_checks')->where('id', $id)->update(['status' => 'running', 'started_at' => now(), 'updated_at' => now()]);
        $ctx = [];
        foreach (self::CHECKS as $i => $check) {
            $rows[$i] = ['id' => $check, 'state' => 'running', 'reason' => null, 'params' => []];
            $this->write($id, $rows);
            try {
                $result = $this->runOne($check, $ctx);
            } catch (\Throwable) {
                $result = self::unknown('error');
            }
            $rows[$i] = ['id' => $check] + $result;
            $this->write($id, $rows);
        }
        DB::table('node_network_checks')->where('id', $id)->update([
            'status' => 'done', 'verdict' => json_encode($this->verdict($rows, $ctx)), 'finished_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Runs one check. $ctx carries what earlier checks found.
     *
     * @param  array<string, mixed>  $ctx
     * @return array{state: string, reason: string, params: array<string, mixed>}
     */
    public function runOne(string $check, array &$ctx): array
    {
        return match ($check) {
            'local' => $this->checkLocal($ctx),
            'gateway' => $this->checkGateway($ctx),
            'public' => $this->checkPublic($ctx),
            'upnp' => $this->checkUpnp($ctx),
            'cgnat' => $this->checkCgnat($ctx),
            'double_nat' => $this->checkDoubleNat($ctx),
            'dns' => $this->checkDns($ctx),
            'ports' => $this->checkPorts($ctx),
            'tunnel' => $this->checkTunnel($ctx),
            default => self::unknown('error'),
        };
    }

    /** @return array<string, mixed>|null the newest run, for the page */
    public function latest(): ?array
    {
        if (! $this->ready()) {
            return null;
        }
        $row = DB::table('node_network_checks')->orderByDesc('created_at')->first();

        return $row ? $this->present($row) : null;
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        $row = DB::table('node_network_checks')->where('id', $id)->first();

        return $row ? $this->present($row) : null;
    }

    /** @return array<string, mixed> */
    public function present(object $row): array
    {
        $at = fn ($v) => $v ? Carbon::parse($v)->toIso8601String() : null;

        return [
            'id' => (string) $row->id,
            'status' => (string) $row->status,
            'checks' => json_decode((string) $row->checks, true) ?: [],
            'verdict' => $row->verdict ? json_decode((string) $row->verdict, true) : null,
            'created_at' => $at($row->created_at),
            'finished_at' => $at($row->finished_at),
        ];
    }

    // ── the checks ────────────────────────────────────────────────────────────

    /** The addresses of this box on the home network. */
    private function checkLocal(array &$ctx): array
    {
        $all = array_values(array_filter($this->probe->addresses(), fn ($ip) => ! self::isLoopbackOrLinkLocal($ip)));
        $lanHost = parse_url((string) BoxAddress::lan(), PHP_URL_HOST);
        $lanHost = is_string($lanHost) ? trim($lanHost, '[]') : null;
        $home = $lanHost !== null && filter_var($lanHost, FILTER_VALIDATE_IP) ? $lanHost : null;
        if ($home === null) {
            // The helper on the host sees the real network, so its address needs no container-range test.
            $home = array_values(array_filter($this->box->network()['addresses'] ?? [], self::isPrivate(...)))[0] ?? null;
        }
        if ($home === null) {
            foreach ($all as $ip) {
                if (self::isPrivate($ip) && ! self::isContainerRange($ip)) {
                    $home = $ip;
                    break;
                }
            }
        }
        $ctx['box'] = $home;
        // The home address is not on this machine's own interfaces: the app runs inside a container.
        $ctx['container'] = $home === null || ! in_array($home, $all, true);
        if ($home !== null) {
            return self::pass('local_found', ['address' => $home]);
        }
        if ($all !== []) {
            return self::unknown('local_container', ['addresses' => ReaderLanguage::list(array_slice($all, 0, 4))]);
        }

        return self::fail('local_none');
    }

    /**
     * The default gateway from the route table. Inside a container this is the container's own; then the
     * helper on the host names the router. A real home network can use 172.16.0.0/12 too, so the
     * container-range test is not for the helper's answer.
     */
    private function checkGateway(array &$ctx): array
    {
        $table = $this->probe->routeTable();
        if ($table === null) {
            return self::unknown('gateway_unreadable');
        }
        $gw = self::defaultGateway($table);
        if ($gw === null) {
            return self::fail('gateway_none');
        }
        if (self::isContainerRange($gw)) {
            $ctx['container'] = true;
            $router = $this->box->network()['gateway'] ?? null;
            if ($router === null) {
                // The English sentence shows no address. The translated ones still name {address}.
                return self::unknown('gateway_container', ['address' => $gw]);
            }
            $gw = $router;
        }
        $ctx['gateway'] = $gw;

        return self::pass('gateway_found', ['address' => $gw]);
    }

    /** The public address as a neutral echo address sees it. The request carries no data of the person. */
    private function checkPublic(array &$ctx): array
    {
        $url = trim((string) config('cga.network_check.echo_url', ''));
        if ($url === '') {
            return self::unknown('public_off');
        }
        $t = $this->timeout();
        try {
            $res = Http::timeout($t)->connectTimeout($t)->withoutRedirecting()->withHeaders(['User-Agent' => 'network-check'])->get($url);
        } catch (ConnectionException) {
            return self::fail('public_no_internet');
        }
        $ip = trim(mb_substr((string) $res->body(), 0, 64));
        if (! $res->successful() || ! filter_var($ip, FILTER_VALIDATE_IP)) {
            return self::unknown('public_unclear');
        }
        $ctx['public'] = $ip;

        return self::pass('public_found', ['address' => $ip]);
    }

    /** Whether the router answers UPnP or NAT-PMP, and what it says its outside address is. Read only. */
    private function checkUpnp(array &$ctx): array
    {
        if (! empty($ctx['container']) && empty($ctx['gateway'])) {
            return self::unknown('upnp_container');
        }
        $t = min(3.0, $this->timeout());
        $via = [];
        if (! empty($ctx['gateway']) && ($wan = $this->probe->natPmpExternal((string) $ctx['gateway'], $t)) !== null) {
            $ctx['wan'] = $wan;
            $via[] = 'NAT-PMP';
        }
        $location = $this->probe->ssdpLocation($t);
        if ($location !== null && ($upnp = $this->upnpDevice($location)) !== null) {
            $ctx['router_about'] = $upnp['about'];
            if (! isset($ctx['wan']) && $upnp['wan'] !== null) {
                $ctx['wan'] = $upnp['wan'];
            }
            $via[] = 'UPnP';
        }
        if ($via === []) {
            return self::unknown('upnp_no_answer');
        }
        $params = ['via' => ReaderLanguage::list($via)];
        if (isset($ctx['wan'])) {
            $params['address'] = $ctx['wan'];
        }
        if (! empty($ctx['router_about'])) {
            $params['router'] = implode(' ', array_slice($ctx['router_about'], 0, 2));
        }

        return self::pass(isset($ctx['wan']) ? 'upnp_yes' : 'upnp_yes_no_address', $params);
    }

    /** Carrier-grade NAT: the provider shares one outside address between homes. */
    private function checkCgnat(array &$ctx): array
    {
        $pub = $ctx['public'] ?? null;
        $wan = $ctx['wan'] ?? null;
        if ($pub !== null && self::isCgnat($pub)) {
            return self::fail('cgnat_public_shared', ['address' => $pub]);
        }
        if ($wan !== null && self::isCgnat($wan)) {
            return self::fail('cgnat_yes', ['address' => $wan]);
        }
        if ($pub === null) {
            return self::unknown('cgnat_no_public');
        }
        if ($wan === null) {
            return self::unknown('cgnat_no_router');
        }
        if ($wan === $pub) {
            return self::pass('cgnat_no', ['address' => $pub]);
        }
        if (self::isPrivate($wan)) {
            return self::unknown('cgnat_behind_router');
        }

        return self::unknown('cgnat_mismatch', ['router' => $wan, 'address' => $pub]);
    }

    /** Two routers in a row: the router's outside address is itself a home-network address. */
    private function checkDoubleNat(array &$ctx): array
    {
        $pub = $ctx['public'] ?? null;
        $wan = $ctx['wan'] ?? null;
        if ($wan !== null && self::isPrivate($wan) && ! self::isCgnat($wan)) {
            return self::fail('double_nat_yes', ['address' => $wan]);
        }
        if ($wan !== null && $pub !== null && $wan === $pub) {
            return self::pass('double_nat_no');
        }

        return self::unknown($wan === null ? 'double_nat_no_router' : 'double_nat_unclear');
    }

    /** The box's chosen name resolves, and to which address. */
    private function checkDns(array &$ctx): array
    {
        $row = $this->access->ready() ? $this->access->row() : null;
        $name = $row ? PublicAccess::host((string) $row->public_host) : null;
        $ctx['method'] = $row->method ?? null;
        $ctx['name'] = $name;
        if ($name === null) {
            return self::unknown('dns_no_name');
        }
        if (filter_var($name, FILTER_VALIDATE_IP)) {
            return self::pass('dns_is_address', ['name' => $name]);
        }
        $ips = $this->probe->resolve($name);
        if ($ips === []) {
            return self::fail('dns_none', ['name' => $name]);
        }
        $ctx['dns'] = $ips;
        $list = ReaderLanguage::list(array_slice($ips, 0, 4));
        $pub = $ctx['public'] ?? null;
        if (($row->method ?? null) === 'address' && $pub !== null && ! in_array($pub, $ips, true)) {
            return self::fail('dns_elsewhere', ['name' => $name, 'addresses' => $list, 'address' => $pub]);
        }

        return self::pass('dns_found', ['name' => $name, 'addresses' => $list]);
    }

    /** Ports 80 and 443 from outside, tried by a linked node. Unknown when no linked node can try. */
    private function checkPorts(array &$ctx): array
    {
        $r = $this->peers->ask();
        if ($r === null) {
            return self::unknown('ports_no_peer');
        }
        if (($r['state'] ?? null) === 'silent') {
            return self::unknown('ports_peer_silent');
        }
        if (($r['state'] ?? null) === 'private') {
            return self::unknown('ports_peer_private');
        }
        $ports = (array) ($r['ports'] ?? []);
        $ctx['ports'] = $ports;
        $closed = array_keys(array_filter($ports, fn ($ok) => $ok !== true));
        if ($closed === []) {
            return self::pass('ports_open');
        }

        return self::fail(count($closed) === count($ports) ? 'ports_closed' : 'ports_one_closed', ['ports' => ReaderLanguage::list($closed)]);
    }

    /** Whether the tunnel answers as this box, when a tunnel is set. */
    private function checkTunnel(array &$ctx): array
    {
        if (($ctx['method'] ?? null) !== 'tunnel' || ($ctx['name'] ?? null) === null) {
            return self::unknown('tunnel_none');
        }
        $result = $this->access->check();
        if (($result['status'] ?? null) === 'reachable') {
            return self::pass('tunnel_up', ['name' => $ctx['name']]);
        }

        return self::fail('tunnel_down', ['name' => $ctx['name'], 'status' => (string) ($result['status'] ?? 'not_reachable')]);
    }

    // ── the verdict ───────────────────────────────────────────────────────────

    /**
     * ONE way for this box, the reason, and the steps.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $ctx
     * @return array<string, mixed>
     */
    public function verdict(array $rows, array $ctx = []): array
    {
        $s = [];
        foreach ($rows as $r) {
            $s[$r['id'] ?? ''] = $r['state'] ?? 'unknown';
        }
        $st = fn (string $id) => $s[$id] ?? 'unknown';

        if ($st('tunnel') === 'pass') {
            [$way, $reason] = ['reachable', 'tunnel_up'];
        } elseif ($st('ports') === 'pass') {
            [$way, $reason] = ['reachable', 'ports_open'];
        } elseif ($st('cgnat') === 'fail') {
            [$way, $reason] = ['tunnel', 'cgnat'];
        } elseif ($st('double_nat') === 'fail') {
            [$way, $reason] = ['tunnel', 'double_nat'];
        } elseif ($st('public') !== 'pass') {
            [$way, $reason] = ['tunnel', 'no_public'];
        } elseif ($st('cgnat') === 'pass' && $st('double_nat') === 'pass') {
            [$way, $reason] = ['open_ports', 'router_ok'];
        } else {
            // The router could not be asked. The way that needs no router change works in every case.
            [$way, $reason] = ['tunnel', 'unsure'];
        }

        $router = null;
        $steps = [];
        $notes = [];
        if ($way === 'open_ports') {
            $entry = $this->guide->router((array) ($ctx['router_about'] ?? []));
            $router = ['id' => $entry['id'], 'name' => $entry['name'], 'matched' => (bool) ($entry['matched'] ?? false)];
            $steps = $this->guide->fill((array) ($entry['steps']['open_ports'] ?? []), $ctx['box'] ?? null, $ctx['gateway'] ?? null);
            $notes = array_values((array) ($entry['notes'] ?? []));
        } elseif ($way === 'tunnel') {
            $provider = in_array($reason, ['cgnat', 'double_nat'], true) ? $this->guide->provider($reason) : null;
            if ($provider !== null) {
                $router = ['id' => $provider['id'], 'name' => $provider['name'], 'matched' => true];
                $steps = array_values((array) ($provider['steps']['tunnel'] ?? []));
                $notes = array_values((array) ($provider['notes'] ?? []));
            }
        }

        return [
            'way' => $way,
            'reason' => $reason,
            // Text from the router list, in the language of the person (RouterGuide). The tunnel steps of the page are translated keys.
            'steps' => $steps,
            'notes' => $notes,
            'router' => $router,
            'tunnel_page' => '/node/reach',
        ];
    }

    // ── address helpers ───────────────────────────────────────────────────────

    /** 100.64.0.0/10, the shared address space of carrier-grade NAT (RFC 6598). */
    public static function isCgnat(string $ip): bool
    {
        return self::inCidr($ip, '100.64.0.0', 10);
    }

    /** A home-network address: RFC 1918, or an IPv6 unique local address. */
    public static function isPrivate(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return self::inCidr($ip, '10.0.0.0', 8) || self::inCidr($ip, '172.16.0.0', 12) || self::inCidr($ip, '192.168.0.0', 16);
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) && preg_match('/^f[cd]/i', $ip) === 1;
    }

    /** An address that can be reached on the internet: not private, not reserved, not shared. */
    public static function isPublic(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && ! self::isCgnat($ip);
    }

    /** The 172.16.0.0/12 range, where container networks put their own addresses. */
    public static function isContainerRange(string $ip): bool
    {
        return self::inCidr($ip, '172.16.0.0', 12);
    }

    public static function isLoopbackOrLinkLocal(string $ip): bool
    {
        return $ip === '::1' || self::inCidr($ip, '127.0.0.0', 8) || self::inCidr($ip, '169.254.0.0', 16) || preg_match('/^fe[89ab]/i', $ip) === 1;
    }

    /** The default gateway out of a Linux /proc/net/route text. */
    public static function defaultGateway(string $table): ?string
    {
        foreach (preg_split('/\R/', $table) ?: [] as $line) {
            $cols = preg_split('/\s+/', trim($line)) ?: [];
            if (count($cols) < 3 || $cols[1] !== '00000000' || preg_match('/^[0-9A-Fa-f]{8}$/', $cols[2]) !== 1 || $cols[2] === '00000000') {
                continue;
            }
            // The kernel prints the address in host order (little-endian): 0101A8C0 is 192.168.1.1.
            return implode('.', array_reverse(array_map('hexdec', str_split($cols[2], 2))));
        }

        return null;
    }

    private static function inCidr(string $ip, string $net, int $bits): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }
        $mask = $bits === 0 ? 0 : (~0 << (32 - $bits)) & 0xFFFFFFFF;

        return (ip2long($ip) & $mask) === (ip2long($net) & $mask);
    }

    // ── UPnP, read only ───────────────────────────────────────────────────────

    /**
     * Reads the router's description at a home-network address and asks its outside address.
     * Only an http address on the home network is read; the control address must be on the same host.
     *
     * @return array{about: list<string>, wan: ?string}|null
     */
    private function upnpDevice(string $location): ?array
    {
        $p = parse_url($location);
        if (! is_array($p) || ($p['scheme'] ?? '') !== 'http' || ! isset($p['host']) || ! self::isPrivate((string) $p['host'])) {
            return null;
        }
        $t = min(3.0, $this->timeout());
        $base = 'http://'.$p['host'].(isset($p['port']) ? ':'.(int) $p['port'] : '');
        try {
            $xml = Http::timeout($t)->connectTimeout($t)->withoutRedirecting()->get($location)->body();
        } catch (\Throwable) {
            return null;
        }
        $about = [];
        foreach (['manufacturer', 'modelName', 'friendlyName'] as $tag) {
            if (preg_match('#<'.$tag.'>([^<]{1,120})</'.$tag.'>#i', $xml, $m) === 1) {
                $about[] = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_XML1));
            }
        }
        $wan = null;
        if (preg_match_all('#<service>(.*?)</service>#is', $xml, $services)) {
            foreach ($services[1] as $svc) {
                if (preg_match('#<serviceType>(urn:schemas-upnp-org:service:WAN(?:IP|PPP)Connection:\d)</serviceType>#i', $svc, $type) !== 1
                    || preg_match('#<controlURL>([^<]+)</controlURL>#i', $svc, $ctl) !== 1) {
                    continue;
                }
                $control = trim($ctl[1]);
                $control = str_starts_with($control, 'http') ? $control : $base.'/'.ltrim($control, '/');
                if (parse_url($control, PHP_URL_HOST) !== $p['host']) {
                    continue;
                }
                $wan = $this->upnpExternal($control, $type[1], $t);
                if ($wan !== null) {
                    break;
                }
            }
        }

        return ['about' => $about, 'wan' => $wan];
    }

    private function upnpExternal(string $control, string $serviceType, float $t): ?string
    {
        $body = '<?xml version="1.0"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" s:encodingStyle="http://schemas.xmlsoap.org/soap/encoding/">'
            .'<s:Body><u:GetExternalIPAddress xmlns:u="'.$serviceType.'"/></s:Body></s:Envelope>';
        try {
            $res = Http::timeout($t)->connectTimeout($t)->withoutRedirecting()
                ->withHeaders(['SOAPAction' => '"'.$serviceType.'#GetExternalIPAddress"'])
                ->withBody($body, 'text/xml; charset="utf-8"')->post($control);
        } catch (\Throwable) {
            return null;
        }
        if (preg_match('#<NewExternalIPAddress>([^<]+)</NewExternalIPAddress>#i', $res->body(), $m) !== 1) {
            return null;
        }
        $ip = trim($m[1]);

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }

    private function timeout(): float
    {
        return max(0.5, (float) config('cga.network_check.timeout_seconds', 5));
    }

    /** @param  array<string, mixed>  $params */
    private static function pass(string $reason, array $params = []): array
    {
        return ['state' => 'pass', 'reason' => $reason, 'params' => $params];
    }

    /** @param  array<string, mixed>  $params */
    private static function fail(string $reason, array $params = []): array
    {
        return ['state' => 'fail', 'reason' => $reason, 'params' => $params];
    }

    /** @param  array<string, mixed>  $params */
    private static function unknown(string $reason, array $params = []): array
    {
        return ['state' => 'unknown', 'reason' => $reason, 'params' => $params];
    }

    private function write(string $id, array $rows): void
    {
        DB::table('node_network_checks')->where('id', $id)->update(['checks' => json_encode($rows), 'updated_at' => now()]);
    }
}
