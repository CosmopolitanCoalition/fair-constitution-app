<?php

namespace App\Services\Display;

/**
 * The free space of the disk under a folder (W-0741, lane box-files). A copy from a USB drive checks it
 * before it starts and before it goes on. A test puts a fake in the container.
 */
class DiskSpace
{
    /** Free bytes under the folder, or null when the system cannot tell. */
    public function free(string $path): ?int
    {
        $free = @disk_free_space($path);

        return $free === false ? null : (int) $free;
    }
}
