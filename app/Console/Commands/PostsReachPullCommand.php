<?php

namespace App\Console\Commands;

use App\Services\Federation\InstanceIdentityService;
use App\Services\Feed\PostReach;
use Illuminate\Console\Command;

/**
 * Lane posts-reach (W-0541): asks each linked node for the posts it offers to this node now.
 * Copies of posts that were deleted, narrowed or withdrawn there are removed here.
 */
class PostsReachPullCommand extends Command
{
    protected $signature = 'posts:reach-pull {--links= : Ask at most this many links (default from config/posts.php)}';

    protected $description = 'Read the posts linked nodes offer to this node, and remove copies they no longer offer';

    public function handle(PostReach $reach, InstanceIdentityService $identity): int
    {
        if (! $reach->ready()) {
            $this->info('Posts from linked nodes are not set up on this box.');

            return self::SUCCESS;
        }
        try {
            $on = $identity->isEnabled();
        } catch (\Throwable) {
            $on = false;
        }
        if (! $on) {
            $this->info('Links to other nodes are switched off on this box.');

            return self::SUCCESS;
        }
        $limit = $this->option('links') !== null ? max(1, (int) $this->option('links')) : null;
        $results = $reach->pullAll($limit);
        $counts = array_count_values($results);
        ksort($counts);
        $this->info('Links asked: '.count($results));
        foreach ($counts as $state => $n) {
            $this->line("  $state: $n");
        }

        return self::SUCCESS;
    }
}
