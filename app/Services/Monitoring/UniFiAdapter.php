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
 * The paths and fields of a site, a device, the detail of a device and a client follow the official
 * document of the UniFi Network API, version 10.1.68, read on 2026-12-23:
 * https://apidoc-cdn.ui.com/network/v10.1.68/integration.json
 * That document says three things this class depends on:
 *   The device list does not say how a device is connected. Only the detail of one device holds "uplink".
 *   A client names the device it is on in "uplinkDeviceId". It does not name its network or its signal.
 *   No call says whether the internet line is up.
 *
 * UNVERIFIED: the health answer. It is an older site call the official document does not hold.
 * Change it here, and only here, when a real controller answers differently.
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

    /** One device in detail. Only this answer names the device it is connected to. */
    public const DEVICE = '/integration/v1/sites/{site}/devices/{device}';

    public const CLIENTS = '/integration/v1/sites/{site}/clients';

    /** The older health call. It takes the short site name, not the site id. */
    public const HEALTH = '/api/s/{name}/stat/health';

    /** The fields of a page answer. */
    public const PAGE_FIELDS = ['rows' => 'data', 'total' => 'totalCount'];

    /** The fields of one site. "reference" is the short name (for example "default"). */
    public const SITE_FIELDS = ['id' => 'id', 'reference' => 'internalReference', 'name' => 'name'];

    /** The fields of one device. "uplink" is a path inside the device. */
    public const DEVICE_FIELDS = ['id' => 'id', 'name' => 'name', 'model' => 'model', 'mac' => 'macAddress', 'state' => 'state', 'features' => 'features', 'uplink' => 'uplink.deviceId'];

    /** The device states that mean online. A state that is in neither list counts as offline. */
    public const ONLINE = ['online', 'connected'];

    /** A device that is being set up or gets new software. It is not lost, so its last state is kept and nothing is raised. */
    public const BUSY = ['updating', 'getting_ready', 'adopting', 'pending_adoption'];

    /** The feature names that tell the kind of a device. */
    public const KIND_FEATURES = ['accessPoint' => 'access_point', 'switching' => 'switch', 'gateway' => 'gateway'];

    /** Model names that start with one of these are gateways when the features do not say. */
    public const GATEWAY_MODELS = ['UDM', 'UXG', 'USG', 'UCG', 'UDR', 'UDW'];

    /** The fields of one client. */
    public const CLIENT_FIELDS = ['mac' => 'macAddress', 'name' => 'name', 'type' => 'type', 'wired' => 'WIRED', 'device' => 'uplinkDeviceId'];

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
     * The devices of a site, read in bounded pages. "online" is null for a device that is being set up or updated.
     *
     * @return array{items: list<array{id: string, name: string, model: ?string, mac: ?string, online: ?bool, kind: string, uplink: ?string}>, complete: bool}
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
            $state = mb_strtolower((string) ($d[$f['state']] ?? ''));
            $out[] = [
                'id' => mb_substr($id, 0, 64), 'name' => mb_substr((string) ($d[$f['name']] ?? '') ?: ($model ?? $id), 0, 120), 'model' => $model,
                'mac' => isset($d[$f['mac']]) ? mb_substr((string) $d[$f['mac']], 0, 32) : null,
                'online' => in_array($state, self::BUSY, true) ? null : in_array($state, self::ONLINE, true),
                'kind' => self::kindOf((array) ($d[$f['features']] ?? []), $model),
                'uplink' => is_scalar($uplink) && (string) $uplink !== '' ? mb_substr((string) $uplink, 0, 64) : null,
            ];
        });

        return ['items' => $out, 'complete' => $complete];
    }

    /**
     * The devices with the device each one is connected to, read from the detail of each device.
     * One pass asks for at most $limit devices. When there are more, $turn says which part comes now,
     * so the next passes read the rest. A device that was not asked for, or gave no answer, comes back
     * with no "uplink" key: nothing is known about it in this pass.
     *
     * @param  list<array<string, mixed>>  $devices
     * @return list<array<string, mixed>>
     */
    public function withUplinks(PendingRequest $client, string $siteId, array $devices, int $limit, int $turn, string $prefix): array
    {
        $limit = max(1, $limit);
        $part = $turn % max(1, (int) ceil(count($devices) / $limit));
        $silent = false;
        foreach ($devices as $i => $d) {
            if ($d['uplink'] !== null) {
                continue;
            }
            $detail = null;
            if (! $silent && intdiv($i, $limit) === $part) {
                try {
                    $r = $client->get($prefix.str_replace(['{site}', '{device}'], [rawurlencode($siteId), rawurlencode((string) $d['id'])], self::DEVICE));
                    $detail = $r->successful() ? $r->json() : null;
                } catch (\Illuminate\Http\Client\ConnectionException) {
                    // The controller stopped answering. The rest waits for a later pass, so one pass never waits once for each device.
                    $silent = true;
                }
            }
            if (! is_array($detail)) {
                unset($devices[$i]['uplink']);

                continue;
            }
            $up = data_get($detail, self::DEVICE_FIELDS['uplink']);
            $devices[$i]['uplink'] = is_scalar($up) && (string) $up !== '' ? mb_substr((string) $up, 0, 64) : null;
        }

        return $devices;
    }

    /**
     * The clients of a site, read in bounded pages. "device" is the id of the access point or switch the client is on.
     * A client with no address of its own (a VPN connection) is left out.
     *
     * @return list<array{mac: string, name: ?string, wired: bool, device: ?string}>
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
                'wired' => ($c[$f['type']] ?? null) === $f['wired'], 'device' => isset($c[$f['device']]) ? mb_substr((string) $c[$f['device']], 0, 64) : null];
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
