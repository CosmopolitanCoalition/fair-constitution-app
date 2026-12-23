<?php

namespace App\Services\Monitoring;

use App\Services\Assistant\Network\UniFiStations;
use App\Services\Credentials\ServiceUses;
use App\Services\Integrations\Integrations;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Lane monitoring (W-0724, W-0739): the scheduled read of every Zabbix, UniFi and SNMP connection.
 *
 * One pass reads at most the "batch" setting of connections, each one only when its last read is
 * older than the "poll_seconds" setting (a UniFi controller: "poll_seconds_unifi", so an access point
 * that is down for a minute is seen). Each read uses the keeper's own connection through
 * Integrations::client, under the "connect" use, and reads in pages of "page_size", at most
 * "max_pages" pages of each kind. A read that fails is recorded on the source with a plain sentence.
 */
class MonitorPoller
{
    public function __construct(
        private readonly Integrations $integrations,
        private readonly MonitorSources $sources,
        private readonly MonitorProblems $problems,
        private readonly NetworkState $network,
        private readonly ZabbixAdapter $zabbix,
        private readonly UniFiAdapter $unifi,
        private readonly UniFiStations $stations,
    ) {}

    /** One scheduler pass. Returns the number of sources read. */
    public function pass(): int
    {
        if (! MonitorSources::ready() || ! Schema::hasTable('user_integrations')) {
            return 0;
        }
        $batch = max(1, (int) config('monitoring.batch', 50));
        // New connections get their source row. Connections are rows people made themselves, a small
        // table, and only monitoring keys that have no source yet are read.
        $fresh = DB::table('user_integrations as i')->where('i.enabled', true)
            ->where(fn ($q) => $q->whereIn('i.provider', MonitorSources::KINDS)->orWhere(function ($w) {
                foreach (MonitorSources::KINDS as $kind) {
                    $w->orWhere('i.provider', 'like', $kind.'.%');
                }
            }))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('monitor_sources as s')->whereColumn('s.user_id', 'i.user_id')->whereColumn('s.provider', 'i.provider'))
            ->orderBy('i.id')->limit($batch)->get(['i.user_id', 'i.provider', 'i.secret_id']);
        foreach ($fresh as $row) {
            $this->sources->ensure($row);
        }
        // The sources never read come first, then the ones read longest ago, up to the batch.
        $due = now()->subSeconds(max(10, (int) config('monitoring.poll_seconds', 120)));
        $dueUniFi = now()->subSeconds(max(10, (int) config('monitoring.poll_seconds_unifi', 45)));
        $sources = DB::table('monitor_sources')->whereNull('polled_at')->orderBy('created_at')->limit($batch)->get();
        if ($sources->count() < $batch) {
            $sources = $sources->concat(DB::table('monitor_sources')
                ->where(fn ($q) => $q->where('polled_at', '<=', $due)->orWhere(fn ($w) => $w->where('kind', 'unifi')->where('polled_at', '<=', $dueUniFi)))
                ->orderBy('polled_at')->limit($batch - $sources->count())->get());
        }
        foreach ($sources as $source) {
            $this->poll($source);
        }

