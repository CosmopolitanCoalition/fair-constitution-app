<?php

/*
 * Lane project-files: the env values of the media worker, read here so they also work when the
 * configuration is cached (php artisan config:cache). The code reads them through
 * App\Services\Media\Worker\MediaWorkerEnv, by their env names.
 *
 * Each value is the raw env text, or the default the code used before. An empty value means
 * "derive from the host" (see MediaWorkerSizing) or "use the built-in default".
 */
return [
    // The sizing of the worker (MediaWorkerSizing).
    'jobs' => env('CGA_MEDIA_JOBS'),
    'threads' => env('CGA_MEDIA_THREADS'),
    'job_mb' => env('CGA_MEDIA_JOB_MB'),
    'memory_share' => env('CGA_MEDIA_MEMORY_SHARE'),
    'core_reserve' => env('CGA_MEDIA_CORE_RESERVE'),
    'segment_seconds' => env('CGA_MEDIA_SEGMENT_SECONDS'),
    'step_seconds' => env('CGA_MEDIA_STEP_SECONDS'),

    // A film the browser cannot decode plays while it is changed (LivePlay). 0 turns it off.
    'live' => env('CGA_MEDIA_LIVE', '1'),

    // Playable copies (PlayCopies, PlayCopyCache).
    'probe_seconds' => env('CGA_MEDIA_PROBE_SECONDS'),
    'play_cache_mb' => env('CGA_MEDIA_PLAY_CACHE_MB'),
    'play_cache_share' => env('CGA_MEDIA_PLAY_CACHE_SHARE'),

    // A raw recording (TakesJob, SpeechToText).
    'take_window_seconds' => env('CGA_MEDIA_TAKE_WINDOW_SECONDS'),
    'stt_program' => env('CGA_MEDIA_STT_PROGRAM', ''),
    'stt_model' => env('CGA_MEDIA_STT_MODEL', ''),

    // Text translation in batches (TranslateTextJob).
    'translate_batch_chars' => env('CGA_TRANSLATE_BATCH_CHARS'),
    'translate_batch_lines' => env('CGA_TRANSLATE_BATCH_LINES'),
    'translate_batch_max' => env('CGA_TRANSLATE_BATCH_MAX'),
];
