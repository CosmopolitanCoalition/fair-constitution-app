<?php

namespace App\Services\Monitoring;

use App\Services\Notifier\Notifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane monitoring (W-0739): the small table of network devices (UniFi, or read over SNMP) and what changes in it raise.
 *
 *   A device that was online and is now offline raises one signal. It back online raises a priority 3 note.
 *   The internet line that was up and is now down raises one signal.
 *   A client the owner does not know, on a network the owner protects, raises one signal the first time it is seen.
 *
 * A device seen for the first time raises nothing: there is no earlier state to change from.
 * Each signal's priority comes from the source's priority table.
 */
class NetworkState
{
    private const KIND_WORDS = ['gateway' => 'The gateway', 'switch' => 'The switch', 'access_point' => 'The access point', 'port' => 'The port', 'other' => 'The device'];

    public function __construct(private readonly Notifier $notifier) {}

    /**
     * Writes the devices read in one pass. Returns how many went offline.
     *
     * @param  list<array{id: string, name: string, model: ?string, mac: ?string, online: ?bool, kind: string, uplink?: ?string}>  $devices  "online" null keeps the last state; no "uplink" keeps the last one
     */
    public function devices(object $source, array $devices): int
    {
        if ($devices === []) {
            return 0;
        }
        if (count($devices) > 500) {
            // Each chunk is one bounded read of the rows already kept.
            return array_sum(array_map(fn ($chunk) => $this->devices($source, $chunk), array_chunk($devices, 500)));
        }
        $priorities = MonitorSources::priorities($source);
        $known = DB::table('monitor_devices')->where('source_id', $source->id)->whereIn('external_id', array_column($devices, 'id'))
            ->get(['id', 'external_id', 'state'])->keyBy('external_id');
        $down = 0;
        foreach ($devices as $d) {
            $old = $known->get($d['id']);
            $state = $d['online'] === null ? (string) ($old->state ?? 'unknown') : ($d['online'] ? 'online' : 'offline');
            $set = ['name' => $d['name'], 'kind' => $d['kind'], 'model' => $d['model'], 'mac' => $d['mac'], 'state' => $state, 'seen_at' => now(), 'updated_at' => now()];
            // A device that is down may no longer say where it is connected. Its place in the tree is kept.
            if (array_key_exists('uplink', $d) && ($d['uplink'] !== null || $state === 'online')) {
                $set['uplink_id'] = $d['uplink'];
            }
            if (! $old) {
                DB::table('monitor_devices')->insertOrIgnore($set + ['id' => (string) Str::uuid(), 'source_id' => $source->id, 'external_id' => $d['id'], 'changed_at' => now(), 'created_at' => now()]);

                continue;
            }
            if ($old->state === $state) {
                DB::table('monitor_devices')->where('id', $old->id)->update($set);

                continue;
            }
            // Only the pass that changes the state raises the signal.
            $changed = DB::table('monitor_devices')->where('id', $old->id)->where('state', $old->state)->update($set + ['changed_at' => now()]);
            if ($changed !== 1) {
                continue;
            }
            $what = fn () => \App\Support\Words::of(self::KIND_WORDS[$d['kind']] ?? self::KIND_WORDS['other']).' '.$d['name'];
            $level = $priorities[$d['kind'] === 'port' ? 'port_down' : 'device_offline'] ?? 2;
            if ($state === 'offline' && $old->state === 'online') {
                $down++;
                MonitorProblems::raise($this->notifier, $source, $level, fn () => mb_substr(__(':what is offline', ['what' => $what()]), 0, 160),
                    fn () => $source->kind === 'snmp' ? ($d['kind'] === 'port' ? __('The device says the port has no link.') : __('This box asked it and got no answer.')) : __('The UniFi controller says it stopped answering.'), 'device:'.mb_substr($d['id'], 0, 100));
            } elseif ($state === 'online' && $old->state === 'offline') {
                MonitorProblems::raise($this->notifier, $source, $level > 0 ? 3 : 0, fn () => mb_substr(__(':what is back online', ['what' => $what()]), 0, 160),
                    '', 'device:'.mb_substr($d['id'], 0, 100));
            }
        }

        return $down;
    }

