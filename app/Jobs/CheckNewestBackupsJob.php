<?php

namespace App\Jobs;

use App\Services\Backup\BackupStatus;
use App\Services\Backup\BackupStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Checks the newest backup of every kind against its manifest and records each result. Started by
 * the operator from the backups page. Files are hashed as streams, one at a time. It runs on the
 * long-running queue, whose workers set no time limit and do not hand a running job to a second
 * worker. One check waits in the queue at a time.
 */
class CheckNewestBackupsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 0;

    /** Seconds the waiting lock lasts when no worker takes the job. */
    public int $uniqueFor = 900;

    public function __construct()
    {
        $this->onQueue('long-running');
    }

    public function handle(BackupStatus $status): void
    {
        foreach (BackupStore::KINDS as $kind) {
            $status->check($kind);
        }
    }
}
