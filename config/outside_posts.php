<?php

/*
 * Lane post-queue (W-0642, W-0644). The queue of outside posts and the rules each platform sets.
 *
 * EVERY RULE VALUE BELOW MUST BE CONFIRMED AGAINST THE PLATFORM'S OWN DOCUMENTATION BY THE NODE OWNER.
 * Platforms change their limits without notice. The values here are a starting point only. The node
 * operator changes a value on the publishing page (Platform rules), which is kept in the table
 * outside_platform_rules and wins over this file. A value can also be changed in this file. No code
 * change is needed for either.
 *
 * The keys of one rule set:
 *   name                 the platform's name as people know it
 *   text_max             the most characters in the text
 *   text_max_with_files  the most characters when the post carries files (a caption). Optional.
 *   text_required        true when the post must have a text
 *   files_min            the fewest files a post must carry
 *   files_max            the most files a post may carry
 *   kinds                the kinds of file the platform takes: image, video, audio, document
 *   kind_max             the most files of one kind, for example ['video' => 1]. Optional.
 *   one_kind             true when all files of one post must be of one kind
 *   formats              the file endings the platform takes
 *   max_mb               the largest file of each kind, in megabytes
 *   total_mb             the most megabytes of all files together. Optional.
 *   video_max_seconds    the longest video, in seconds. Checked when the length of the file is known.
 *   fields               more values the platform needs: key, label, required, max (characters)
 *
 * Text length is counted in characters. A platform that counts in another way (for example a web
 * address counted as a fixed number) is checked again by its own sender.
 */

