<?php

/**
 * W-0523 - where the assistant's model runs. All values come from the environment.
 * With no endpoint set, the assistant answers from its phrase router and tools only.
 * The endpoint must speak the OpenAI chat-completions format (a self-hosted server,
 * a community model engine, or a cloud account).
 */
return [
    'endpoint' => env('ASSISTANT_ENDPOINT'),
    'api_key' => env('ASSISTANT_API_KEY'),
    'model' => env('ASSISTANT_MODEL'),
    'timeout' => (int) env('ASSISTANT_TIMEOUT', 60),
    'max_tool_rounds' => 4,
    'history_turns' => 12,
    // True when the node-wide model takes pictures. A person's own model carries its own answer.
    'vision' => filter_var(env('ASSISTANT_VISION', false), FILTER_VALIDATE_BOOL),
    // A picture of the screen the person shares with one request (W-0566).
    'picture' => [
        // The largest picture the node accepts, in kilobytes, after the browser scaled it.
        'max_kb' => (int) env('ASSISTANT_PICTURE_MAX_KB', 1536),
        // The longest side the node accepts, in pixels.
        'max_edge' => (int) env('ASSISTANT_PICTURE_MAX_EDGE', 2048),
        // How many pictures one person may send in a minute.
        'per_minute' => (int) env('ASSISTANT_PICTURES_PER_MINUTE', 6),
        // How many kept pictures one person may hold.
        'keep_max' => (int) env('ASSISTANT_PICTURES_KEEP_MAX', 200),
        // The private disk kept pictures live on, under people/<person id>/screens/.
        'disk' => env('ASSISTANT_PICTURES_DISK', 'local'),
    ],
];
