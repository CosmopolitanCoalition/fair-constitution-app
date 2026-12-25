<?php

/*
 * W-1114. The archive of a person's or an organization's own posts from other platforms, read from
 * the export file each platform gives. Each value can be set in the .env file of the node.
 */
return [
    // The disk the kept pictures and videos live on, under outside-archive/. It must be a disk of this box.
    'disk' => env('CGA_ARCHIVE_DISK', 'local'),

    // The largest export file, in megabytes. 0 means the free disk space decides (import_tools.keep_free_* stays free).
    'max_mb' => (int) env('CGA_ARCHIVE_MAX_MB', 0),

    // One piece of an upload, in bytes. 0 derives it from the request size PHP accepts on this box.
    'piece_bytes' => (int) env('CGA_ARCHIVE_PIECE_BYTES', 0),

    // The most files one export file may hold.
    'max_entries' => (int) env('CGA_ARCHIVE_MAX_ENTRIES', 1000000),

    // The most bytes one post (or one conversation) of an export file may take in memory, in megabytes.
    'item_mb' => (int) env('CGA_ARCHIVE_ITEM_MB', 32),

    // How long one run of the reader works before it saves its place and ends, in seconds.
    'run_seconds' => (int) env('CGA_ARCHIVE_RUN_SECONDS', 50),

    // The place in the file is saved after this many posts.
    'save_every' => (int) env('CGA_ARCHIVE_SAVE_EVERY', 100),

    // An export file that was not finished is removed after this many days with no change.
    'keep_days' => (int) env('CGA_ARCHIVE_KEEP_DAYS', 7),

    // The own new posts of a connected account (it is off for each account until its owner switches it on).
    // The minutes between two reads of one account.
    'read_minutes' => (int) env('CGA_ARCHIVE_READ_MINUTES', 360),

    // The most pages of posts one run asks a service for. The next run goes on from there.
    'read_pages' => (int) env('CGA_ARCHIVE_READ_PAGES', 10),

    // How many days back the first read goes when the owner names no number.
    'back_days' => (int) env('CGA_ARCHIVE_BACK_DAYS', 30),

    // The largest picture, video or sound file fetched from a service, in megabytes.
    'fetch_mb' => (int) env('CGA_ARCHIVE_FETCH_MB', 1024),

    // The files an archive keeps, by the ending of the name: the kind and the type the file is sent as.
    'types' => [
        'jpg' => ['picture', 'image/jpeg'],
        'jpeg' => ['picture', 'image/jpeg'],
        'png' => ['picture', 'image/png'],
        'gif' => ['picture', 'image/gif'],
        'webp' => ['picture', 'image/webp'],
        'heic' => ['picture', 'image/heic'],
        'avif' => ['picture', 'image/avif'],
        'mp4' => ['video', 'video/mp4'],
        'm4v' => ['video', 'video/mp4'],
        'webm' => ['video', 'video/webm'],
        'mov' => ['video', 'video/quicktime'],
        'mkv' => ['video', 'video/x-matroska'],
        'avi' => ['video', 'video/x-msvideo'],
        '3gp' => ['video', 'video/3gpp'],
        'mp3' => ['sound', 'audio/mpeg'],
        'm4a' => ['sound', 'audio/mp4'],
        'aac' => ['sound', 'audio/aac'],
        'ogg' => ['sound', 'audio/ogg'],
        'wav' => ['sound', 'audio/wav'],
    ],
];
