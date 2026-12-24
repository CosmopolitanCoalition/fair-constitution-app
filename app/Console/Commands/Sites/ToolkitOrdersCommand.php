<?php

namespace App\Console\Commands\Sites;

use App\Services\Sites\Toolkit\ToolkitPrint;
use Illuminate\Console\Command;

/**
 * W-1050: sites:toolkit-orders asks the print service for the state of the open toolkit orders. Up to 100
 * orders go in one call, the oldest question first, a bounded number per run. It orders nothing. One line
 * per call with the count and the time spent. A stopped run goes on with the oldest at the next run.
 */
class ToolkitOrdersCommand extends Command
{
    protected $signature = 'sites:toolkit-orders {--limit=500 : the most orders one run asks for}';

    protected $description = 'Ask the print service for the state of the open toolkit orders (W-1050)';

    public function handle(ToolkitPrint $print): int
    {
        $start = microtime(true);
        $out = $print->follow(null, (int) $this->option('limit'), function (string $site, int $done, int $total) use ($start) {
            $this->line(sprintf('%d/%d  %s  spent %ds', $done, $total, $site, (int) (microtime(true) - $start)));
        });
        $this->line(sprintf('Done. %d orders asked, %d changed.', $out['asked'], $out['changed']));

        return self::SUCCESS;
    }
}
