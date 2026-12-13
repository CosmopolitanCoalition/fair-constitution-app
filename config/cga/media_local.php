<?php

/*
|--------------------------------------------------------------------------
| CGA local media library (W-0448)
|--------------------------------------------------------------------------
|
| config/cga/media.php is GENERATED (the catalog registry). These are the
| HAND-KEPT operator settings for the self-hosted library, split into their
| own file so a media-registry regeneration never touches them. Laravel loads
| config/cga/<file>.php as cga.<file>, so these read back as
| config('cga.media_local.local_root') and config('cga.media_local.website_base_url').
|
|   - local_root         override the library root (default public_path('media/Subjects'));
|                        set CGA_MEDIA_LOCAL_ROOT to serve E:\Subjects with no copy.
|   - website_base_url   the Cloudflare origin the website-download pull reads from.
|                        The address saved in Setup Step 2 wins over it.
|   - manifest_path      the path of the source's file list, relative to the
|                        download address (CGA_MEDIA_MANIFEST). Empty means the
|                        source publishes none and no request is made for it.
|                        The list is JSON: {"files": {"Subjects/<Subject>/<file>":
|                        {"bytes": 123, "sha256": "<hex>"}}}. `media:check
|                        --write-manifest=<file>` writes one from a checked library.
|   - upload             limits for the video manager (W-0449). A zero means
|                        "work it out on this box": the piece size comes from the
|                        PHP request limits, and the largest film comes from the
|                        free space on the library disk.
*/

return [

    'local_root' => env('CGA_MEDIA_LOCAL_ROOT'),

    'website_base_url' => env(
        'CGA_MEDIA_WEBSITE_URL',
        'https://cosmopolitancoalition.org/wp-content/uploads'
    ),

    'manifest_path' => env('CGA_MEDIA_MANIFEST'),
    'upload' => [
        // Bytes in one piece of an upload. 0 = from the PHP request limits.
        'chunk_bytes' => (int) env('CGA_MEDIA_UPLOAD_CHUNK_BYTES', 0),

        // The largest file of each kind, in bytes. 0 = no fixed limit; the
        // free space on the library disk is then the only limit.
        'max_bytes' => [
            'master'   => (int) env('CGA_MEDIA_UPLOAD_MAX_MASTER_BYTES', 0),
            'audio'    => (int) env('CGA_MEDIA_UPLOAD_MAX_AUDIO_BYTES', 0),
            'captions' => (int) env('CGA_MEDIA_UPLOAD_MAX_CAPTIONS_BYTES', 4 * 1024 * 1024),
        ],

        // Space an upload never takes. 0 = the fraction below of the whole disk.
        'reserve_bytes'    => (int) env('CGA_MEDIA_UPLOAD_RESERVE_BYTES', 0),
        'reserve_fraction' => (float) env('CGA_MEDIA_UPLOAD_RESERVE_FRACTION', 0.05),

        // An upload that got no new piece for this many hours is cleared.
        'stale_hours' => (int) env('CGA_MEDIA_UPLOAD_STALE_HOURS', 48),

        // true: the agent of an active organization (role R-23) can manage
        // films, as well as an operator. false: an operator only.
        'role_holders' => (bool) env('CGA_MEDIA_UPLOAD_ROLE_HOLDERS', true),
    ],

];
