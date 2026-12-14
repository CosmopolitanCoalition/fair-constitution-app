<?php

/*
 * Lane account-close-export (W-0651): the settings of a person's data export and of a closed account.
 * Each value can be set in the environment of the node.
 */
return [
    'close' => [
        // Days a closed account's private rows are kept. Within them the operator can reopen the account.
        'wait_days' => (int) env('ACCOUNT_CLOSE_WAIT_DAYS', 30),
        // Rows removed in one step of the removal job. Each step commits on its own.
        'purge_batch' => (int) env('ACCOUNT_PURGE_BATCH', 500),
    ],
    'export' => [
        // The disk that holds the person's own folder. The archive is written under people/<id>/exports.
        'disk' => env('ACCOUNT_EXPORT_DISK', env('HOUSEHOLD_FILES_DISK', 'local')),
        // Days an archive is kept before it is deleted.
        'keep_days' => (int) env('ACCOUNT_EXPORT_KEEP_DAYS', 7),
        // Minutes a download link works after the person confirmed who they are.
        'link_minutes' => (int) env('ACCOUNT_EXPORT_LINK_MINUTES', 15),
        // Files added to the archive in one batch, and the most bytes in one batch.
        'batch_files' => (int) env('ACCOUNT_EXPORT_BATCH_FILES', 100),
        'batch_bytes' => (int) env('ACCOUNT_EXPORT_BATCH_BYTES', 64 * 1024 * 1024),
        // Seconds one run of the job works before it hands over to the next run.
        'run_seconds' => (int) env('ACCOUNT_EXPORT_RUN_SECONDS', 20),
        // The most entries read in the person's media folder when the list of files is made.
        'media_entries' => (int) env('ACCOUNT_EXPORT_MEDIA_ENTRIES', 20000),
        // Free space kept on the disk beyond the size of the archive, in bytes.
        'free_margin' => (int) env('ACCOUNT_EXPORT_FREE_MARGIN', 50 * 1024 * 1024),
        // A running export with no progress for this many minutes is started again by the upkeep.
        'stall_minutes' => (int) env('ACCOUNT_EXPORT_STALL_MINUTES', 10),
    ],
];
