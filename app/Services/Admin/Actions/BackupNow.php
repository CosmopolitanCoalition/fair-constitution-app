<?php

namespace App\Services\Admin\Actions;

use App\Services\Admin\AdminAction;

/** Starts a backup of the rows of real people. The backup runs on the queue, not in the page request. */
class BackupNow extends AdminAction
{
    public function id(): string
    {
        return 'backup_now';
    }

    public function name(): string
    {
        return __('Run a backup now');
    }

    public function description(): string
    {
        return __('Starts a backup of the data of the real people on this box. It runs in the background and is checked when it is written.');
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
        // The owner asked through the admin commands, which only the owner uses (AdminCommands::mayUse).
        app(\App\Services\Backup\BackupRequests::class)->make(true);

        return __('The backup has started. The backups page shows it when it is written.');
    }
}