    /**
     * The device itself gave no answer: it goes offline, and the state of its ports is not known.
     * False when the device was never seen, so there is no state to change.
     */
    public function silent(object $source, string $externalId): bool
    {
        $d = DB::table('monitor_devices')->where('source_id', $source->id)->where('external_id', $externalId)->first();
        if (! $d) {
            return false;
        }
        $this->devices($source, [['id' => $externalId, 'name' => $d->name, 'model' => $d->model, 'mac' => $d->mac, 'online' => false, 'kind' => $d->kind, 'uplink' => $d->uplink_id]]);
        DB::table('monitor_devices')->where('source_id', $source->id)->where('uplink_id', $externalId)->where('state', '!=', 'unknown')
            ->update(['state' => 'unknown', 'changed_at' => now(), 'updated_at' => now()]);

        return true;
    }

    /** Takes out the parts one device no longer has, for example a port that was pulled out. */
    public function forget(object $source, array $still): void
    {
        DB::table('monitor_devices')->where('source_id', $source->id)->whereNotIn('external_id', $still)->delete();
    }

    /** Writes the state of the internet line. A change from up to down raises one signal. */
    public function wan(object $source, ?bool $up): void
    {
        if ($up === null) {
            return;
        }
        $state = $up ? 'up' : 'down';
        $old = (string) $source->wan_state;
        if ($old === $state) {
            return;
        }
        $changed = DB::table('monitor_sources')->where('id', $source->id)->where('wan_state', $old)->update(['wan_state' => $state, 'updated_at' => now()]);
        if ($changed !== 1) {
            return;
        }
        $priority = MonitorSources::priorities($source)['wan_down'] ?? 1;
        if ($state === 'down' && $old === 'up') {
            MonitorProblems::raise($this->notifier, $source, $priority, fn () => __('The internet line is down'), fn () => __('The UniFi gateway says the internet line stopped.'), 'wan:'.$source->id);
        } elseif ($state === 'up' && $old === 'down') {
            MonitorProblems::raise($this->notifier, $source, $priority > 0 ? 3 : 0, fn () => __('The internet line is back'), '', 'wan:'.$source->id);
        }
    }

    /**
     * Writes the clients seen on the protected networks. A client not seen before and not known raises one signal.
     * Clients on other networks are not kept.
     *
     * @param  list<array{mac: string, name: ?string, network: ?string}>  $clients
     */
    public function clients(object $source, array $clients): int
    {
        $protected = MonitorSources::networks($source);
        if ($protected === []) {
            return 0;
        }
        $mine = array_values(array_filter($clients, fn ($c) => $c['network'] !== null && in_array($c['network'], $protected, true)));
        if ($mine === []) {
            return 0;
        }
        if (count($mine) > 500) {
            return array_sum(array_map(fn ($chunk) => $this->clients($source, $chunk), array_chunk($mine, 500)));
        }
        $priority = MonitorSources::priorities($source)['unknown_client'] ?? 2;
        $known = DB::table('monitor_clients')->where('source_id', $source->id)->whereIn('mac', array_column($mine, 'mac'))->get(['id', 'mac'])->keyBy('mac');
        $raised = 0;
        foreach ($mine as $c) {
            if ($row = $known->get($c['mac'])) {
                DB::table('monitor_clients')->where('id', $row->id)->update(['last_seen_at' => now(), 'name' => $c['name'], 'network' => $c['network'], 'updated_at' => now()]);

                continue;
            }
            $id = (string) Str::uuid();
            $wrote = DB::table('monitor_clients')->insertOrIgnore([
                'id' => $id, 'source_id' => $source->id, 'mac' => $c['mac'], 'name' => $c['name'], 'network' => $c['network'], 'known' => false,
                'first_seen_at' => now(), 'last_seen_at' => now(), 'alerted_at' => $priority > 0 ? now() : null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($wrote === 1 && $priority > 0) {
                $raised++;
                MonitorProblems::raise($this->notifier, $source, $priority, fn () => mb_substr(__('An unknown device joined :network', ['network' => $c['network']]), 0, 160),
                    fn () => __('Name: :value. Mark it as known on the Machines and network page.', ['value' => $c['name'] ?: __('none given')]), 'client:'.$source->id);
            }
        }

        return $raised;
    }

    /** The keeper marks a client as known. */
    public function markKnown(object $source, string $clientId): bool
    {
        return Str::isUuid($clientId) && DB::table('monitor_clients')->where('source_id', $source->id)->where('id', $clientId)->update(['known' => true, 'updated_at' => now()]) === 1;
    }
}
