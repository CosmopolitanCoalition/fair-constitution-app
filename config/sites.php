<?php

/*
 * W-1037: the working sizes of websites. A site has no fixed number of pages or pictures. What
 * limits it is the free space of the disk (import_tools.keep_free_percent and keep_free_min_mb).
 */
return [
    // An import and a move work this long in one run of the queue, then the next run goes on from the next item.
    'run_seconds' => max(5, (int) env('CGA_SITES_RUN_SECONDS', 300)),

    // The finished file of a move stays on the box this many days, then it is removed.
    'move_keep_days' => max(1, (int) env('CGA_SITES_MOVE_KEEP_DAYS', 7)),
];
