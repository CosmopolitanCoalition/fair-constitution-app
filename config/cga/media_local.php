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
*/

return [

    'local_root' => env('CGA_MEDIA_LOCAL_ROOT'),

    'website_base_url' => env(
        'CGA_MEDIA_WEBSITE_URL',
        'https://cosmopolitancoalition.org/wp-content/uploads'
    ),

    'manifest_path' => env('CGA_MEDIA_MANIFEST'),

];
