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
*/

return [
    'dir' => env('CGA_BASELINE_DIR', 'storage/app/baseline'),

    // The largest page of one file this node serves or asks for, in bytes. Empty = derived
    // from the memory limit of this container (BaselineFiles::pageBytes).
    'page_bytes' => env('CGA_BASELINE_PAGE_BYTES'),

    // The most seconds one queued fetch step runs before it hands over to the next step.
    'step_seconds' => env('CGA_BASELINE_STEP_SECONDS', 30),

    // The time limit of one page request to another node, in seconds.
    'page_timeout_seconds' => env('CGA_BASELINE_PAGE_TIMEOUT_SECONDS', 120),
];
