<?php

namespace App\Console\Commands;

use App\Services\OutsideArchive\Connected\ConnectedPosts;
use Illuminate\Console\Command;

/**
 * W-1114. archive:accounts reads the own new posts of the connected accounts that are due, for a bounded
 * time. The scheduler runs it each minute while an account is due.
 */
class ReadArchiveAccountsCommand extends Command
{
    protected $signature = 'archive:accounts';

    protected $description = 'Read the own new posts of the connected accounts that are due, into the archive of their owner.';

    public function handle(ConnectedPosts $connected): int
    {
        $this->info('Runs: '.$connected->due(max(1, (int) config('outside_archive.run_seconds', 50))));

        return self::SUCCESS;
    }
}
