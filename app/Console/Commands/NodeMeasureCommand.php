<?php

namespace App\Console\Commands;

use App\Services\Node\NodeMeasure;
use Illuminate\Console\Command;

/**
 * W-0514 - `node:measure` samples what each running service of this node uses and stores the samples.
 * It works in small steps and shows the time of each step and the time so far.
 * At the end it prints the need of each kit next to what the host has.
 */
class NodeMeasureCommand extends Command
{
    protected $signature = 'node:measure {--self : Measure only the container this command runs in}';

    protected $description = 'Measure the memory, processes and disk each service of this node uses, per kit';

    public function handle(NodeMeasure $measure): int
    {
        if (! $measure->ready()) {
            $this->error('The table for the samples is missing. Run the database update first: php artisan migrate');

            return self::FAILURE;
        }

        $steps = $measure->plan((bool) $this->option('self'));
        $total = count($steps);
        $start = microtime(true);
        foreach ($steps as $i => $step) {
            $t = microtime(true);
            try {
                $result = $step['run']();
            } catch (\Throwable $e) {
                // One failed step does not end the run. The other steps still store their rows.
                $result = 'Failed: '.$e->getMessage();
            }
            $this->line(sprintf('[%d/%d] %s. %s (%.2f s, %.1f s so far)', $i + 1, $total, $step['label'], $result, microtime(true) - $t, microtime(true) - $start));
        }

        $report = $measure->report();
        if ($report === null) {
            $this->warn('Nothing could be measured on this box.');

            return self::SUCCESS;
        }

        $host = $report['host']['memory_bytes'];
        $this->newLine();
        $this->line('The host has '.($host > 0 ? NodeMeasure::size($host).' of memory.' : 'a memory size that could not be read.'));
        $rows = [];
        foreach ($report['kits'] as $kit) {
            $rows[] = [
                $kit['id'],
                $kit['on'] ? 'on' : 'off',
                NodeMeasure::size($kit['memory_bytes']).($kit['host_pct'] === null ? '' : " ({$kit['host_pct']}% of the host)"),
                NodeMeasure::size($kit['disk_bytes']),
                $kit['not_measured'] === [] ? '-' : implode(', ', $kit['not_measured']),
            ];
        }
        $this->table(['Kit', 'Switch', 'Memory measured', 'Database disk', 'Not measured'], $rows);
        foreach ($report['warnings'] as $w) {
            $this->warn("{$w['service']} holds {$w['processes']} processes. Its earlier samples held about {$w['before']}. Restart that service if the count keeps growing.");
        }

        return self::SUCCESS;
    }
}
