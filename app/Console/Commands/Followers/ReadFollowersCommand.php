<?php

namespace App\Console\Commands\Followers;

use App\Services\Followers\FollowerCounts;
use Illuminate\Console\Command;

/**
 * Lane follower-counts: followers:read reads the number of each connected account that was not read today.
 * One account per step, the longest wait first, a bounded number per run. A stopped run goes on at the next run.
 */
class ReadFollowersCommand extends Command
{
    protected $signature = 'followers:read {--limit=50 : the most accounts one run reads}';

    protected $description = 'Read the number of followers of each connected account, at most one time a day per account';

    public function handle(FollowerCounts $counts): int
    {
        $start = microtime(true);
        $out = $counts->sweep((int) $this->option('limit'), function (int $done, int $total, string $service, bool $ok) use ($start) {
            $this->line(sprintf('%d/%d  %s  %s  spent %ds', $done, $total, $service, $ok ? 'read' : 'not read', (int) (microtime(true) - $start)));
        });
        $this->line(sprintf('Done. %d of %d accounts read.', $out['ok'], $out['total']));

        return self::SUCCESS;
    }
}
