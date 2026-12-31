<?php

/*
 * Lane satellite-node (W-0723, W-0726): the bounds of a satellite node.
 * App\Services\Satellite\CatchUp and App\Services\Satellite\VoiceRelay read them.
 */
return [
    // The catch-up with the main node. The scheduler asks every minute; a link is tried only when its time has come.
    'catch_up' => [
        // Seconds between two syncs while the main node answers. Empty: one minute, and five minutes on a box with 1 GB of memory.
        'every_s' => env('SATELLITE_SYNC_EVERY_S'),
        // Seconds before the first try again after a failed try. Each failure in a row doubles it.
        'backoff_base_s' => (int) env('SATELLITE_SYNC_BACKOFF_BASE_S', 60),
        // The longest wait between two tries, in seconds.
        'backoff_max_s' => (int) env('SATELLITE_SYNC_BACKOFF_MAX_S', 3600),
        // The most links one scheduler tick syncs.
        'links_per_tick' => (int) env('SATELLITE_SYNC_LINKS_PER_TICK', 10),
    ],

    // Where a satellite turns speech into text when its setting is "automatic". The numbers are
    // read from the host. The speech engines run here when the share of host memory given to them
    // holds their appetite and the host has enough cores; otherwise the speech goes to the main node.
    'voice' => [
        // The share of host memory the speech engines may take.
        'memory_share' => (float) env('SATELLITE_VOICE_MEMORY_SHARE', 0.25),
        // The memory the speech to text and text to speech engines need together, in MB.
        'appetite_mb' => (int) env('SATELLITE_VOICE_APPETITE_MB', 1000),
        // The fewest cores that answer a spoken request in time.
        'min_cores' => (int) env('SATELLITE_VOICE_MIN_CORES', 4),
    ],

    // A typed question on a satellite with no model of its own goes to the person's main node.
    // The satellite waits this many seconds for the answer. Then it answers by itself. It does not try again.
    'typed' => [
        'timeout_s' => (int) env('SATELLITE_TYPED_TIMEOUT_S', 60),
        // The most earlier lines of the conversation that go with the question.
        'history' => (int) env('SATELLITE_TYPED_HISTORY', 12),
    ],

    // Lane main-media: a helper box lists and plays the owner's own library on the main box.
    'media' => [
        // Seconds the helper box waits for the main box. It does not try again.
        'timeout_s' => (int) env('SATELLITE_MEDIA_TIMEOUT_S', 8),
        // Hours the address of one file stays open on the main box.
        'play_hours' => (float) env('SATELLITE_MEDIA_PLAY_HOURS', 6),
    ],
];
