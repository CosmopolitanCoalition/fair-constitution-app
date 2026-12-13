<?php

namespace App\Services\Admin\Actions;

use App\Services\Admin\AdminAction;
use Illuminate\Support\Facades\Artisan;

/** Starts a backup of the rows of real people. The backup runs on the queue, not in the page request. */
class BackupNow extends AdminAction
{
    public function id(): string
    {
        return 'backup_now';
    }

    public function name(): string
    {
        return 'Run a backup now';
    }

    public function description(): string
    {
        return 'Starts a backup of the data of the real people on this node. It runs in the background and is checked when it is written.';
    }

    public function changes(): bool
    {
        return true;
    }

    public function preview(array $args): string
    {
        return 'php artisan backup:people (as a background job)';
    }

    public function phrases(): array
    {
        return ['run a backup', 'run backup', 'backup now', 'back up now'];
    }

    public function run(array $args): string
    {
        Artisan::queue('backup:people');

        return 'The backup has started. The backups page shows it when it is written.';
    }
}
