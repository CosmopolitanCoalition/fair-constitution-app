<?php

/*
 * Lane platform-posts (W-0643). The settings of the platform senders in app/Services/Publishing/Platforms.
 *
 * The addresses and field names of each platform are at the top of its own class, in one constant,
 * so the node owner or a later lane can correct them in one place. Each sender is written from the
 * public documentation of its platform. Each one is unverified against the real service until a
 * test account is used.
 *
 * Every value below can be changed with an environment value. Nothing here is a key or a token.
 */

return [
    // How long one call to a platform may take, in seconds. Env OUTSIDE_PLATFORMS_TIMEOUT.
    'timeout' => (int) env('OUTSIDE_PLATFORMS_TIMEOUT', 60),
    // How long one piece of a file upload may take, in seconds. Env OUTSIDE_PLATFORMS_UPLOAD_TIMEOUT.
    'upload_timeout' => (int) env('OUTSIDE_PLATFORMS_UPLOAD_TIMEOUT', 300),
    // The size of one upload piece, in megabytes. Each platform keeps it inside its own lower and upper
    // limit. A small box keeps it small: one piece is held in memory at a time. Env OUTSIDE_PLATFORMS_CHUNK_MB.
    'chunk_mb' => (int) env('OUTSIDE_PLATFORMS_CHUNK_MB', 8),
    // The wait between two looks at a file the platform still works on, in seconds. Env OUTSIDE_PLATFORMS_POLL_SECONDS.
    'poll_seconds' => (int) env('OUTSIDE_PLATFORMS_POLL_SECONDS', 5),
    // The most looks at one file the platform still works on. Env OUTSIDE_PLATFORMS_POLL_TIMES.
    'poll_times' => (int) env('OUTSIDE_PLATFORMS_POLL_TIMES', 60),
    // How long a platform may fetch a file of a post from this node (Instagram, Threads), in minutes. Env OUTSIDE_PLATFORMS_FILE_LINK_MINUTES.
    'file_link_minutes' => (int) env('OUTSIDE_PLATFORMS_FILE_LINK_MINUTES', 60),
    // The version of the LinkedIn interface the sender asks for (year and month). LinkedIn retires a
    // version about one year after it starts. Env OUTSIDE_PLATFORMS_LINKEDIN_VERSION.
    'linkedin_version' => (string) env('OUTSIDE_PLATFORMS_LINKEDIN_VERSION', '202506'),
];
