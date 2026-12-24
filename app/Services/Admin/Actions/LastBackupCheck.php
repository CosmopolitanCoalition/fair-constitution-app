<?php

namespace App\Services\Admin\Actions;

use App\Services\Admin\AdminAction;
use App\Services\Backup\BackupStatus;

/** Reads when each kind of backup was last made and last checked. */
class LastBackupCheck extends AdminAction
{
    public function id(): string
    {
        return 'last_backup_check';
    }

    public function name(): string
    {
        return __('Show the last backup check');
    }

    public function description(): string
    {
        return __('Shows, for each kind of backup, when the newest one was made and what its last check found.');
    }

    public function changes(): bool
    {
        return false;
    }

    public function preview(array $args): string
    {
        return __('Read the newest backup folder of each kind and the last recorded check.');
    }

    public function phrases(): array
    {
        return ['last backup check', 'backup check', 'last backup'];
    }

    public function run(array $args): string
    {
        try {
            $summary = app(BackupStatus::class)->summary(true);
        } catch (\Throwable) {
            return __('The backup records could not be read on this box.');
        }
        $lines = [];
        foreach ($summary['kinds'] as $k) {
            $made = $k['last_backup'] ? (isset($k['last_backup']['made_at']) ? __('made :at', ['at' => $k['last_backup']['made_at']]) : __('made at an unknown time')) : __('no backup yet');
            $check = $k['last_check'] ? __('last check :status at :at', ['status' => $k['last_check']['status'], 'at' => $k['last_check']['at'] ?? __('an unknown time')]) : __('never checked');
            $lines[] = ucfirst((string) $k['kind']).': '.$made.', '.$check.'.'
                .(($k['last_check']['detail'] ?? null) ? "\n  ".mb_substr((string) $k['last_check']['detail'], 0, 300) : '');
        }

        return $lines === [] ? __('This box has no backup kinds.') : implode("\n", $lines);
    }
}
