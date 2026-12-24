<?php

// Backups of this node: where they are written, what they hold, and how many are kept.
// Every size left empty here is worked out from the box at run time (see App\Services\Backup\BackupStore).

return [
    // The folder that holds every kind of backup, one sub-folder per kind. The people backup keeps
    // its own setting (BACKUP_PEOPLE_DIR); the default puts all kinds side by side.
    'root' => env('BACKUP_DIR') ?: dirname((string) (env('BACKUP_PEOPLE_DIR') ?: storage_path('app/backups/people'))),
    'people_dir' => env('BACKUP_PEOPLE_DIR') ?: storage_path('app/backups/people'),

    // Work row W-0920: the hours the newest backup of a kind may be old before the owner is told it
    // did not run. The people and messages backups run each hour; the files backup each night. The
    // whole-database backup counts only when its weekly run was chosen (database.plan).
    'missed_hours' => [
        'people' => (int) env('BACKUP_PEOPLE_MISSED_HOURS', 3),
        'matrix' => (int) env('BACKUP_MATRIX_MISSED_HOURS', 3),
        'files' => (int) env('BACKUP_FILES_MISSED_HOURS', 26),
        'database' => (int) env('BACKUP_DATABASE_MISSED_HOURS', 192),
    ],

    // Backups kept per kind. Older ones are removed after a good new one. The messages backup runs
    // each hour. Empty: 48 of them, or fewer when they would take more than a twentieth of the free disk.
    'keep' => [
        'people' => (int) env('BACKUP_PEOPLE_KEEP', 48),
        'matrix' => env('BACKUP_MATRIX_KEEP'),
        'files' => (int) env('BACKUP_FILES_KEEP', 7),
        'database' => (int) env('BACKUP_DATABASE_KEEP', 2),
    ],

    'matrix' => [
        // The chat server's databases on the shared Postgres server (docker/postgres/init.sql).
        'databases' => array_values(array_filter(array_map('trim', explode(',', (string) env('BACKUP_MATRIX_DATABASES', 'matrix,matrix_auth'))))),
        // The app connection whose host, port, user and password reach those databases.
        'connection' => env('BACKUP_MATRIX_CONNECTION', 'pgsql'),
        // auto: pg_dump when the program is present, else rows streamed through PHP. Or: pg_dump | php.
        'method' => env('BACKUP_MATRIX_METHOD', 'auto'),
        // Parallel pg_dump jobs. Empty: a quarter of the cores, between 1 and 4.
        'jobs' => env('BACKUP_MATRIX_JOBS'),
    ],

    'files' => [
        // Folders that hold files of real people, as name=path pairs. Empty: the private disk and the
        // public disk. Folders that the app can make again from the database are left out below.
        'stores' => env('BACKUP_FILE_STORES'),
        'skip' => ['jurisdiction-previews', '.gitignore'],
        // Bytes per archive part. Empty: worked out from the free disk space.
        'part_bytes' => env('BACKUP_FILES_PART_BYTES'),
    ],

    // Tier 2, the whole database (backup:database). The operator starts it.
    'database' => [
        // W-0513: how the whole database is copied on a schedule, until the owner sets a plan on the
        // Backups page (App\Services\Backup\BackupPlans). Empty: not at all. "weekly-dump": a
        // dump each week, sent to the backup target, a full restore test each month, and an alert when
        // one of them is late. The other methods of the trial (scripts/ops/backup_trial.sh) need a
        // change of the database server, so no value here starts them.
        'plan' => env('BACKUP_DATABASE_PLAN'),
        // A full restore test runs each month (App\Services\Backup\RestoreDrill). Days after which it
        // counts as late.
        'test_days' => (int) env('BACKUP_DATABASE_TEST_DAYS', 35),
        // A table is simulation scale when the catalog estimates this many rows or more, or when it
        // is larger than `mass_bytes`. Such a table is written with the rows of real people only when
        // it links to a person, and is left out when it does not. Empty `mass_bytes`: one eighth of
        // the free space on the backup disk, and never under 256 MB.
        'mass_rows' => env('BACKUP_DATABASE_MASS_ROWS', 1000000),
        'mass_bytes' => env('BACKUP_DATABASE_MASS_BYTES'),
        // Tables the app fills again by itself. They are left out at any size.
        'skip' => ['cache', 'cache_locks', 'sessions', 'jobs', 'job_batches'],
        // auto: pg_dump when the program is present, else rows streamed through PHP. Or: pg_dump | php.
        'method' => env('BACKUP_DATABASE_METHOD', 'auto'),
    ],

    // W-0511, W-0513: an attached drive as the second place. `dir` is where the drive program of the
    // machine (scripts/ops/backup_drive.py) shows its state and the one backup folder of the drive.
    // `wish` is the file the app writes the choice of the owner to. The drive itself is never in the container.
    'drive' => [
        'dir' => env('BACKUP_DRIVE_VIEW', '/backup-drive'),
        'wish' => env('BACKUP_DRIVE_WISH') ?: storage_path('app/backup-drive/wish.json'),
    ],
    // The largest file the second place takes. Empty: worked out from the format of its disk.
    'place_max_file_bytes' => env('BACKUP_PLACE_MAX_FILE_BYTES'),

    // Lane sec-rest (W-0660): the key that seals each backup of every kind. Empty: the APP_KEY of this box.
    // Keep a copy of this key (or of APP_KEY) apart from the backups: a restore needs it.
    'seal_key' => env('BACKUP_SEAL_KEY'),

    // Rows read per batch by the PHP database stream. Empty: worked out from the memory limit.
    'batch_rows' => env('BACKUP_BATCH_ROWS'),

    // Seconds one transfer command (rsync, or one upload) may run before it is stopped. The next
    // delivery run continues from the files already sent.
    'transfer_timeout' => (int) env('BACKUP_TRANSFER_TIMEOUT', 3000),
];
