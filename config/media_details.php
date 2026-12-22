<?php

/*
 * Lane media-details (W-0727): the sizes of the details run.
 *
 * Every value is read here, so it also works when the configuration is cached. A value of 0 means
 * "derive from the host" (see App\Services\Media\Details\MediaDetails).
 */
return [
    // Milliseconds between two catalogue calls.
    'delay_ms' => (int) env('MEDIA_DETAILS_DELAY_MS', 500),
    // Folder entries one finding step reads. 0 follows the memory the worker may use.
    'chunk' => (int) env('MEDIA_DETAILS_CHUNK', 0),
    // The largest picture that is stored, in bytes. 0 follows the memory the worker may use.
    'art_max_bytes' => (int) env('MEDIA_DETAILS_ART_MAX_BYTES', 0),
    // The public music catalogue that needs no key (album and artist details). It allows one call
    // a second from one address, so this node leaves this many milliseconds between two calls.
    'music_gap_ms' => (int) env('MEDIA_DETAILS_MUSIC_GAP_MS', 1100),
    // Another copy of the music catalogue and of the cover archive. Empty uses the public ones.
    'music_api' => env('MEDIA_DETAILS_MUSIC_API', ''),
    'music_cover_base' => env('MEDIA_DETAILS_MUSIC_COVER_BASE', ''),
    // How this node names itself to the music catalogue. Empty uses the name of the app.
    'user_agent' => env('MEDIA_DETAILS_USER_AGENT', ''),
];
