<?php

/*
 * W-1114. Paid ads for own posts, on the ad account the owner has at a platform. The platform charges the
 * owner there; this box keeps no card data. Each value can be set in the .env file of the node.
 */
return [
    // The minutes between two reads of the results of a running ad.
    'read_minutes' => (int) env('CGA_ADS_READ_MINUTES', 30),

    // The most days one ad runs.
    'most_days' => (int) env('CGA_ADS_MOST_DAYS', 90),

    // How many times the box tries to make or to start an ad while the platform does not answer. A stop has no such number.
    'tries' => (int) env('CGA_ADS_TRIES', 5),

    // How long one run of the clock works on ads, in seconds.
    'run_seconds' => (int) env('CGA_ADS_RUN_SECONDS', 50),
];
