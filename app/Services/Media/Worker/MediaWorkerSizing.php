<?php

namespace App\Services\Media\Worker;

/**
 * Lane media-worker (W-0633). How much the media worker does at once, derived from the box.
 *
 *   usable cores   the cores less a reserve for the web app (one core when the box has more than two)
 *   jobs at once   one job for each two usable cores, and no more than the memory share funds
 *   threads a job  the usable cores divided among the jobs, lowered until the memory share funds them
 *   job memory     a base for the program plus a part for each thread
 *   piece length   the seconds of media one step handles: shorter on a small box, so a stop loses less
 *   step limit     the time limit of one step: many times the piece length, so a slow box still ends
 *
 * Every value has an env override, read through config/media_worker.php (MediaWorkerEnv):
 *   CGA_MEDIA_JOBS, CGA_MEDIA_THREADS, CGA_MEDIA_JOB_MB, CGA_MEDIA_MEMORY_SHARE,
 *   CGA_MEDIA_CORE_RESERVE, CGA_MEDIA_SEGMENT_SECONDS, CGA_MEDIA_STEP_SECONDS.
 *
 * On a Raspberry Pi with 4 cores and 4 GB this gives one job with three threads.
 */
class MediaWorkerSizing
{
    /** The memory one media program holds before its threads, MB. Measured with ffmpeg at 1080p. */
    private const BASE_MB = 160;

    /** The memory one more thread adds, MB. */
    private const THREAD_MB = 48;

    public function __construct(private readonly MediaHost $host) {}

    public function usableCores(): int
    {
        $cores = $this->host->cores();
        $reserve = self::envInt('CGA_MEDIA_CORE_RESERVE');
        $reserve ??= $cores > 2 ? 1 : 0;

        return max(1, $cores - max(0, $reserve));
    }

    /** The share of the container memory the media jobs may hold together, in MB. */
    public function memoryBudgetMb(): int
    {
        $share = (float) (MediaWorkerEnv::get('CGA_MEDIA_MEMORY_SHARE') ?: 0.5);
        $share = $share > 0.05 && $share <= 1.0 ? $share : 0.5;

        return max(64, (int) floor($this->host->memoryMb() * $share));
    }

    /** The memory one job with this many threads is charged, MB. */
    public function jobMb(int $threads): int
    {
        return self::envInt('CGA_MEDIA_JOB_MB') ?? self::BASE_MB + self::THREAD_MB * max(1, $threads);
    }

    public function jobs(): int
    {
        $set = self::envInt('CGA_MEDIA_JOBS');
        if ($set !== null && $set > 0) {
            return $set;
        }
        $byCores = max(1, intdiv($this->usableCores(), 2));
        $byMemory = max(1, intdiv($this->memoryBudgetMb(), $this->jobMb(min(2, $this->usableCores()))));

        return max(1, min($byCores, $byMemory));
    }

    public function threads(): int
    {
        $set = self::envInt('CGA_MEDIA_THREADS');
        if ($set !== null && $set > 0) {
            return $set;
        }
        $jobs = $this->jobs();
        $threads = max(1, intdiv($this->usableCores(), $jobs));
        while ($threads > 1 && $jobs * $this->jobMb($threads) > $this->memoryBudgetMb()) {
            $threads--;
        }

        return $threads;
    }

    /** The seconds of media one step handles. */
    public function segmentSeconds(): int
    {
        $set = self::envInt('CGA_MEDIA_SEGMENT_SECONDS');
        if ($set !== null && $set > 0) {
            return $set;
        }

        return max(30, min(300, 60 * $this->threads()));
    }

    /** The time limit of one step, in seconds. */
    public function stepSeconds(): int
    {
        $set = self::envInt('CGA_MEDIA_STEP_SECONDS');
        if ($set !== null && $set > 0) {
            return $set;
        }

        return max(600, $this->segmentSeconds() * 20);
    }

    /**
     * Every value for the worker page, with the names of the values an env setting gave.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $set = [];
        foreach (['CGA_MEDIA_JOBS', 'CGA_MEDIA_THREADS', 'CGA_MEDIA_JOB_MB', 'CGA_MEDIA_MEMORY_SHARE', 'CGA_MEDIA_CORE_RESERVE', 'CGA_MEDIA_SEGMENT_SECONDS', 'CGA_MEDIA_STEP_SECONDS'] as $name) {
            if (MediaWorkerEnv::isSet($name)) {
                $set[] = $name;
            }
        }
        $threads = $this->threads();

        return [
            'cores' => $this->host->cores(), 'memory_mb' => $this->host->memoryMb(), 'usable_cores' => $this->usableCores(),
            'memory_budget_mb' => $this->memoryBudgetMb(), 'jobs' => $this->jobs(), 'threads' => $threads,
            'job_mb' => $this->jobMb($threads), 'segment_seconds' => $this->segmentSeconds(), 'step_seconds' => $this->stepSeconds(),
            'overrides' => $set,
        ];
    }

    private static function envInt(string $name): ?int
    {
        $v = MediaWorkerEnv::get($name);
        if ($v === null || $v === '' || ! is_numeric($v)) {
            return null;
        }

        return (int) $v;
    }
}
