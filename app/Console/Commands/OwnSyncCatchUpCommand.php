<?php

namespace App\Console\Commands;

use App\Services\Satellite\CatchUp;
use Illuminate\Console\Command;

/** Lane satellite-node (W-0723): the catch-up of a person's own box with the main node, with backoff while it is away. */
class OwnSyncCatchUpCommand extends Command
{
    protected $signature = 'own-sync:catch-up';

    protected $description = 'Sync each own box with its main node when its time has come, and wait longer after each failed try';

    public function handle(CatchUp $catchUp): int
    {
        $r = $catchUp->tick();
        $this->info('Synced: '.$r['synced'].'. Failed: '.$r['failed'].'. Not due yet: '.$r['waiting'].'.');

        return self::SUCCESS;
    }
}