return [
    // How many times the node tries to send one approved post before it stops. Env OUTSIDE_POSTS_MAX_ATTEMPTS.
    'max_attempts' => (int) env('OUTSIDE_POSTS_MAX_ATTEMPTS', 3),
    // The wait before the next try, in minutes, times the number of tries made. Env OUTSIDE_POSTS_RETRY_MINUTES.
    'retry_minutes' => (int) env('OUTSIDE_POSTS_RETRY_MINUTES', 5),
    // The most posts the scheduler hands to the queue in one minute. Env OUTSIDE_POSTS_PER_TICK.
    'per_tick' => (int) env('OUTSIDE_POSTS_PER_TICK', 25),
    // How long one send may take before the node treats it as stopped, in seconds. Longer than the job's own limit of 900 seconds. Env OUTSIDE_POSTS_SEND_SECONDS.
    'send_seconds' => (int) env('OUTSIDE_POSTS_SEND_SECONDS', 960),

    // The sender of each platform: platform key => class that implements App\Services\Publishing\PlatformAdapter.
    // A platform lane adds its line here. A platform with no line keeps its drafts, and the node says
    // that it cannot send to that platform yet.
    'adapters' => [
        // Lane platform-posts (W-0643): one sender per platform. Each is unverified against the real service until a test account is used.
        'youtube' => \App\Services\Publishing\Platforms\YouTubeAdapter::class,
        'facebook' => \App\Services\Publishing\Platforms\FacebookAdapter::class,
        'instagram' => \App\Services\Publishing\Platforms\InstagramAdapter::class,
        'threads' => \App\Services\Publishing\Platforms\ThreadsAdapter::class,
        'x' => \App\Services\Publishing\Platforms\XAdapter::class,
        'linkedin' => \App\Services\Publishing\Platforms\LinkedInAdapter::class,
        'mastodon' => \App\Services\Publishing\Platforms\MastodonAdapter::class,
        'tiktok' => \App\Services\Publishing\Platforms\TikTokAdapter::class,
        'reddit' => \App\Services\Publishing\Platforms\RedditAdapter::class,
        'discord' => \App\Services\Publishing\Platforms\DiscordAdapter::class,
        'telegram' => \App\Services\Publishing\Platforms\TelegramAdapter::class,
        'twitch' => \App\Services\Publishing\Platforms\TwitchAdapter::class,
    ],

    'platforms' => [
        'youtube' => [
            'name' => 'YouTube',
            'text_max' => 5000,
            'text_required' => false,
            'files_min' => 1,
            'files_max' => 1,
            'kinds' => ['video'],
            'one_kind' => true,
            'formats' => ['mp4', 'mov', 'm4v', 'webm', 'mkv', 'avi', 'wmv', 'flv', 'mpeg', 'mpg', '3gp'],
            'max_mb' => ['video' => 262144],
            'video_max_seconds' => 43200,
            'fields' => [
                ['key' => 'title', 'label' => 'Title', 'required' => true, 'max' => 100],
                // Lane platform-posts (W-0643): who can see the video. Empty means private.
                ['key' => 'visibility', 'label' => 'Who can see it: public, unlisted or private (empty means private)', 'required' => false, 'max' => 8],
            ],
        ],
        'facebook' => [
            'name' => 'Facebook page',
            'text_max' => 63206,
            'text_required' => false,
            'files_min' => 0,
            'files_max' => 10,
            'kinds' => ['image', 'video'],
            'kind_max' => ['video' => 1],
            'one_kind' => true,
            'formats' => ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'tiff', 'heic', 'mp4', 'mov'],
            'max_mb' => ['image' => 10, 'video' => 10240],
            'video_max_seconds' => 14400,
            'fields' => [],
        ],
        'instagram' => [
            'name' => 'Instagram',
            'text_max' => 2200,
            'text_required' => false,
            'files_min' => 1,
            'files_max' => 10,
            'kinds' => ['image', 'video'],
            'one_kind' => false,
            'formats' => ['jpg', 'jpeg', 'mp4', 'mov'],
            'max_mb' => ['image' => 8, 'video' => 1024],
            'video_max_seconds' => 900,
            'fields' => [],
        ],
        'threads' => [
            'name' => 'Threads',
            'text_max' => 500,
            'text_required' => false,
            'files_min' => 0,
            'files_max' => 20,
            'kinds' => ['image', 'video'],
            'one_kind' => false,
            'formats' => ['jpg', 'jpeg', 'png', 'mp4', 'mov'],
            'max_mb' => ['image' => 8, 'video' => 1024],
            'video_max_seconds' => 300,
            'fields' => [],
        ],
        'x' => [
            'name' => 'X',
            'text_max' => 280,
            'text_required' => false,
            'files_min' => 0,
            'files_max' => 4,
            'kinds' => ['image', 'video'],
            'kind_max' => ['video' => 1],
            'one_kind' => true,
            'formats' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4', 'mov'],
            'max_mb' => ['image' => 5, 'video' => 512],
            'video_max_seconds' => 140,
            'fields' => [],
        ],
        'linkedin' => [
            'name' => 'LinkedIn',
            'text_max' => 3000,
            'text_required' => false,
            'files_min' => 0,
            'files_max' => 20,
            'kinds' => ['image', 'video', 'document'],
            'kind_max' => ['video' => 1, 'document' => 1],
            'one_kind' => true,
            'formats' => ['jpg', 'jpeg', 'png', 'gif', 'mp4', 'pdf', 'pptx', 'docx'],
            'max_mb' => ['image' => 10, 'video' => 500, 'document' => 100],
            'video_max_seconds' => 1800,
            'fields' => [],
        ],
        'mastodon' => [
            'name' => 'Mastodon',
            'text_max' => 500,
            'text_required' => false,
            'files_min' => 0,
            'files_max' => 4,
            'kinds' => ['image', 'video', 'audio'],
            'one_kind' => false,
            'formats' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'avif', 'mp4', 'webm', 'mov', 'mp3', 'ogg', 'wav', 'flac', 'opus', 'm4a'],
            'max_mb' => ['image' => 16, 'video' => 99, 'audio' => 99],
            'fields' => [],
        ],
        'tiktok' => [
            'name' => 'TikTok',
            'text_max' => 2200,
            'text_required' => false,
            'files_min' => 1,
            'files_max' => 35,
            'kinds' => ['video', 'image'],
            'kind_max' => ['video' => 1],
            'one_kind' => true,
            'formats' => ['mp4', 'webm', 'mov', 'jpg', 'jpeg', 'webp'],
            'max_mb' => ['video' => 4096, 'image' => 20],
            'video_max_seconds' => 600,
            // Lane platform-posts (W-0643): who can see the video. Empty means private.
            'fields' => [
                ['key' => 'privacy', 'label' => 'Who can see it: public, friends, followers or private (empty means private)', 'required' => false, 'max' => 9],
            ],
        ],
        'reddit' => [
            'name' => 'Reddit',
            'text_max' => 40000,
            'text_required' => false,
            'files_min' => 0,
            'files_max' => 20,
            'kinds' => ['image', 'video'],
            'kind_max' => ['video' => 1],
            'one_kind' => true,
            'formats' => ['jpg', 'jpeg', 'png', 'gif', 'mp4', 'mov'],
            'max_mb' => ['image' => 20, 'video' => 1024],
            'video_max_seconds' => 900,
            'fields' => [
                ['key' => 'subreddit', 'label' => 'Community (subreddit)', 'required' => true, 'max' => 21],
                ['key' => 'title', 'label' => 'Title', 'required' => true, 'max' => 300],
            ],
        ],
        'discord' => [
            'name' => 'Discord',
            'text_max' => 2000,
            'text_required' => false,
            'files_min' => 0,
            'files_max' => 10,
            'kinds' => ['image', 'video', 'audio', 'document'],
            'one_kind' => false,
            'formats' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4', 'webm', 'mov', 'mp3', 'ogg', 'wav', 'm4a', 'pdf', 'txt', 'zip'],
            'max_mb' => ['image' => 10, 'video' => 10, 'audio' => 10, 'document' => 10],
            'total_mb' => 10,
            // Lane platform-posts (W-0643): the channel a bot posts to. A webhook needs none.
            'fields' => [
                ['key' => 'channel', 'label' => 'Channel ID (only for a bot; a webhook needs none)', 'required' => false, 'max' => 24],
            ],
        ],
        'telegram' => [
            'name' => 'Telegram',
            'text_max' => 4096,
            'text_max_with_files' => 1024,
            'text_required' => false,
            'files_min' => 0,
            'files_max' => 10,
            'kinds' => ['image', 'video', 'audio', 'document'],
            'one_kind' => false,
            'formats' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4', 'mov', 'mp3', 'ogg', 'm4a', 'pdf', 'zip', 'txt'],
            'max_mb' => ['image' => 10, 'video' => 50, 'audio' => 50, 'document' => 50],
            'fields' => [
                ['key' => 'chat', 'label' => 'Channel or chat (for example @yourchannel)', 'required' => true, 'max' => 64],
            ],
        ],
        'twitch' => [
            // A message in the chat of the channel. Twitch takes no files in a chat message.
            'name' => 'Twitch',
            'text_max' => 500,
            'text_required' => true,
            'files_min' => 0,
            'files_max' => 0,
            'kinds' => [],
            'one_kind' => true,
            'formats' => [],
            'max_mb' => [],
            // Lane platform-posts (W-0643): a new title for the channel, set before the message.
            'fields' => [
                ['key' => 'title', 'label' => 'New title of the channel (optional)', 'required' => false, 'max' => 140],
            ],
        ],
    ],
];
