<?php

namespace App\Services\Assistant\Network;

use App\Services\Monitoring\MonitorReadFailed;
use App\Services\Monitoring\ZabbixAdapter;
use Illuminate\Http\Client\PendingRequest;

/**
 * Lane network-voice (W-0738): the Zabbix calls of the assistant tools, in one place.
 *
 * Tried against a real server: Zabbix 7.0.33, on 2026-12-23 (work row W-0738). event.acknowledge,
 * item.get, history.get and trend.get at api_jsonrpc.php (JSON-RPC 2.0, the API token as a bearer
 * token) answer with the fields below; every value comes as text. After event.acknowledge with
 * action 6 the event reads acknowledged "1" with the note, in event.get and in problem.get. The
 * recorded answers are in tests/fixtures/monitoring/zabbix_7_0. Change a name here, and only here,
 * when another version answers differently.
 *
 * The client comes from Integrations::client: the owner's own address and API token. The only
 * change these calls make in Zabbix is the acknowledgement a person approved on a card.
 */
class ZabbixActs
{
    /** The action bits of event.acknowledge: 2 acknowledges the event, 4 adds a message. */
    public const ACK_ACTION = 2 | 4;

    /** The fields of one item in the item.get answer. */
    public const ITEM_FIELDS = ['id' => 'itemid', 'name' => 'name', 'units' => 'units', 'type' => 'value_type'];

    /** The value types that hold numbers: 0 is a decimal number, 3 is a whole number. The others hold text. */
    public const NUMERIC_TYPES = [0, 3];

    /** The fields of one history row and of one trend row. A trend row gives the average of one hour. */
    public const HISTORY_FIELDS = ['clock' => 'clock', 'value' => 'value'];

    public const TREND_FIELDS = ['clock' => 'clock', 'value' => 'value_avg'];

    /**
     * Acknowledges one problem with a note. True when Zabbix names the event in its answer.
     */
    public function acknowledge(PendingRequest $client, string $eventId, string $note): bool
    {
        $result = $this->call($client, 'event.acknowledge', ['eventids' => [$eventId], 'action' => self::ACK_ACTION, 'message' => mb_substr($note, 0, 2000)]);
        $ids = array_map('strval', (array) ($result['eventids'] ?? []));

        return in_array($eventId, $ids, true);
    }

    /**
     * The items whose name holds every one of the words, at most $limit, with their host. Zabbix is asked for
     * each word alone: a real name holds marks nobody says ("Value cache, % used").
     *
     * @param  list<string>  $words
     * @return list<array{id: string, name: string, units: string, type: int, host: string}>
     */
    public function items(PendingRequest $client, array $words, int $limit): array
    {
        $f = self::ITEM_FIELDS;
        $rows = $this->call($client, 'item.get', [
            'output' => array_values($f), 'selectHosts' => ['host', 'name'], 'search' => ['name' => $words],
            'monitored' => true, 'sortfield' => 'name', 'limit' => max(1, $limit),
        ]);
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row) || (string) ($row[$f['id']] ?? '') === '') {
                continue;
            }
            $host = $row['hosts'][0] ?? [];
            $out[] = [
                'id' => (string) $row[$f['id']], 'name' => mb_substr((string) ($row[$f['name']] ?? ''), 0, 200), // A leading ! tells the Zabbix page not to shorten the number. It is no part of the unit.
                'units' => mb_substr(ltrim((string) ($row[$f['units']] ?? ''), '!'), 0, 20),
                'type' => (int) ($row[$f['type']] ?? -1), 'host' => mb_substr((string) ($host['name'] ?? ($host['host'] ?? '')), 0, 160),
            ];
        }

        return $out;
    }

    /**
     * The numbers of one item between two times, oldest first, at most $limit. Trends give one
     * average for each hour and suit a day or a week. History gives each reading and suits an hour.
     *
     * @return list<array{0: int, 1: float}>  pairs of time (seconds) and value
     */
    public function series(PendingRequest $client, array $item, int $from, int $till, int $limit, bool $trends): array
    {
        $limit = max(1, $limit);
        if ($trends) {
            $f = self::TREND_FIELDS;
            $rows = $this->call($client, 'trend.get', ['output' => ['itemid', 'clock', 'value_min', 'value_avg', 'value_max'], 'itemids' => [$item['id']],
                'time_from' => $from, 'time_till' => $till, 'limit' => $limit]);
        } else {
            $f = self::HISTORY_FIELDS;
            // The newest readings first, so a limit that bites keeps the end of the range, which holds the latest value.
            $rows = $this->call($client, 'history.get', ['output' => 'extend', 'history' => (int) $item['type'], 'itemids' => [$item['id']],
                'time_from' => $from, 'time_till' => $till, 'sortfield' => 'clock', 'sortorder' => 'DESC', 'limit' => $limit]);
        }
        $out = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            if (! is_array($row) || ! is_numeric($row[$f['clock']] ?? null) || ! is_numeric($row[$f['value']] ?? null)) {
                continue;
            }
            $out[] = [(int) $row[$f['clock']], (float) $row[$f['value']]];
        }
        usort($out, fn ($a, $b) => $a[0] <=> $b[0]);

        return $out;
    }

    /**
     * One JSON-RPC call. A refusal or an error answer throws with a plain sentence that never holds the token.
     *
     * @return array<mixed>
     */
    private function call(PendingRequest $client, string $method, array $params): array
    {
        $r = $client->post(ZabbixAdapter::ENDPOINT, ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params, 'id' => 1]);
        if (! $r->successful()) {
            throw new MonitorReadFailed(__('Zabbix answered with :status.', ['status' => $r->status()]));
        }
        $result = $r->json('result');
        if (! is_array($result)) {
            throw new MonitorReadFailed(__('Zabbix refused the request. Check the API token and its rights.'));
        }

        return $result;
    }
}
