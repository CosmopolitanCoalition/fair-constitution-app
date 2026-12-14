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
];
