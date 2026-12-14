<?php

/*
 * Lane publish-tools (W-0647). The values the assistant uses when it writes first drafts of
 * outside posts. The length limits of each platform come from config/outside_posts.php (and the
 * node operator's changes). This file adds only what that file does not hold.
 *
 * EVERY VALUE BELOW MUST BE CONFIRMED BY THE NODE OWNER. They are a starting point only.
 */

return [
    // The most tags (#word) a first draft carries on each platform. 0 means no tags.
    // A platform that is not listed takes the default.
    'tags_max' => [
        'youtube' => 3,
        'facebook' => 3,
        'instagram' => 10,
        'threads' => 1,
        'x' => 2,
        'linkedin' => 3,
        'mastodon' => 4,
        'tiktok' => 5,
        'reddit' => 0,
        'discord' => 0,
        'telegram' => 3,
        'twitch' => 0,
    ],
    'tags_default' => 3,

    // The most characters of a transcript that go to the owner's model. Env PUBLISH_TOOLS_TRANSCRIPT_CHARS.
    'transcript_chars' => (int) env('PUBLISH_TOOLS_TRANSCRIPT_CHARS', 6000),
    // The most bytes of a transcript file that are read at all. Env PUBLISH_TOOLS_TRANSCRIPT_BYTES.
    'transcript_bytes' => (int) env('PUBLISH_TOOLS_TRANSCRIPT_BYTES', 262144),
];
