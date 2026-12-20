<?php

/**
 * Lane notifier (W-0736): the node-wide settings of the one notifier. A person sets their own
 * quiet hours, digest times, channels and flood window on the Notifier page of Settings.
 */
return [
    // A home or away mark older than this many minutes counts as not known.
    'presence_fresh_minutes' => (int) env('NOTIFIER_PRESENCE_FRESH_MINUTES', 720),
    // A held signal that waits for dictation or a call to end is checked again after this many seconds.
    'busy_recheck_seconds' => (int) env('NOTIFIER_BUSY_RECHECK_SECONDS', 30),
    // A call marked by the display ends by itself after this many seconds when no end is sent.
    'busy_max_seconds' => (int) env('NOTIFIER_BUSY_MAX_SECONDS', 7200),
    // A spoken signal that no room loop took in this many minutes is not spoken any more.
    'speech_late_minutes' => (int) env('NOTIFIER_SPEECH_LATE_MINUTES', 10),
    // The most people one signal to the whole node reaches.
    'node_audience_max' => (int) env('NOTIFIER_NODE_AUDIENCE_MAX', 500),
    // Work row W-0918: the most people one civic signal reaches (a ballot opening, a chamber vote, a hearing). They are
    // read in bounded chunks by the place, the body or the case, never over every account.
    'civic_audience_max' => (int) env('NOTIFIER_CIVIC_AUDIENCE_MAX', 5000),
    // The most held rows one release pass handles.
    'release_batch' => (int) env('NOTIFIER_RELEASE_BATCH', 200),
    // The record keeps each row this many days.
    'record_days' => (int) env('NOTIFIER_RECORD_DAYS', 30),
    // Lane notifier-join: presence read from a person's own Home Assistant. One pass reads at most this many people,
    // each at most once in this many seconds.
    'presence_batch' => (int) env('NOTIFIER_PRESENCE_BATCH', 50),
    'presence_poll_seconds' => (int) env('NOTIFIER_PRESENCE_POLL_SECONDS', 120),
    // One read waits at most this many seconds, and one pass stops after this many seconds, so the release of held
    // signals that follows the pass is never held back by a Home Assistant that does not answer.
    'presence_timeout_seconds' => (int) env('NOTIFIER_PRESENCE_TIMEOUT_SECONDS', 5),
    'presence_pass_seconds' => (int) env('NOTIFIER_PRESENCE_PASS_SECONDS', 20),
    // Lane notifier-join: a scheduled routine whose result no room said in this many minutes goes to the digest.
    // The routines page hands a result to a room for the same ten minutes.
    'routine_unspoken_after_minutes' => (int) env('NOTIFIER_ROUTINE_UNSPOKEN_AFTER_MINUTES', 10),
    // Lane notifier-join: the most routine results one pass sends to the digest.
    'routine_batch' => (int) env('NOTIFIER_ROUTINE_BATCH', 200),
    // The defaults of a person who saved no choices.
    'defaults' => [
        'digest_times' => ['08:00', '18:00'],
        'p1_channels' => ['screen', 'speech', 'push'],
        'p2_channels' => ['screen', 'speech'],
        'p3_channels' => ['screen'],
        'flood_window_minutes' => 10,
        'flood_count' => 1,
    ],
];
