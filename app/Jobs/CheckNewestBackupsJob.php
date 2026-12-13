<?php

namespace App\Jobs;

use App\Services\Backup\BackupStatus;
use App\Services\Backup\BackupStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Checks the newest backup of every kind against its manifest and records each result. Started by
 * the operator from the backups page. Files are hashed as streams, one at a time.
 */
class CheckNewestBackupsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 3300;

    public function handle(BackupStatus $status): void
    {
        foreach (BackupStore::KINDS as $kind) {
            $status->check($kind);
        }
    }
}
