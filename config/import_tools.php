<?php

/*
 * Lane import-tools (W-0665). The settings of the import commands (php artisan import:...).
 * Each value can be set in the .env file of the node.
 */
return [
    // The folder of the small state files of stopped runs. Empty means storage/app/import-state.
    'state_path' => env('CGA_IMPORT_STATE_PATH', ''),

    // Files read between two progress lines and two saves of the state file.
    'chunk' => (int) env('CGA_IMPORT_CHUNK', 25),

    // The most files one run lists in a folder.
    'max_files' => (int) env('CGA_IMPORT_MAX_FILES', 200000),

    // The share of the disk that a copy of media or attachments leaves free, in percent.
    // The free space left is at least this share of the disk, and at least keep_free_min_mb.
    'keep_free_percent' => (float) env('CGA_IMPORT_KEEP_FREE_PERCENT', 5),
    'keep_free_min_mb' => (int) env('CGA_IMPORT_KEEP_FREE_MIN_MB', 256),

    // One step of a media copy job copies at most this many files and this many megabytes
    // (one larger file is copied alone). A small board keeps the defaults; a large box may raise them.
    'media_files_per_step' => (int) env('CGA_IMPORT_MEDIA_FILES_PER_STEP', 50),
    'media_mb_per_step' => (int) env('CGA_IMPORT_MEDIA_MB_PER_STEP', 512),
];
