<?php

namespace App\Services\Backup;

use App\Jobs\CheckNewestBackupsJob;
use Illuminate\Support\Facades\Artisan;

/**
 * The two backup requests of the owner, in one place (lane GF11):
 *
 *   make()   starts a backup of the rows of real people on the queue (`backup:people`, which also
 *            checks the backup it writes). The admin action "Run a backup now" (Admin\Actions\BackupNow)
 *            and the back-up-box guide call it.
 *   check()  starts a check of the newest backup of every kind (CheckNewestBackupsJob). The Backups
 *            page (Node\BackupsController::check) and the back-up-box guide call it.
 *
 * Both run in the background and return at once. Each returns null when it started, or one plain
 * sentence that says why it did not. Only the owner of the box asks for either.
 */
final class BackupRequests
{
    public const NOT_OWNER_MAKE = 'Only the owner of this box starts a backup.';

    public const NOT_OWNER_CHECK = 'Only the owner of this box checks the backups.';

    public function make(bool $owner): ?string
    {
        if (! $owner) {
            return self::NOT_OWNER_MAKE;
        }
        Artisan::queue('backup:people');

        return null;
    }

    public function check(bool $owner): ?string
    {
        if (! $owner) {
            return self::NOT_OWNER_CHECK;
        }
        CheckNewestBackupsJob::dispatch();

        return null;
    }
}
