<?php

// Lane node-watch-copies (W-0742, W-0668): a linked node watches this node, and sealed copies of
// this node's backup go to a linked node the owner chose. Every size left empty here is worked out
// from the box at run time.

return [
    'watch' => [
        // Seconds between two checks of a watched node, when the owner did not choose. The floor
        // keeps a watcher from asking too often.
        'every_seconds' => (int) env('NODE_WATCH_EVERY_SECONDS', 300),
        'every_floor_seconds' => (int) env('NODE_WATCH_EVERY_FLOOR_SECONDS', 60),
        // Checks in a row without an answer before the owner is told.
        'misses' => (int) env('NODE_WATCH_MISSES', 3),
        // The longest quiet time a node may announce before an update or a shutdown.
        'quiet_max_minutes' => (int) env('NODE_WATCH_QUIET_MAX_MINUTES', 1440),
        // Seconds one check may wait for an answer.
        'check_timeout_seconds' => (int) env('NODE_WATCH_CHECK_TIMEOUT_SECONDS', 10),
        // Watches checked in one run of node:care-run.
        'batch' => (int) env('NODE_WATCH_BATCH', 200),
    ],

    'copies' => [
        // The folder where this node keeps the sealed copies it holds for other nodes.
        'root' => env('NODE_COPIES_DIR') ?: storage_path('app/node-copies'),
        // The scratch folder of a restore drill. It is emptied after each drill.
        'drill_root' => env('NODE_COPIES_DRILL_DIR') ?: storage_path('app/node-copies-drill'),
        // Bytes of one chunk before it is sealed. Empty: one sixty-fourth of the memory this
        // process may use, between 64 KB and 4 MB.
        'chunk_bytes' => env('NODE_COPIES_CHUNK_BYTES'),
        // Hours between two copies, when the owner did not choose.
        'every_hours' => (int) env('NODE_COPIES_EVERY_HOURS', 24),
        // Seconds one run spends sending chunks. The next run continues.
        'run_seconds' => (int) env('NODE_COPIES_RUN_SECONDS', 240),
        // What this node keeps for each node that sends copies here, when the operator did not set it.
        'keep' => (int) env('NODE_COPIES_KEEP', 3),
        // Bytes kept for each node. Empty: one tenth of the free disk space.
        'space_bytes' => env('NODE_COPIES_SPACE_BYTES'),
        'space_share' => (float) env('NODE_COPIES_SPACE_SHARE', 0.10),
        // The most chunks and rows one restore drill reads.
        'drill_max_chunks' => (int) env('NODE_COPIES_DRILL_MAX_CHUNKS', 512),
        'drill_max_rows' => (int) env('NODE_COPIES_DRILL_MAX_ROWS', 20000),
    ],
];
