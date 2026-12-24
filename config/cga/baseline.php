<?php

/*
|--------------------------------------------------------------------------
| Map baseline files (W-0794, lane mapserve)
|--------------------------------------------------------------------------
|
| One folder holds the map baseline of this box:
|
|   <dir>/out        the files this node serves to a linked node, and the folder
|                    scripts/baseline/load_baseline.sh loads from (MANIFEST.tsv,
|                    baseline_spec.tsv, NN_table.copy.zst)
|   <dir>/incoming   the files a fetch from another node is writing now
|   <dir>/load       the marks of the load program (<table>.loaded, <table>.indexed)
|
| A relative path is read from the application folder. The application folder is
| the same folder on the host and in the app container, so a relative path names
| the same files for the host step and for the app. The folder is kept out of git.
|
| CGA_BASELINE_DIR must be one folder under storage/app (storage/app/<name>, the name
| in lower-case letters, digits, - and _). The host step (scripts/ops/bundle_supervisor.py)
| takes only that form, so the app takes only that form too: both then read the same
| folder. Any other value gives the default, storage/app/baseline. An absolute path
| would name different folders on the host and in the app container.
|
*/

$baselineDir = rtrim(trim((string) env('CGA_BASELINE_DIR', '')), '/');

return [
    'dir' => preg_match('#^storage/app/[a-z0-9_-]{1,40}$#', $baselineDir) === 1 ? $baselineDir : 'storage/app/baseline',

    // The largest page of one file this node serves or asks for, in bytes. Empty = derived
    // from the memory limit of this container (BaselineFiles::pageBytes).
    'page_bytes' => env('CGA_BASELINE_PAGE_BYTES'),

    // The most seconds one queued fetch step runs before it hands over to the next step.
    'step_seconds' => env('CGA_BASELINE_STEP_SECONDS', 30),

    // The most seconds one fetch step waits for the lock of the baseline folder while another
    // step still writes (a stop and a quick start). Empty = the step time, at most 10 seconds.
    // The lock itself has no time limit: the operating system frees it when its process ends.
    'lock_wait_seconds' => env('CGA_BASELINE_LOCK_WAIT_SECONDS'),

    // The time limit of one page request to another node, in seconds.
    'page_timeout_seconds' => env('CGA_BASELINE_PAGE_TIMEOUT_SECONDS', 120),

    // The spec the load may use: the tables and columns of this repository. A fetched spec must
    // equal it line for line. Empty = scripts/baseline/baseline_spec.tsv. Not read from the env.
    'reference_spec' => null,

    // The disk space a fetch leaves free, in bytes, beyond the files it still has to write.
    // Empty = one twentieth of the disk that holds the baseline folder (BaselineFetch::reserveBytes).
    'free_reserve_bytes' => env('CGA_BASELINE_FREE_RESERVE_BYTES'),

    // The answer of the installer (W-0793): "hold" = this box holds the map data and the communities
    // of Earth, and gets missing files by itself in the background. "leave_out" = the installer left
    // them out (a light install may), and the box gets them when the owner asks. Empty = an older
    // box: nothing starts by itself until the owner switches it on (Tools to add, Map data).
    'map_data' => env('CGA_MAP_DATA'),

    // What other boxes may download here when the owner allows it (/map-bundle). The speed of one
    // download and of all downloads together, in bytes each second.
    'public_rate_bytes' => (int) env('CGA_BASELINE_PUBLIC_RATE_BYTES', 8 * 1024 * 1024),
    'public_total_bytes' => (int) env('CGA_BASELINE_PUBLIC_TOTAL_BYTES', 32 * 1024 * 1024),

    // W-0779: the address of a published community data bundle (a folder that holds BUNDLE.json,
    // MANIFEST.tsv, baseline_spec.tsv and the files, written by `php artisan baseline:publish`).
    // https only. A fresh box with no linked box downloads from it. Empty = no published bundle.
    // An address saved on the page (Tools to add, Map data) wins over this one.
    'bundle_url' => env('CGA_BASELINE_BUNDLE_URL'),

    // W-0779: the sha256 of the manifest of that bundle. When set, a bundle with another manifest
    // is refused. Empty = the sha256 that BUNDLE.json names (every file is still checked against it).
    'bundle_manifest_sha256' => env('CGA_BASELINE_BUNDLE_SHA256'),
];
