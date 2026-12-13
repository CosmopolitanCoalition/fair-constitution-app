<?php

namespace App\Services\Node;

use App\Services\Assistant\HostHealth;
use App\Support\EnvFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * W-0559 - the hardware and software check of the first run.
 *
 * It reads what the box has (HostHealth: cores, memory, disk), the limits of this container,
 * and which services answer. Then it says what the box can run.
 *
 * Every limit comes from this box. Nothing here is a fixed size:
 *   - Personal tools: yes when the database, the cache and the storage folder answer. They run
 *     on this box now, and that is the proof.
 *   - Hosting a community: the installer wrote a memory cap for each community service
 *     (MEM_MATRIX, MEM_MAS, MEM_LIVEKIT), sized for this host. The services fit when the memory
 *     free now is at least the sum of those caps.
 *   - A backup copy: it needs as much free disk as the database uses now.
 *   - Busy: the one-minute load is above the number of cores, so work is waiting for a core.
 * A value that cannot be read gives the answer "unknown", never a guess.
 */
class FirstRunCheck
{
    /** The memory caps of the services the Community kit adds (NodeKits lists the same services). */
    private const COMMUNITY_CAPS = ['MEM_MATRIX', 'MEM_MAS', 'MEM_LIVEKIT'];

    public function __construct(private readonly HostHealth $health) {}

    /** @return array<string, mixed> */
    public function report(): array
    {
        $snap = $this->health->snapshot();
        $memTotal = (int) ($snap['memory']['total'] ?? 0);
        $memFree = $memTotal > 0 ? $memTotal - (int) ($snap['memory']['used'] ?? 0) : null;
        $loadKnown = is_readable('/proc/loadavg');

        $disks = [];
        foreach ($snap['disks'] ?? [] as $disk) {
            $disks[] = [
                'id' => ($disk['label'] ?? '') === 'System' ? 'system' : 'storage',
                'total' => (int) $disk['total'],
                'free' => (int) $disk['total'] - (int) $disk['used'],
            ];
        }

        $services = $this->services();

        return [
            'host' => [
                'cores' => is_readable('/proc/cpuinfo') ? (int) $snap['cores'] : null,
                'memory_total' => $memTotal > 0 ? $memTotal : null,
                'memory_free' => $memFree,
                'load' => $loadKnown ? (float) $snap['load'][0] : null,
                'disks' => $disks,
            ],
            'container' => [
                'memory_limit' => $this->containerMemory($memTotal),
                'cpu_limit' => $this->containerCpu(),
            ],
            'services' => $services,
            'busy' => $loadKnown && is_readable('/proc/cpuinfo') ? ((float) $snap['load'][0] > (int) $snap['cores']) : null,
            'can_run' => [
                $this->personal($services),
                $this->community($memTotal, $memFree),
                $this->backup($disks),
            ],
        ];
    }

    /**
     * Which services answer right now. Each check is one small call.
     *
     * @return list<array{id: string, ok: bool}>
     */
    private function services(): array
    {
        $checks = [
            'database' => fn () => DB::select('select 1') !== [],
            'cache' => function () {
                Cache::put('first_run_check', 'ok', 30);

                return Cache::get('first_run_check') === 'ok';
            },
            'queue' => fn () => app('queue')->connection()->size() >= 0,
            'storage' => fn () => is_writable(storage_path()),
        ];
        $out = [];
        foreach ($checks as $id => $check) {
            try {
                $ok = (bool) $check();
            } catch (\Throwable) {
                $ok = false;
            }
            $out[] = ['id' => $id, 'ok' => $ok];
        }

        return $out;
    }

    /** @param list<array{id: string, ok: bool}> $services */
    private function personal(array $services): array
    {
        $ok = true;
        foreach ($services as $service) {
            if (in_array($service['id'], ['database', 'cache', 'storage'], true) && ! $service['ok']) {
                $ok = false;
            }
        }

        return ['id' => 'personal', 'state' => $ok ? 'yes' : 'no', 'need' => null, 'have' => null];
    }

