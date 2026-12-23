<?php

namespace App\Console\Commands\Sites;

use App\Services\Sites\SiteSearchServices;
use Illuminate\Console\Command;

/**
 * W-1107: sites:search-figures copies the search figures of the sites that have a search data
 * connection. One site per step, the oldest copy first, a bounded number per run. One line per
 * site with the count and the time spent. A stopped run goes on with the next site at the next run.
 */
class SearchFiguresCommand extends Command
{
    protected $signature = 'sites:search-figures {--limit=25 : the most sites one run copies}';

    protected $description = 'Copy the search figures of the sites that have a search data connection (W-1107)';

    public function handle(SiteSearchServices $search): int
    {
        $start = microtime(true);
        $out = $search->sweep((int) $this->option('limit'), function (int $done, int $total, string $name, bool $ok) use ($start) {
            $this->line(sprintf('%d/%d  %s  %s  spent %ds', $done, $total, $name, $ok ? 'copied' : 'not copied', (int) (microtime(true) - $start)));
        });
        $this->line(sprintf('Done. %d of %d sites copied.', $out['ok'], $out['total']));

        return self::SUCCESS;
    }
}
