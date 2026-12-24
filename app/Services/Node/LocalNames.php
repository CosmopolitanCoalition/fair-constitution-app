<?php

namespace App\Services\Node;

use App\Models\FederationPeer;
use App\Services\NodeMail\NodeMailDomains;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * W-0673, W-0824 - the names of the boxes at home, as the DNS server of the home network must answer them.
 *
 * At home a device asks the firewall or the router for an address. When that answers the name of a box with
 * the home address of the box, the device goes straight to it, with the same name and the same certificate
 * as from outside, also when the internet line is down. Boxes that are linked find each other by name the
 * same way.
 *
 * entries() gives one host override for each name, with the fields the pfSense page asks for (Services, DNS
 * Resolver, Host Overrides). lines() gives the same for every name under a box, as text for the field Custom
 * options. check() asks the DNS server this box uses for each name, and asks each linked box by its name.
 */
class LocalNames
{
    public const CACHE_KEY = 'node-local-names-check';

    private const MAX = 40;

    public function __construct(private readonly DirectPath $direct, private readonly ZoneData $zone, private readonly ReachDocument $reach) {}

    /**
     * about: own (this box), under (a name under this box) or box (a linked box).
     *
     * @return list<array{about: string, name: string, host: string, parent: string, ip: string, note: string, server_id: ?string}>
     */
    public function entries(): array
    {
        $out = [];
        $add = function (string $about, ?string $name, ?string $ip, string $note, ?string $server = null) use (&$out) {
            $name = strtolower(trim((string) $name, '. '));
            if ($ip === null || count($out) >= self::MAX || isset($out[$name]) || ! TlsSites::isName($name) || substr_count($name, '.') < 1) {
                return;
            }
            [$host, $parent] = explode('.', $name, 2);
            $out[$name] = ['about' => $about, 'name' => $name, 'host' => $host, 'parent' => $parent, 'ip' => $ip, 'note' => $note, 'server_id' => $server];
        };
        $ip = $this->direct->homeAddress();
        $own = $this->direct->name();
        $add('own', $own, $ip, __('This box'));
        $add('own', $this->zone->origin(), $ip, __('This box'));
        $add('under', rescue(fn () => app(NodeMailDomains::class)->mailHost(), null, false), $ip, __('The mail server of this box'));
        foreach (rescue(fn () => app(NodeMailDomains::class)->all(), [], false) as $domain) {
            // A household or an organization with a name under this box. An own domain is a web address of its own.
            if ($this->zone->origin() !== null && str_ends_with($domain, '.'.$this->zone->origin())) {
                $add('under', $domain, $ip, __('A name under this box'));
            }
        }
        foreach ($this->boxes() as $box) {
            $add('box', $box['name'], $box['ip'], $box['label'], $box['server_id']);
        }

        return array_values($out);
    }