    private function community(int $memTotal, ?int $memFree): array
    {
        $need = 0;
        foreach (self::COMMUNITY_CAPS as $key) {
            $cap = $this->capBytes($key);
            // No cap, or a cap as large as the host, is no limit. Then the need is not known.
            if ($cap === null || ($memTotal > 0 && $cap >= $memTotal)) {
                return ['id' => 'community', 'state' => 'unknown', 'need' => null, 'have' => $memFree];
            }
            $need += $cap;
        }
        if ($memFree === null) {
            return ['id' => 'community', 'state' => 'unknown', 'need' => $need, 'have' => null];
        }

        return ['id' => 'community', 'state' => $memFree >= $need ? 'yes' : 'no', 'need' => $need, 'have' => $memFree];
    }

    /** @param list<array{id: string, total: int, free: int}> $disks */
    private function backup(array $disks): array
    {
        $free = null;
        foreach ($disks as $disk) {
            // The storage folder is where a local copy is written. The last entry is that disk.
            $free = $disk['free'];
        }
        $need = $this->databaseBytes();
        if ($need === null || $free === null) {
            return ['id' => 'backup', 'state' => 'unknown', 'need' => $need, 'have' => $free];
        }

        return ['id' => 'backup', 'state' => $free >= $need ? 'yes' : 'no', 'need' => $need, 'have' => $free];
    }

    /** The size of this node's database on disk. One catalog call on PostgreSQL. Null elsewhere. */
    private function databaseBytes(): ?int
    {
        try {
            if (DB::connection()->getDriverName() !== 'pgsql') {
                return null;
            }
            $row = DB::selectOne('select pg_database_size(current_database()) as bytes');

            return $row !== null ? (int) $row->bytes : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** A memory cap the installer wrote, in bytes. It reads the process first, then the .env file. */
    private function capBytes(string $key): ?int
    {
        $raw = getenv($key);
        if ($raw === false || trim((string) $raw) === '') {
            try {
                $raw = EnvFile::read($key);
            } catch (\Throwable) {
                $raw = null;
            }
        }
        $raw = strtolower(trim((string) $raw));
        if ($raw === '' || ! preg_match('/^(\d+)\s*([kmg]?)b?$/', $raw, $m)) {
            return null;
        }
        $n = (int) $m[1];
        if ($n <= 0) {
            return null;
        }

        return match ($m[2]) {
            'g' => $n * 1024 * 1024 * 1024,
            'm' => $n * 1024 * 1024,
            'k' => $n * 1024,
            default => $n,
        };
    }

    /** The memory limit of this container in bytes, or null when it has none. */
    private function containerMemory(int $memTotal): ?int
    {
        foreach (['/sys/fs/cgroup/memory.max', '/sys/fs/cgroup/memory/memory.limit_in_bytes'] as $file) {
            if (! is_readable($file)) {
                continue;
            }
            $raw = trim((string) @file_get_contents($file));
            if ($raw === '' || $raw === 'max') {
                return null;
            }
            $n = (int) $raw;
            // The older format writes a very large number for "no limit".
            if ($n <= 0 || ($memTotal > 0 && $n >= $memTotal)) {
                return null;
            }

            return $n;
        }

        return null;
    }

    /** The CPU limit of this container in cores, or null when it has none. */
    private function containerCpu(): ?float
    {
        if (is_readable('/sys/fs/cgroup/cpu.max')) {
            $parts = preg_split('/\s+/', trim((string) @file_get_contents('/sys/fs/cgroup/cpu.max'))) ?: [];
            if (count($parts) === 2 && $parts[0] !== 'max' && (int) $parts[1] > 0) {
                return round((int) $parts[0] / (int) $parts[1], 2);
            }

            return null;
        }
        $quotaFile = '/sys/fs/cgroup/cpu/cpu.cfs_quota_us';
        $periodFile = '/sys/fs/cgroup/cpu/cpu.cfs_period_us';
        if (is_readable($quotaFile) && is_readable($periodFile)) {
            $quota = (int) trim((string) @file_get_contents($quotaFile));
            $period = (int) trim((string) @file_get_contents($periodFile));
            if ($quota > 0 && $period > 0) {
                return round($quota / $period, 2);
            }
        }

        return null;
    }
}
