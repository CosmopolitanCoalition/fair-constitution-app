<?php

namespace App\Services\Media\Worker;

/**
 * Lane project-files. The env values of the media worker, read through config/media_worker.php so
 * they survive config:cache. A reader names the value by its env name, as before.
 */
final class MediaWorkerEnv
{
    /** The env name of each value, and its key in config/media_worker.php. */
    public const KEYS = [
        'CGA_MEDIA_JOBS' => 'jobs',
        'CGA_MEDIA_THREADS' => 'threads',
        'CGA_MEDIA_JOB_MB' => 'job_mb',
        'CGA_MEDIA_MEMORY_SHARE' => 'memory_share',
        'CGA_MEDIA_CORE_RESERVE' => 'core_reserve',
        'CGA_MEDIA_SEGMENT_SECONDS' => 'segment_seconds',
        'CGA_MEDIA_STEP_SECONDS' => 'step_seconds',
        'CGA_MEDIA_PROBE_SECONDS' => 'probe_seconds',
        'CGA_MEDIA_PLAY_CACHE_MB' => 'play_cache_mb',
        'CGA_MEDIA_PLAY_CACHE_SHARE' => 'play_cache_share',
        'CGA_MEDIA_TAKE_WINDOW_SECONDS' => 'take_window_seconds',
        'CGA_MEDIA_STT_PROGRAM' => 'stt_program',
        'CGA_MEDIA_STT_MODEL' => 'stt_model',
        'CGA_TRANSLATE_BATCH_CHARS' => 'translate_batch_chars',
        'CGA_TRANSLATE_BATCH_LINES' => 'translate_batch_lines',
        'CGA_TRANSLATE_BATCH_MAX' => 'translate_batch_max',
    ];

    /** The full config key of one env name, for config() and for a test that sets a value. */
    public static function configKey(string $envName): string
    {
        return 'media_worker.'.(self::KEYS[$envName] ?? strtolower($envName));
    }

    /** The value of one env name, as the configuration holds it. Null when it is not set. */
    public static function get(string $envName, mixed $default = null): mixed
    {
        return config(self::configKey($envName), $default);
    }

    /** Is a value set for this env name? */
    public static function isSet(string $envName): bool
    {
        $v = self::get($envName);

        return $v !== null && $v !== '';
    }
}
