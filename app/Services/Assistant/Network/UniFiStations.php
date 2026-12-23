<?php

namespace App\Services\Assistant\Network;

use App\Services\Monitoring\MonitorReadFailed;
use Illuminate\Http\Client\PendingRequest;

/**
 * Lane network-voice (W-0738): the UniFi call that says which access point a client is on, with its signal and its network.
 *
 * UNVERIFIED: the path and fields below are the older UniFi Network site call for the active
 * clients (stat/sta under api/s/{site}, after the prefix UniFiAdapter::prefix finds). Each row names the client, the MAC address
 * of its access point, the signal in dBm, its Wi-Fi name (essid) and its network. The official document of the
 * UniFi Network API does not hold this call, and no official call names the signal or the network of a client.
 * So a controller may refuse it. Then clients() throws, and the caller reads the official client list
 * (UniFiAdapter::clients), which names the access point but no signal. Change the fields here, and only here.
 *
 * The client comes from Integrations::client with the connector template resources/connectors/unifi.json:
 * the owner's own controller address and read-only key or account. The node only reads.
 */
class UniFiStations
{
    /** The active clients of a site. It takes the short site name, the same as the health call. */
    public const STATIONS = '/api/s/{name}/stat/sta';

    /** The fields of one client row. */
    public const FIELDS = ['rows' => 'data', 'name' => 'name', 'host' => 'hostname', 'mac' => 'mac', 'ap' => 'ap_mac', 'signal' => 'signal', 'wired' => 'is_wired', 'network' => 'essid', 'lan' => 'network'];

    /**
     * The active clients, at most $limit.
     *
     * @return list<array{name: string, mac: string, ap: ?string, signal: ?int, wired: bool, network: ?string, lan: ?string}>
     */
    public function clients(PendingRequest $client, string $siteName, int $limit, string $prefix): array
    {
        $f = self::FIELDS;
        $r = $client->get($prefix.str_replace('{name}', rawurlencode($siteName), self::STATIONS));
        if (! $r->successful()) {
            throw new MonitorReadFailed($r->status() === 401 || $r->status() === 403
                ? __('The UniFi controller refused the key.') : __('The UniFi controller answered with :status.', ['status' => $r->status()]));
        }
        $rows = $r->json($f['rows']);
        if (! is_array($rows)) {
            // A web page, or an answer with no list: this controller does not serve the call.
            throw new MonitorReadFailed(__('The UniFi controller did not list its clients.'));
        }
        $out = [];
        foreach (array_slice($rows, 0, max(1, $limit)) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $name = trim((string) ($row[$f['name']] ?? '')) ?: trim((string) ($row[$f['host']] ?? ''));
            $mac = self::mac((string) ($row[$f['mac']] ?? ''));
            if ($name === '' && $mac === '') {
                continue;
            }
            $ap = self::mac((string) ($row[$f['ap']] ?? ''));
            $out[] = [
                'name' => mb_substr($name !== '' ? $name : $mac, 0, 120), 'mac' => $mac, 'ap' => $ap !== '' ? $ap : null,
                'signal' => is_numeric($row[$f['signal']] ?? null) ? (int) $row[$f['signal']] : null,
                'wired' => (bool) ($row[$f['wired']] ?? false),
                'network' => isset($row[$f['network']]) ? mb_substr((string) $row[$f['network']], 0, 80) : null,
                'lan' => isset($row[$f['lan']]) ? mb_substr((string) $row[$f['lan']], 0, 80) : null,
            ];
        }

        return $out;
    }

    /** A MAC address in one form: lower case hex digits with no separators. */
    public static function mac(string $mac): string
    {
        return (string) preg_replace('/[^0-9a-f]/', '', mb_strtolower($mac));
    }
}
