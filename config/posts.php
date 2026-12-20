<?php

// Lane posts-reach (W-0541): the files a post can carry, and the reads of posts from linked nodes.
// Each limit can be changed in the .env file of the box.
return [
    'files' => [
        // The private disk the files live on, under posts/<post id>/.
        'disk' => env('POST_FILES_DISK', 'local'),
        // The most pictures one post carries.
        'max_pictures' => (int) env('POST_MAX_PICTURES', 6),
        // The largest picture, in megabytes.
        'picture_max_mb' => (int) env('POST_PICTURE_MAX_MB', 10),
        // The largest video or sound file, in megabytes. A post carries one of them at most.
        'media_max_mb' => (int) env('POST_MEDIA_MAX_MB', 50),
        // The file types a post keeps, by the ending of the name: the kind and the type the file is sent as.
        'types' => [
            'jpg' => ['picture', 'image/jpeg'],
            'jpeg' => ['picture', 'image/jpeg'],
            'png' => ['picture', 'image/png'],
            'gif' => ['picture', 'image/gif'],
            'webp' => ['picture', 'image/webp'],
            'mp4' => ['video', 'video/mp4'],
            'webm' => ['video', 'video/webm'],
            'mov' => ['video', 'video/quicktime'],
            'mp3' => ['sound', 'audio/mpeg'],
            'm4a' => ['sound', 'audio/mp4'],
            'ogg' => ['sound', 'audio/ogg'],
            'wav' => ['sound', 'audio/wav'],
        ],
    ],
    'reach' => [
        // The most posts one answer to a linked node holds.
        'max_posts' => (int) env('POST_REACH_MAX_POSTS', 50),
        // How long this node waits for a linked node, in seconds.
        'timeout_seconds' => (int) env('POST_REACH_TIMEOUT_SECONDS', 8),
        // How long this node waits for one file from a linked node, in seconds.
        'file_timeout_seconds' => (int) env('POST_REACH_FILE_TIMEOUT_SECONDS', 60),
        // How long one "Check linked nodes now" may take, in seconds. Links not asked in that time are asked by the next run.
        'pull_budget_seconds' => (int) env('POST_REACH_PULL_BUDGET_SECONDS', 20),
        // The largest file this node passes on from a linked node, in megabytes.
        'remote_file_max_mb' => (int) env('POST_REACH_FILE_MAX_MB', 50),
        // The most linked nodes one pull asks.
        'max_links' => (int) env('POST_REACH_MAX_LINKS', 50),
        // A source node that does not answer: a copy it last confirmed longer ago than this many days is removed.
        'unconfirmed_days' => (int) env('POST_REACH_UNCONFIRMED_DAYS', 30),
    ],
    // W-0827: posts a person brings in from the export file of another platform.
    'import' => [
        // The largest export file, in megabytes.
        'max_mb' => (int) env('POST_IMPORT_MAX_MB', 64),
        // The most new posts one request from the posts page writes. The same file sent again goes on.
        'posts_per_request' => (int) env('POST_IMPORT_POSTS_PER_REQUEST', 500),
    ],
    // Lane post-kinds (W-0751): the kinds of post the posts page shows in its views.
    'kinds' => [
        // The longest short video, in seconds. A longer video is a long video.
        'short_max_seconds' => (int) env('CGA_POST_SHORT_MAX_SECONDS', 90),
        // The time limit of one probe of a video, in seconds.
        'probe_seconds' => (int) env('CGA_MEDIA_PROBE_SECONDS', 20),
        // Posts per batch of the posts:kinds command. 0 derives it from the PHP memory limit.
        'backfill_chunk' => (int) env('CGA_POST_KIND_CHUNK', 0),
    ],
    // Lane feed-sources (W-0752): the feed by source.
    'sources' => [
        // How many days back a post counts as new, for the words "nothing new from this source".
        'new_days' => (int) env('CGA_FEED_NEW_DAYS', 7),
    ],
    // Lane media-copies (W-0754): copies of post media from linked nodes, kept on this node for a time.
    // The operator's values on the settings page win over these. An empty value is derived.
    'copies' => [
        // The disk the copies live on, under post-copies/. Empty means the disk of post files.
        'disk' => env('CGA_POST_COPY_DISK'),
        // The size of the copy store in megabytes. Empty derives it from the free disk space.
        'max_mb' => env('CGA_POST_COPY_MB'),
        // The share of the free disk space the store may use, from 0.01 to 0.5.
        'share' => (float) env('CGA_POST_COPY_SHARE', 0.05),
        // How long one copy is kept, in hours.
        'ttl_hours' => (int) env('CGA_POST_COPY_TTL_HOURS', 168),
        // How long the yes of the owner's node for one reader lasts, in minutes.
        'permit_minutes' => (int) env('CGA_POST_COPY_PERMIT_MINUTES', 720),
        // A copy not checked for this long is checked with the owner's node before it is served, in minutes.
        'recheck_minutes' => (int) env('CGA_POST_COPY_RECHECK_MINUTES', 60),
        // The slow schedule: copies not checked for this long are checked by the next run, in hours.
        'check_hours' => (int) env('CGA_POST_COPY_CHECK_HOURS', 6),
        // The size of one range read from the owner's node, in bytes. Empty derives it from the memory limit.
        'chunk_bytes' => env('CGA_POST_COPY_CHUNK_BYTES'),
    ],
];
