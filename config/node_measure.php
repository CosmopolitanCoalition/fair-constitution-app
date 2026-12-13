<?php

// Settings of the node measurement (php artisan node:measure). None of these is a size.
return [
    // A service is flagged when its process count is this many times its own earlier count.
    'process_factor' => (float) env('NODE_MEASURE_PROCESS_FACTOR', 3),
    // The flag also needs at least this many more processes than before, so a small service that goes from 2 to 7 is not flagged.
    'process_slack' => (int) env('NODE_MEASURE_PROCESS_SLACK', 20),
    // Samples older than this many days are removed at the end of a run.
    'keep_days' => (int) env('NODE_MEASURE_KEEP_DAYS', 60),
    // The service name of this container. Empty means: read it from the main program of the container.
    'service' => env('NODE_MEASURE_SERVICE'),
    // The file the host script writes (scripts/node-measure-host.sh). It holds every container of the box.
    'host_file' => env('NODE_MEASURE_HOST_FILE', storage_path('app/node-measure/host.tsv')),
];
