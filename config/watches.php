<?php

/**
 * Lane watches (W-0737): the node-wide settings of voice watches. Each value can be set in the
 * node's environment. The scheduler line runs once a minute. A watch is read only when its own
 * source interval has passed.
 */
return [
    // How often each kind of source is read, in seconds.
    'poll_seconds' => [
        'monitor' => (int) env('WATCHES_POLL_MONITOR_SECONDS', 60),
        'device' => (int) env('WATCHES_POLL_DEVICE_SECONDS', 30),
        'timer' => (int) env('WATCHES_POLL_TIMER_SECONDS', 15),
        'calendar' => (int) env('WATCHES_POLL_CALENDAR_SECONDS', 300),
    ],
    // When a source did not answer, it is read again after this many seconds.
    'retry_seconds' => (int) env('WATCHES_RETRY_SECONDS', 120),
    // The most watches one pass reads.
    'batch' => (int) env('WATCHES_BATCH', 100),
    // The most active watches one person may have.
    'max_active' => (int) env('WATCHES_MAX_ACTIVE', 25),
    // An ended watch is kept this many days, so the page can show it, then removed.
    'keep_days' => (int) env('WATCHES_KEEP_DAYS', 7),
    // A follow-up to the one question about an unclear watch is taken for this many seconds.
    'question_seconds' => (int) env('WATCHES_QUESTION_SECONDS', 120),
];
