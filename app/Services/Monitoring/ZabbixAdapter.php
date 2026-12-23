<?php

namespace App\Services\Monitoring;

use Illuminate\Http\Client\PendingRequest;

/**
 * Lane monitoring (W-0724): every address and field name the node uses with Zabbix, in one place.
 *
 * Tried against a real server: Zabbix 7.0.33, on 2026-12-23 (work row W-0724). problem.get and
 * event.get at api_jsonrpc.php (JSON-RPC 2.0, the API token as a bearer token) answer with the
 * fields below; every value comes as text. The recorded answers are in tests/fixtures/monitoring/zabbix_7_0.
 * Change a name here, and only here, when another version answers differently.
 *
 * The client comes from Integrations::client: the owner's own address and API token. The node
 * only reads. It never changes anything in Zabbix.
 */
class ZabbixAdapter
{
    /** The JSON-RPC address under the Zabbix base address. */
    public const ENDPOINT = '/api_jsonrpc.php';

    /** The fields of one problem in the problem.get answer. */
    public const PROBLEM_FIELDS = ['id' => 'eventid', 'name' => 'name', 'severity' => 'severity', 'clock' => 'clock', 'acknowledged' => 'acknowledged'];

    /** The value of "acknowledged" that means somebody acknowledged the problem in Zabbix. */
    public const ACKNOWLEDGED = '1';

    /**
     * The fields of the JSON body the inbound push address takes. A Zabbix webhook media type
     * sends this body. The owner writes the webhook with these names on the Machines and network page.
     */
    public const PUSH_FIELDS = ['id' => 'event_id', 'status' => 'status', 'host' => 'host', 'name' => 'name', 'severity' => 'severity'];

    /** The severity names Zabbix shows, by number. A push may send the name in place of the number. */
    public const SEVERITY_NAMES = ['not classified', 'information', 'warning', 'average', 'high', 'disaster'];

    /** The status words of a push that mean the problem ended. Any other word means it is open. */
    public const PUSH_RESOLVED = ['resolved', 'ok', 'recovery', '0'];

    /**
     * The open problems, read in bounded pages from the oldest to the newest.
     * "complete" is false when the last page was full and the read stopped at max_pages.
     *
     * @return array{items: list<array{id: string, host: string, name: string, severity: int, acknowledged: bool, since: ?int}>, complete: bool}
     */
    public function openProblems(PendingRequest $client, int $pageSize, int $maxPages): array
    {
        $items = [];
        $from = null;
        $complete = false;
        for ($page = 0; $page < $maxPages; $page++) {
            $params = ['output' => array_values(self::PROBLEM_FIELDS), 'recent' => false, 'sortfield' => ['eventid'], 'sortorder' => 'ASC', 'limit' => $pageSize];
            if ($from !== null) {
                $params['time_from'] = $from;
            }
            $rows = $this->call($client, 'problem.get', $params);
            $fresh = [];
            foreach ($rows as $row) {
                $id = (string) ($row[self::PROBLEM_FIELDS['id']] ?? '');
                if ($id !== '' && ! isset($items[$id])) {
                    $fresh[$id] = $row;
                }
            }
            if ($fresh !== []) {
                $hosts = $this->hostsOf($client, array_keys($fresh));
                foreach ($fresh as $id => $row) {
                    $items[$id] = [
                        'id' => (string) $id, 'host' => $hosts[$id] ?? '', 'name' => (string) ($row[self::PROBLEM_FIELDS['name']] ?? ''),
                        'severity' => (int) ($row[self::PROBLEM_FIELDS['severity']] ?? 0),
                        'acknowledged' => (string) ($row[self::PROBLEM_FIELDS['acknowledged']] ?? '') === self::ACKNOWLEDGED,
                        // The time Zabbix opened the problem. It can be weeks before the node reads it.
                        'since' => ((int) ($row[self::PROBLEM_FIELDS['clock']] ?? 0)) ?: null,
                    ];
                }
            }
            if (count($rows) < $pageSize) {
                $complete = true;
                break;
            }
            $last = end($rows);
            $clock = (int) ($last[self::PROBLEM_FIELDS['clock']] ?? 0);
            // A full page that adds nothing new, or a page that cannot move forward in time, ends the read.
            if ($fresh === [] || $clock <= 0 || $clock === $from) {
                break;
            }
            $from = $clock;
        }

        return ['items' => array_values($items), 'complete' => $complete];
    }

    /**
     * Of the given problem ids, the ones Zabbix still holds open. problem.get without "recent"
     * leaves out the problems that ended.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function stillOpen(PendingRequest $client, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->call($client, 'problem.get', ['output' => [self::PROBLEM_FIELDS['id']], 'eventids' => array_values($ids), 'recent' => false]);

        return array_values(array_map(fn ($r) => (string) ($r[self::PROBLEM_FIELDS['id']] ?? ''), $rows));
    }

    /**
     * The host name of each problem, read from event.get with its hosts.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function hostsOf(PendingRequest $client, array $ids): array
    {
        $rows = $this->call($client, 'event.get', ['output' => ['eventid'], 'eventids' => $ids, 'selectHosts' => ['host', 'name']]);
        $out = [];
        foreach ($rows as $row) {
            $host = $row['hosts'][0] ?? [];
            $out[(string) ($row['eventid'] ?? '')] = (string) ($host['name'] ?? ($host['host'] ?? ''));
        }

        return $out;
    }

    /**
     * One JSON-RPC call. A refusal or an error answer throws with a plain sentence that never holds the token.
     *
     * @return list<array<string, mixed>>
     */
    private function call(PendingRequest $client, string $method, array $params): array
    {
        $r = $client->post(self::ENDPOINT, ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params, 'id' => 1]);
        if (! $r->successful()) {
            throw new MonitorReadFailed(__('Zabbix answered with :status.', ['status' => $r->status()]));
        }
        $result = $r->json('result');
        if (! is_array($result)) {
            throw new MonitorReadFailed(__('Zabbix refused the request. Check the API token and its read rights.'));
        }

        return array_values(array_filter($result, 'is_array'));
    }

    /**
     * One pushed problem in the same shape as a polled one, or null when the body lacks an id.
     *
     * @return array{id: string, host: string, name: string, severity: int, resolved: bool}|null
     */
    public static function fromPush(array $body): ?array
    {
        $f = self::PUSH_FIELDS;
        $id = trim((string) ($body[$f['id']] ?? ''));
        if ($id === '' || mb_strlen($id) > 64) {
            return null;
        }

        $severity = mb_strtolower(trim((string) ($body[$f['severity']] ?? '0')));
        $named = array_search($severity, self::SEVERITY_NAMES, true);

        return [
            'id' => $id, 'host' => mb_substr(trim((string) ($body[$f['host']] ?? '')), 0, 160), 'name' => mb_substr(trim((string) ($body[$f['name']] ?? '')), 0, 240),
            'severity' => $named !== false ? (int) $named : max(0, min(5, (int) $severity)),
            'resolved' => in_array(mb_strtolower(trim((string) ($body[$f['status']] ?? ''))), self::PUSH_RESOLVED, true),
        ];
    }
}
