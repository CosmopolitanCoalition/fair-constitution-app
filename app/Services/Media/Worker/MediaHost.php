<?php

namespace App\Services\Media\Worker;

use App\Support\HostCapacity;

/**
 * Lane media-worker (W-0633). The facts of the box that size the media worker: the cores and the
 * memory this container may use.
 *
 * The cores are the processor count, lowered by the container's processor quota when one is set
 * (/sys/fs/cgroup/cpu.max). The memory is the container's memory limit when one is set
 * (/sys/fs/cgroup/memory.max), else the memory of the host (/proc/meminfo).
 *
 * A test passes its own values to the constructor, so the sizing can be checked on any box.
 */
class MediaHost
{
    public function __construct(private readonly ?int $fixedCores = null, private readonly ?int $fixedMemoryMb = null) {}

    public function cores(): int
    {
        if ($this->fixedCores !== null) {
            return max(1, $this->fixedCores);
        }
        $cores = HostCapacity::cpuCores();
        $quota = self::readFile('/sys/fs/cgroup/cpu.max');
        if ($quota !== null && preg_match('/^(\d+)\s+(\d+)/', $quota, $m) && (int) $m[2] > 0) {
            $cores = min($cores, max(1, (int) ceil((int) $m[1] / (int) $m[2])));
        }

        return max(1, $cores);
    }

    /** The memory this container may use, in MB. */
    public function memoryMb(): int
    {
        if ($this->fixedMemoryMb !== null) {
            return max(64, $this->fixedMemoryMb);
        }
        $host = (int) round(HostCapacity::hostMemoryGb() * 1024);
        $limit = self::readFile('/sys/fs/cgroup/memory.max');
        if ($limit !== null && preg_match('/^\d+$/', $limit)) {
            $host = min($host, (int) intdiv((int) $limit, 1048576));
        }

        return max(64, $host);
    }

    /** The first line of a small system file, or null when it cannot be read. */
    private static function readFile(string $path): ?string
    {
        if (! is_readable($path)) {
            return null;
        }
        $text = @file_get_contents($path, false, null, 0, 256);

        return is_string($text) ? trim(strtok($text, "\n") ?: '') : null;
    }
}
