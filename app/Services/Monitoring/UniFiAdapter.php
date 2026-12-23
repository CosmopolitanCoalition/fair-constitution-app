<?php

namespace App\Services\Monitoring;

use Illuminate\Http\Client\PendingRequest;

/**
 * Lane monitoring (W-0739): every address and field name the node uses with a UniFi controller, in one place.
 *
 * Seen on a real self-hosted UniFi Network Application 10.6.109 on 2026-12-23 (work row W-0739),
 * with no key: it serves /integration/v1/sites with no prefix, and it answers a path under
 * /proxy/network (the prefix of a UniFi console) with a web page, code 200. So the read first
 * finds the prefix (see prefix()).
 *
 * UNVERIFIED: the fields of a site, a device, a client and the health answer below follow the
 * UniFi Network integration API (an API key in the X-API-KEY header, offset and limit) and the
 * older site health call. They were not read from a real controller that holds devices: that
 * needs the owner's own controller and key. Change them here, and only here, when a real
 * controller answers differently.
 *
 * The client comes from Integrations::client with the connector template resources/connectors/unifi.json:
 * the owner's own controller address and read-only key. The node only reads.
 */
class UniFiAdapter
{
    /**
     * The start of every path, by the kind of controller. A UniFi console (UniFi OS) serves the
     * Network application under /proxy/network. The self-hosted UniFi Network Application serves
     * the same paths with no prefix, and answers an unknown path with its web page (HTML, code 200).
     */
    public const PREFIXES = ['/proxy/network', ''];

    public const SITES = '/integration/v1/sites';

    public const DEVICES = '/integration/v1/sites/{site}/devices';

    public const CLIENTS = '/integration/v1/sites/{site}/clients';

    /** The older health call. It takes the short site name, not the site id. */
    public const HEALTH = '/api/s/{name}/stat/health';

    /** The fields of a page answer. */
    public const PAGE_FIELDS = ['rows' => 'data', 'total' => 'totalCount'];

    /** The fields of one site. "reference" is the short name (for example "default"). */
    public const SITE_FIELDS = ['id' => 'id', 'reference' => 'internalReference', 'name' => 'name'];

    /** The fields of one device. "uplink" is a path inside the device. */
    public const DEVICE_FIELDS = ['id' => 'id', 'name' => 'name', 'model' => 'model', 'mac' => 'macAddress', 'state' => 'state', 'features' => 'features', 'uplink' => 'uplink.deviceId'];

    /** The device states that mean online. Any other state counts as offline. */
    public const ONLINE = ['online', 'connected'];

    /** The feature names that tell the kind of a device. */
    public const KIND_FEATURES = ['accessPoint' => 'access_point', 'switching' => 'switch', 'gateway' => 'gateway'];

    /** Model names that start with one of these are gateways when the features do not say. */
    public const GATEWAY_MODELS = ['UDM', 'UXG', 'USG', 'UCG', 'UDR', 'UDW'];

    /** The fields of one client. */
    public const CLIENT_FIELDS = ['mac' => 'macAddress', 'name' => 'name', 'network' => 'networkName'];

    /** The fields of the health answer: one row for each part of the network. */
    public const HEALTH_FIELDS = ['rows' => 'data', 'part' => 'subsystem', 'status' => 'status', 'wan' => 'wan', 'ok' => 'ok'];

    /**
     * The prefix this controller answers under: the first of PREFIXES whose site list answers as
     * JSON. A web page in place of JSON means the path is not there. A refused key throws.
     */
    public function prefix(PendingRequest $client): string
    {
        $status = 0;
        foreach (self::PREFIXES as $prefix) {
            $r = $client->get($prefix.self::SITES, ['offset' => 0, 'limit' => 1]);
            $status = $r->status();
            $json = is_array($r->json());
            if ($r->successful() && $json) {
                return $prefix;
            }
            if (in_array($status, [401, 403], true) && ($json || $prefix === '')) {
                throw new MonitorReadFailed(__('The UniFi controller refused the key.'));
            }
        }

        throw new MonitorReadFailed($status >= 200 && $status < 300 ? __('The address answers, but not as a UniFi Network controller. Check the address and the port.')
            : __('The UniFi controller answered with :status.', ['status' => $status]));
    }

    /**
     * The site id for the short site name the owner gave (or "default"). Null when the controller has no such site.
     */
    public function siteId(PendingRequest $client, string $name, string $prefix): ?string
    {
        $r = $client->get($prefix.self::SITES, ['offset' => 0, 'limit' => 200]);
        $rows = $this->rows($r);
        foreach ($rows as $site) {
            $f = self::SITE_FIELDS;
            if (in_array($name, [(string) ($site[$f['reference']] ?? ''), (string) ($site[$f['name']] ?? '')], true)) {
                return (string) ($site[$f['id']] ?? '') ?: null;
            }
        }

        // A controller with one site uses it.
        return count($rows) === 1 ? ((string) ($rows[0][self::SITE_FIELDS['id']] ?? '') ?: null) : null;
    }

