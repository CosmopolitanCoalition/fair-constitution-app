<?php

/*
 * W-0650, lane node-update - update and roll back the node from its update page. The node reads the
 * newest released version only when the owner presses Check, or once a day when the owner switched
 * the daily check on. Nothing updates by itself. The update runs on the box, in the box service
 * (device-control/node_update.py), reached over the same local channel and token as the other box
 * calls (services.device).
 */
return [
    // The public code source the installer downloads from (get-started.sh, REPO).
    'repository' => env('NODE_UPDATE_REPOSITORY', 'CosmopolitanCoalition/fair-constitution-app'),

    // Where the list of releases and the release file of one tag are read.
    'releases_url' => env('NODE_UPDATE_RELEASES_URL', 'https://api.github.com/repos/%s/releases'),
    'release_file_url' => env('NODE_UPDATE_RELEASE_FILE_URL', 'https://raw.githubusercontent.com/%s/%s/RELEASE.json'),

    // How long one read of the code source and one call to the box service may take, in seconds.
    'http_seconds' => (int) env('NODE_UPDATE_HTTP_SECONDS', 20),
    'box_seconds' => (int) env('NODE_UPDATE_BOX_SECONDS', 30),

    // How often the page asks for the state while a run is on its way, in seconds.
    'poll_seconds' => (int) env('NODE_UPDATE_POLL_SECONDS', 3),
];