        return $sources->count();
    }

    /** Reads one source now. Returns null when it worked, or the plain sentence of what failed. */
    public function poll(object $source): ?string
    {
        DB::table('monitor_sources')->where('id', $source->id)->update(['polled_at' => now(), 'updated_at' => now()]);
        $failed = null;
        try {
            if ($source->kind === 'snmp') {
                return $this->done($source, $this->readSnmp($source));
            }
            $client = ServiceUses::within(ServiceUses::CONNECT, fn () => $this->integrations->client((string) $source->user_id, (string) $source->provider));
            if ($client === null) {
                $failed = $source->kind === 'unifi' ? __('The connection is off, or the controller refused the key or the account.') : __('The connection is off, or its key cannot be opened.');
            } elseif ($source->kind === 'zabbix') {
                $this->readZabbix($source, $client);
            } else {
                $failed = $this->readUniFi($source, $client);
            }
        } catch (Throwable $e) {
            // Only the adapters' own sentences are shown. Any other error is named in general words, so no address or key leaks.
            $failed = $e instanceof MonitorReadFailed ? mb_substr($e->getMessage(), 0, 200) : __('The service did not answer.');
        }

        return $this->done($source, $failed);
    }

    /** Writes how the read went. Returns the sentence of what failed, or null. */
    private function done(object $source, ?string $failed): ?string
    {
        DB::table('monitor_sources')->where('id', $source->id)->update([
            'last_status' => $failed === null ? 'ok' : 'failed', 'last_message' => $failed ?? 'Read.', 'updated_at' => now(),
        ]);

        return $failed;
    }

    private function readZabbix(object $source, PendingRequest $client): void
    {
        $size = max(1, (int) config('monitoring.page_size', 100));
        $pages = max(1, (int) config('monitoring.max_pages', 10));
        $open = $this->zabbix->openProblems($client, $size, $pages);
        foreach ($open['items'] as $p) {
            $this->problems->seen($source, $p);
            // An acknowledgement made in Zabbix itself, or one of this box that was answered too late, shows on the node.
            if ($p['acknowledged'] ?? false) {
                $this->problems->acknowledgedThere($source, $p['id']);
            }
        }
        // The problems the node holds open are asked about by id, a page at a time.
        $ids = DB::table('monitor_problems')->where('source_id', $source->id)->where('status', 'open')->orderBy('opened_at')
            ->limit($size * $pages)->pluck('external_id')->map(fn ($v) => (string) $v)->all();
        foreach (array_chunk($ids, $size) as $chunk) {
            $still = $this->zabbix->stillOpen($client, $chunk);
            foreach (array_diff($chunk, $still) as $ended) {
                $this->problems->ended($source, $ended);
            }
        }
    }

    /**
     * Work row W-0849: one device read by the box itself over SNMP. A device that answered before and
     * is silent now is offline. A device that never answered is a connection that does not work yet.
     */
    private function readSnmp(object $source): ?string
    {
        $c = ServiceUses::within(ServiceUses::CONNECT, fn () => $this->integrations->load((string) $source->user_id, (string) $source->provider));
        if ($c === null) {
            return __('The connection is off, or its key cannot be opened.');
        }
        $snmp = SnmpDevice::client($c['config'], $c['secret']);
        if (is_string($snmp)) {
            return $snmp;
        }
        try {
            $read = SnmpDevice::read($snmp, mb_substr((string) $c['config']['host'], 0, 100));
        } catch (SnmpSilent) {
            return $this->network->silent($source, SnmpDevice::SELF) ? null : SnmpDevice::silent();
        }
        $this->network->devices($source, $read['items']);
        if ($read['complete']) {
            $this->network->forget($source, array_column($read['items'], 'id'));
        }

        return null;
    }

    private function readUniFi(object $source, PendingRequest $client): ?string
    {
        $size = max(1, (int) config('monitoring.page_size', 100));
        $pages = max(1, (int) config('monitoring.max_pages', 10));
        $config = json_decode((string) DB::table('user_integrations')->where('user_id', $source->user_id)->where('provider', $source->provider)->value('config'), true) ?: [];
        $siteName = trim((string) ($config['site'] ?? '')) ?: 'default';
        if (trim((string) ($config['username'] ?? '')) !== '') {
            // A controller the owner hosts makes no key. A read-only account reads the older calls, which name every uplink at once.
            $prefix = $this->unifi->accountPrefix($client);
            $items = $this->unifi->accountDevices($client, $siteName, $size * $pages, $prefix);
            if ($items === null) {
                return __('The UniFi controller has no site named :site_name.', ['site_name' => mb_substr($siteName, 0, 40)]);
            }

            return $this->network($source, $client, $siteName, $prefix, $items, count($items) < $size * $pages);
        }
        // A console serves the paths under a prefix, a self-hosted controller without one. The read finds which.
        $prefix = $this->unifi->prefix($client);
        $siteId = $this->unifi->siteId($client, $siteName, $prefix);
        if ($siteId === null) {
            return __('The UniFi controller has no site named :site_name.', ['site_name' => mb_substr($siteName, 0, 40)]);
        }
        $devices = $this->unifi->devices($client, $siteId, $size, $pages, $prefix);
        $turn = intdiv(now()->getTimestamp(), 60);
        $items = $this->unifi->withUplinks($client, $siteId, $devices['items'], (int) config('monitoring.uplinks_read', 60), $turn, $prefix);

        return $this->network($source, $client, $siteName, $prefix, $items, $devices['complete']);
    }

    /** Writes what one read of a UniFi site found: the devices, the internet line, and the clients of the protected networks. */
    private function network(object $source, PendingRequest $client, string $siteName, string $prefix, array $items, bool $complete): ?string
    {
        $this->network->devices($source, $items);
        if ($complete && $items !== []) {
            // A device the owner took out of the controller leaves the page too.
            $this->network->forget($source, array_column($items, 'id'));
        }
        $this->network->wan($source, $this->unifi->wanUp($client, $siteName, $prefix));
        if (MonitorSources::networks($source) !== []) {
            // Only the older client call names the Wi-Fi name and the network of a client.
            try {
                $clients = $this->stations->clients($client, $siteName, max(1, (int) config('monitoring.page_size', 100)) * max(1, (int) config('monitoring.max_pages', 10)), $prefix);
            } catch (MonitorReadFailed) {
                return __('The devices were read. This controller does not say which network a client is on, so unknown devices cannot be found.');
            }
            $protected = MonitorSources::networks($source);
            $this->network->clients($source, array_values(array_filter(array_map(fn ($c) => ['mac' => $c['mac'], 'name' => $c['name'],
                'network' => in_array($c['lan'], $protected, true) ? $c['lan'] : $c['network']], $clients), fn ($c) => $c['mac'] !== '')));
        }

        return null;
    }
}