    /**
     * The devices of a site, read in bounded pages.
     *
     * @return array{items: list<array{id: string, name: string, model: ?string, mac: ?string, online: bool, kind: string, uplink: ?string}>, complete: bool}
     */
    public function devices(PendingRequest $client, string $siteId, int $pageSize, int $maxPages, string $prefix): array
    {
        $out = [];
        $complete = $this->paged($client, $prefix.str_replace('{site}', rawurlencode($siteId), self::DEVICES), $pageSize, $maxPages, function (array $d) use (&$out) {
            $f = self::DEVICE_FIELDS;
            $id = (string) ($d[$f['id']] ?? '');
            if ($id === '') {
                return;
            }
            $model = isset($d[$f['model']]) ? mb_substr((string) $d[$f['model']], 0, 60) : null;
            $uplink = data_get($d, $f['uplink']);
            $out[] = [
                'id' => mb_substr($id, 0, 64), 'name' => mb_substr((string) ($d[$f['name']] ?? '') ?: ($model ?? $id), 0, 120), 'model' => $model,
                'mac' => isset($d[$f['mac']]) ? mb_substr((string) $d[$f['mac']], 0, 32) : null,
                'online' => in_array(mb_strtolower((string) ($d[$f['state']] ?? '')), self::ONLINE, true),
                'kind' => self::kindOf((array) ($d[$f['features']] ?? []), $model),
                'uplink' => is_scalar($uplink) && (string) $uplink !== '' ? mb_substr((string) $uplink, 0, 64) : null,
            ];
        });

        return ['items' => $out, 'complete' => $complete];
    }

    /**
     * The clients of a site, read in bounded pages.
     *
     * @return list<array{mac: string, name: ?string, network: ?string}>
     */
    public function clients(PendingRequest $client, string $siteId, int $pageSize, int $maxPages, string $prefix): array
    {
        $out = [];
        $this->paged($client, $prefix.str_replace('{site}', rawurlencode($siteId), self::CLIENTS), $pageSize, $maxPages, function (array $c) use (&$out) {
            $f = self::CLIENT_FIELDS;
            $mac = mb_strtolower(trim((string) ($c[$f['mac']] ?? '')));
            if ($mac === '') {
                return;
            }
            $out[] = ['mac' => mb_substr($mac, 0, 32), 'name' => isset($c[$f['name']]) ? mb_substr((string) $c[$f['name']], 0, 120) : null,
                'network' => isset($c[$f['network']]) ? mb_substr((string) $c[$f['network']], 0, 80) : null];
        });

        return $out;
    }

    /** True when the internet line is up, false when it is down, null when the controller does not say. */
    public function wanUp(PendingRequest $client, string $siteName, string $prefix): ?bool
    {
        $f = self::HEALTH_FIELDS;
        $r = $client->get($prefix.str_replace('{name}', rawurlencode($siteName), self::HEALTH));
        if (! $r->successful() || ! is_array($r->json())) {
            return null;
        }
        foreach ((array) $r->json($f['rows'], []) as $part) {
            if (is_array($part) && ($part[$f['part']] ?? null) === $f['wan']) {
                return ($part[$f['status']] ?? null) === $f['ok'];
            }
        }

        return null;
    }

    /** The kind of a device from its features, or from its model name. A gateway is told first: it often switches and serves Wi-Fi too. */
    public static function kindOf(array $features, ?string $model): string
    {
        $has = fn (string $f) => in_array($f, $features, true) || array_key_exists($f, $features);
        if ($has('gateway')) {
            return 'gateway';
        }
        foreach (self::GATEWAY_MODELS as $prefix) {
            if ($model !== null && str_starts_with(strtoupper($model), $prefix)) {
                return 'gateway';
            }
        }
        foreach (self::KIND_FEATURES as $feature => $kind) {
            if ($has($feature)) {
                return $kind;
            }
        }

        return 'other';
    }

    /**
     * Reads one list in pages of offset and limit and hands each row to $each. True when the read reached the end.
     */
    private function paged(PendingRequest $client, string $path, int $pageSize, int $maxPages, callable $each): bool
    {
        for ($page = 0; $page < $maxPages; $page++) {
            $r = $client->get($path, ['offset' => $page * $pageSize, 'limit' => $pageSize]);
            $rows = $this->rows($r);
            foreach ($rows as $row) {
                $each($row);
            }
            $total = $r->json(self::PAGE_FIELDS['total']);
            if (count($rows) < $pageSize || (is_numeric($total) && ($page + 1) * $pageSize >= (int) $total)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array<string, mixed>> */
    private function rows(\Illuminate\Http\Client\Response $r): array
    {
        if (! $r->successful()) {
            throw new MonitorReadFailed($r->status() === 401 || $r->status() === 403
                ? __('The UniFi controller refused the key.') : __('The UniFi controller answered with :status.', ['status' => $r->status()]));
        }
        $rows = $r->json(self::PAGE_FIELDS['rows']);

        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }
}
