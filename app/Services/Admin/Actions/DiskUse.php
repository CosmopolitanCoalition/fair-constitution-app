<?php

namespace App\Services\Admin\Actions;

use App\Services\Admin\AdminAction;
use App\Services\Assistant\HostHealth;

/** Reads how full the disks of the box are. */
class DiskUse extends AdminAction
{
    public function id(): string
    {
        return 'disk_use';
    }

    public function name(): string
    {
        return __('Show disk use');
    }

    public function description(): string
    {
        return __('Shows how full the system disk and the app storage are.');
    }

    public function changes(): bool
    {
        return false;
    }

    public function preview(array $args): string
    {
        return __('Read the size and the free space of the system disk and the app storage folder.');
    }

    public function phrases(): array
    {
        return ['disk use', 'disk usage'];
    }

    public function run(array $args): string
    {
        $lines = [];
        foreach (app(HostHealth::class)->snapshot()['disks'] as $d) {
            $lines[] = __(':label: :used GB used of :total GB (:pct percent).', ['label' => $d['label'], 'used' => sprintf('%.1f', $d['used'] / 1073741824), 'total' => sprintf('%.1f', $d['total'] / 1073741824), 'pct' => $d['pct']]);
        }

        return $lines === [] ? __('The disks could not be read on this box.') : implode("\n", $lines);
    }
}
