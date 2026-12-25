<?php

// W-1114: the open social protocol (ActivityPub). People on outside networks such as Mastodon can follow the
// public posts of a person or an organization that switched this on. Each value can be changed in the .env file.
return [
    // False switches it off for the whole box: nobody can start it, and every address of it answers "not found".
    'enabled' => (bool) env('CGA_OPEN_SOCIAL', true),

    // How long a new or changed post waits before it leaves, in seconds. Pictures arrive in this time, and
    // the owner can still hold the post back. A delete does not wait.
    'wait_seconds' => (int) env('CGA_OPEN_SOCIAL_WAIT_SECONDS', 60),

    // A post that is older than this, in hours, is not announced by itself. It still stands on the public profile.
    'announce_hours' => (int) env('CGA_OPEN_SOCIAL_ANNOUNCE_HOURS', 48),

    // The most followers of one profile, waiting ones included.
    'max_followers' => (int) env('CGA_OPEN_SOCIAL_MAX_FOLLOWERS', 10000),

    // Posts on one page of the public list.
    'page' => (int) env('CGA_OPEN_SOCIAL_PAGE', 20),

    // How long one run of the sender works, and how long it waits for one server, in seconds.
    'run_seconds' => (int) env('CGA_OPEN_SOCIAL_RUN_SECONDS', 50),
    'timeout_seconds' => (int) env('CGA_OPEN_SOCIAL_TIMEOUT_SECONDS', 10),

    // The waits between the tries of one delivery, in seconds. After the last one the delivery is given up.
    'retry_seconds' => [60, 300, 1800, 7200, 28800, 86400, 172800],

    // The largest message this box takes, and the largest profile it reads, in kilobytes.
    'max_kb' => (int) env('CGA_OPEN_SOCIAL_MAX_KB', 256),

    // How far the date of a signed message may be from the clock of this box, in minutes.
    'clock_minutes' => (int) env('CGA_OPEN_SOCIAL_CLOCK_MINUTES', 60),

    // How many profiles this box reads in one minute: from one server, and from all servers.
    'reads_per_server' => (int) env('CGA_OPEN_SOCIAL_READS_PER_SERVER', 30),
    'reads_per_minute' => (int) env('CGA_OPEN_SOCIAL_READS_PER_MINUTE', 300),

    // How long the box keeps the key of an account that does not follow, and an account that left, in days.
    'keep_key_days' => 30,
    'keep_left_days' => 90,

    // Names nobody can take, because a reader would think that the box itself speaks.
    'reserved' => ['admin', 'administrator', 'root', 'support', 'help', 'security', 'abuse', 'postmaster', 'webmaster', 'moderator', 'operator', 'system', 'node', 'box', 'official', 'statecraft', 'everyone', 'all', 'here'],
];
