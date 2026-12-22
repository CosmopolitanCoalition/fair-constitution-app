<?php

namespace App\Services\Monitoring;

use Illuminate\Support\Facades\DB;

/**
 * Lane monitoring (W-0739): what the Machines and network page shows for one source.
 *
 * The topology is a tree drawn from the uplink of each UniFi device: a device hangs under the
 * device it is connected to. A device whose uplink is empty or not in the table is at the top. A
 * loop in the uplinks is cut where it closes, so the tree always ends. The depth is bounded by the
 * tree_depth setting; a device below that depth starts a new branch at the top.
 */
class Topology
{
    /** @return array<string, mixed> */
    public function view(object $source, bool $keeper): array
    {
        $out = [
            'id' => (string) $source->id, 'kind' => (string) $source->kind, 'provider' => (string) $source->provider,
            'owner_type' => (string) $source->owner_type, 'owner_id' => (string) $source->owner_id, 'keeper' => $keeper,
            'last_status' => $source->last_status, 'last_message' => $source->last_message, 'polled_at' => $source->polled_at,
            'priorities' => MonitorSources::priorities($source),
            'problems' => [], 'devices' => [], 'tree' => [], 'clients' => [], 'wan' => null, 'networks' => [], 'push' => null,
        ];
        if ($source->kind === 'zabbix') {
            $out['problems'] = DB::table('monitor_problems')->where('source_id', $source->id)
                ->orderByRaw("case when status = 'open' then 0 else 1 end")->orderByDesc('opened_at')
                ->limit(max(1, (int) config('monitoring.problems_shown', 200)))
                ->get(['id', 'host', 'name', 'severity', 'priority', 'status', 'task_id', 'opened_at', 'resolved_at'])
                ->map(fn ($p) => (array) $p)->all();
            // The push address is shown to the keeper with the last four signs of its secret. The secret itself is never shown again.
            $out['push'] = $keeper ? ['on' => $source->push_hash !== null, 'hint' => $source->push_hint, 'path' => '/api/v1/monitor/'.$source->id.'/push',
                'fields' => ZabbixAdapter::PUSH_FIELDS] : null;

            return $out;
        }
        $devices = DB::table('monitor_devices')->where('source_id', $source->id)->orderBy('name')
            ->limit(max(1, (int) config('monitoring.devices_shown', 2000)))
            ->get(['id', 'external_id', 'name', 'kind', 'model', 'state', 'uplink_id', 'changed_at'])->map(fn ($d) => (array) $d)->all();
        $out['devices'] = array_map(fn ($d) => array_diff_key($d, ['external_id' => 1, 'uplink_id' => 1]), $devices);
        $out['tree'] = self::tree($devices, max(1, (int) config('monitoring.tree_depth', 12)));
        if ($source->kind === 'snmp') {
            // One device and its ports. It says nothing of the internet line or of other people's devices.
            return $out;
        }
        $out['wan'] = (string) $source->wan_state;
        $out['networks'] = MonitorSources::networks($source);
        $out['clients'] = DB::table('monitor_clients')->where('source_id', $source->id)->orderBy('known')->orderByDesc('first_seen_at')->limit(200)
            ->get(['id', 'name', 'network', 'known', 'first_seen_at', 'last_seen_at'])->map(fn ($c) => array_merge((array) $c, ['known' => (bool) $c->known]))->all();

        return $out;
    }

    /**
     * The devices as a tree. Each node: id, name, kind, state, children.
     *
     * @param  list<array<string, mixed>>  $devices  rows with external_id and uplink_id
     * @return list<array<string, mixed>>
     */
    public static function tree(array $devices, int $maxDepth): array
    {
        $byExternal = [];
        foreach ($devices as $d) {
            $byExternal[(string) $d['external_id']] = $d;
        }
        $children = [];
        $roots = [];
        foreach ($devices as $d) {
            $up = (string) ($d['uplink_id'] ?? '');
            if ($up !== '' && $up !== (string) $d['external_id'] && isset($byExternal[$up])) {
                $children[$up][] = (string) $d['external_id'];
            } else {
                $roots[] = (string) $d['external_id'];
            }
        }
        $placed = [];
        $build = function (string $ext, int $depth) use (&$build, &$placed, $byExternal, $children, $maxDepth): array {
            $placed[$ext] = true;
            $d = $byExternal[$ext];
            $kids = [];
            foreach ($children[$ext] ?? [] as $child) {
                if (isset($placed[$child])) {
                    continue;
                }
                if ($depth + 1 >= $maxDepth) {
                    $placed[$child] = true;
                    $kids[] = ['id' => (string) $byExternal[$child]['id'], 'name' => (string) $byExternal[$child]['name'], 'kind' => (string) $byExternal[$child]['kind'],
                        'state' => (string) $byExternal[$child]['state'], 'children' => []];

                    continue;
                }
                $kids[] = $build($child, $depth + 1);
            }

            return ['id' => (string) $d['id'], 'name' => (string) $d['name'], 'kind' => (string) $d['kind'], 'state' => (string) $d['state'], 'children' => $kids];
        };
        $tree = [];
        foreach ($roots as $ext) {
            if (! isset($placed[$ext])) {
                $tree[] = $build($ext, 0);
            }
        }
        // Devices inside a loop of uplinks have no root. The first of each loop goes to the top.
        foreach ($devices as $d) {
            $ext = (string) $d['external_id'];
            if (! isset($placed[$ext])) {
                $tree[] = $build($ext, 0);
            }
        }

        return $tree;
    }
}