    /**
     * The linked boxes with a name. ip is null when this box does not know the home address of that box.
     *
     * @return list<array{server_id: string, label: string, name: string, ip: ?string}>
     */
    public function boxes(): array
    {
        $labels = rescue(fn () => FederationPeer::query()->limit(500)->pluck('name', 'server_id')->all(), [], false);
        $out = [];
        foreach ($this->reach->pinnedPeers() as $id => $peer) {
            if (! $peer['trusted'] || count($out) >= self::MAX) {
                continue;
            }
            $name = null;
            $ip = null;
            foreach ([$peer['url'], ...array_column($peer['addresses'], 'url')] as $url) {
                $host = strtolower((string) parse_url($url, PHP_URL_HOST));
                if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                    // Only an address inside a home. The outside address is no answer for the home network.
                    $inside = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE) === false;
                    $ip ??= $inside ? $host : null;
                } elseif (TlsSites::isName($host) && str_contains($host, '.')) {
                    $name ??= $host;
                }
            }
            if ($name === null && $peer['name'] !== null) {
                $root = $this->zone->meshRoot();
                $name = $root === null || str_ends_with($peer['name'], '.'.$root) ? $peer['name'] : $peer['name'].'.'.$root;
            }
            if ($name !== null && str_contains($name, '.')) {
                $out[] = ['server_id' => (string) $id, 'label' => (string) (($labels[$id] ?? '') ?: $name), 'name' => $name, 'ip' => $ip];
            }
        }

        return $out;
    }

    /** The lines for the field Custom Options of the resolver: each box name with every name under it. Null when there is none. */
    public function lines(): ?string
    {
        $out = [];
        foreach ($this->entries() as $e) {
            if ($e['about'] !== 'under') {
                $out[] = 'local-zone: "'.$e['name'].'." redirect';
                $out[] = 'local-data: "'.$e['name'].'. 3600 IN A '.$e['ip'].'"';
            }
        }

        return $out === [] ? null : "server:\n".implode("\n", $out);
    }

    /** @return array<string, mixed> what the page shows */
    public function state(): array
    {
        return [
            'name' => $this->direct->name(), 'home_address' => $this->direct->homeAddress(),
            'entries' => $this->entries(), 'lines' => $this->lines(),
            'unknown' => array_values(array_map(fn ($b) => ['label' => $b['label'], 'name' => $b['name']], array_filter($this->boxes(), fn ($b) => $b['ip'] === null))),
            'last_check' => $this->last(),
        ];
    }

    /** The last check, kept for one day, or null. */
    public function last(): ?array
    {
        $last = Cache::get(self::CACHE_KEY);

        return is_array($last) ? $last : null;
    }

    /**
     * Asks for each name one time. dns: home (the home address), other (another address), none (no answer).
     * box: yes, no, or null for a name of this box.
     *
     * @return array{at: string, ok: bool, names: list<array{name: string, dns: string, box: ?bool}>}
     */
    public function check(): array
    {
        $names = [];
        foreach ($this->entries() as $e) {
            $found = $this->resolve($e['name']);
            $names[] = ['name' => $e['name'], 'dns' => $found === [] ? 'none' : (in_array($e['ip'], $found, true) ? 'home' : 'other'),
                'box' => $e['about'] === 'box' && $found !== [] ? $this->answers($e['name'], (string) $e['server_id']) : null];
        }
        $out = ['at' => now()->toIso8601String(), 'names' => $names,
            'ok' => $names !== [] && array_filter($names, fn ($n) => $n['dns'] !== 'home' || $n['box'] === false) === []];
        Cache::put(self::CACHE_KEY, $out, 86400);

        return $out;
    }

    /** The result of a check in plain words, for the guide and the assistant. */
    public function words(?array $check): string
    {
        if ($check === null) {
            return __('The names at home are not tested yet.');
        }
        if ($check['names'] === []) {
            return __('There is no name to test yet. The box needs a name and its home address first.');
        }
        $lines = [];
        foreach ($check['names'] as $n) {
            $lines[] = match (true) {
                $n['dns'] === 'none' => __(':name gives no address here.', ['name' => $n['name']]),
                $n['dns'] === 'other' => __(':name gives another address than the one at home.', ['name' => $n['name']]),
                $n['box'] === false => __(':name goes to the home address, and that box does not answer by its name.', ['name' => $n['name']]),
                default => __(':name goes straight to its box.', ['name' => $n['name']]),
            };
        }

        return implode(' ', $lines);
    }

    /** @return list<string> the IPv4 addresses the DNS server of this box gives for the name */
    protected function resolve(string $name): array
    {
        $found = @gethostbynamel($name.'.');

        return is_array($found) ? array_values(array_unique($found)) : [];
    }

    /** Does the box with this id answer at its name, with a good certificate? */
    private function answers(string $name, string $serverId): bool
    {
        try {
            $r = Http::timeout(6)->connectTimeout(4)->withoutRedirecting()->acceptJson()->get('https://'.$name.'/api/federation/identity');

            return $r->successful() && $r->json('server_id') === $serverId;
        } catch (\Throwable) {
            return false;
        }
    }
}
