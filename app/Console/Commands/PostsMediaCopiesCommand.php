<?php

namespace App\Console\Commands;

use App\Services\Feed\Copies\PostMediaCopies;
use App\Services\Feed\Copies\PostMediaSource;
use Illuminate\Console\Command;

/**
 * Lane media-copies (W-0754): one bounded run of post media copies.
 *
 * As a reader's node: copies past their time and under ended links go, the copy store is brought
 * within its size (copies played longest ago first), ended permits go, and copies not checked for
 * the check time are checked with the owner's node.
 *
 * As the owner's node: holders under ended links go, holders of files that are not offered any
 * more are marked, and the removal notices are sent. A notice not delivered is sent again next run.
 */
class PostsMediaCopiesCommand extends Command
{
    protected $signature = 'posts:media-copies';

    protected $description = 'Keep the copy store of post media within its size and time, and tell linked nodes to remove copies of deleted or narrowed posts';

    public function handle(PostMediaCopies $copies, PostMediaSource $source): int
    {
        if (! $copies->ready() && ! $source->ready()) {
            $this->info('Post media copies are not set up on this box.');

            return self::SUCCESS;
        }
        foreach (['Copies kept here' => $copies->sweep(), 'Copies held by other nodes' => $source->sweep()] as $title => $counts) {
            $this->info($title.':');
            foreach ($counts as $what => $n) {
                $this->line("  $what: $n");
            }
        }

        return self::SUCCESS;
    }
}
