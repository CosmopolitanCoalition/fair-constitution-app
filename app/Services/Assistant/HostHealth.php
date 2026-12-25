<?php

namespace App\Services\Assistant;

use App\Support\ReaderLanguage;

/** Read-only snapshot of the box the app runs on: load, memory, swap, disk, uptime. Reads /proc, runs nothing. */
class HostHealth
{
    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        $mem = $this->meminfo();
        $cores = max(1, substr_count((string) @file_get_contents('/proc/cpuinfo'), "\nprocessor") + (str_starts_with((string) @file_get_contents('/proc/cpuinfo'), 'processor') ? 1 : 0));
        $load = array_map('floatval', explode(' ', trim((string) @file_get_contents('/proc/loadavg')))) + [0, 0, 0];
        $up = (float) explode(' ', trim((string) @file_get_contents('/proc/uptime')))[0];
        $disks = [];
        foreach (['/' => __('System'), base_path('storage') => __('App storage')] as $path => $label) {
            $total = @disk_total_space($path);
            $free = @disk_free_space($path);
            if ($total && $free !== false) {
                $disks[] = ['label' => $label, 'total' => (int) $total, 'used' => (int) ($total - $free), 'pct' => round(($total - $free) / $total * 100, 1)];
            }
        }

        return [
            'cores' => $cores,
            'load' => [round($load[0], 2), round($load[1], 2), round($load[2], 2)],
            'memory' => ['total' => $mem['total'], 'used' => $mem['total'] - $mem['available'], 'pct' => $mem['total'] ? round(($mem['total'] - $mem['available']) / $mem['total'] * 100, 1) : 0],
            'swap' => ['total' => $mem['swap_total'], 'used' => $mem['swap_total'] - $mem['swap_free'], 'pct' => $mem['swap_total'] ? round(($mem['swap_total'] - $mem['swap_free']) / $mem['swap_total'] * 100, 1) : 0],
            'disks' => $disks,
            'uptime_seconds' => (int) $up,
        ];
    }

    /** One plain sentence block for the assistant to speak. */
    public function sentence(): string
    {
        $s = $this->snapshot();
        $d = $s['uptime_seconds'];
        $up = trans_choice('{1} :days day :hours hours|[2,*] :days days :hours hours', (int) (intdiv($d, 86400)), ['days' => intdiv($d, 86400), 'hours' => intdiv($d % 86400, 3600)]);
        $disk = collect($s['disks'])->map(fn ($x) => __(':label disk :pct percent full', ['label' => $x['label'], 'pct' => $x['pct']]))->pipe(ReaderLanguage::list(...));

        return trans_choice('{1} Load is :load on :cores core. Memory is :pct percent used. Swap is :pct_2 percent used. :disk. Up for :up.|[2,*] Load is :load on :cores cores. Memory is :pct percent used. Swap is :pct_2 percent used. :disk. Up for :up.', (int) $s['cores'], ['load' => $s['load'][0], 'cores' => $s['cores'], 'pct' => $s['memory']['pct'], 'pct_2' => $s['swap']['pct'], 'disk' => $disk, 'up' => $up]);
    }

    /** @return array{total: int, available: int, swap_total: int, swap_free: int} */
    private function meminfo(): array
    {
        $out = ['MemTotal' => 0, 'MemAvailable' => 0, 'SwapTotal' => 0, 'SwapFree' => 0];
        foreach (explode("\n", (string) @file_get_contents('/proc/meminfo')) as $line) {
            if (preg_match('/^(\w+):\s+(\d+) kB/', $line, $m) && isset($out[$m[1]])) {
                $out[$m[1]] = (int) $m[2] * 1024;
            }
        }

        return ['total' => $out['MemTotal'], 'available' => $out['MemAvailable'], 'swap_total' => $out['SwapTotal'], 'swap_free' => $out['SwapFree']];
    }
}
