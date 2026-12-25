<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    // Public issue-composer link only; no GitHub credential or automatic publishing.
    'github' => [
        'issue_repository' => env('GITHUB_ISSUE_REPOSITORY', 'CosmopolitanCoalition/fair-constitution-app'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    | Cloudflare DNS-edit token for the broker channel (Mesh Roles & Channels of Trust).
    | The shared default; per-domain tokens may override it in cga.broker.domains. Lives
    | ONLY on the broker box (.env), NEVER federates, NEVER appears in a grant or response.
    */
    // The phone assistant (W-0622): the wss address of the stream bridge of this box (voice-assistant, phone stream),
    // as the telephone provider reaches it. Empty on a box with no bridge: the provider then hears and speaks.
    'phone_stream' => [
        'url' => env('PHONE_STREAM_URL'),
        // W-1118: where the call server of this box calls the same program, to bring a telephone call into a room. Inside the box network.
        'sip_host' => env('PHONE_STREAM_SIP_HOST', 'phone-stream:5062'),
    ],

    // The room device service on the box (volume, microphone, camera). Set on a box with a local display.
    'device' => [
        'url' => env('DEVICE_CONTROL_URL'),
        'token' => env('DEVICE_CONTROL_TOKEN'),
        'user' => env('DEVICE_CONTROL_USER'),
        // W-0994. More addresses of this box as the web server sees its own browser (comma list). The host of
        // the url and the loopback addresses always count.
        'local_addresses' => env('DEVICE_CONTROL_LOCAL_ADDRESSES', ''),
        // The network prefix of the containers beside the app (a proxy in front of the web server).
        'local_prefix' => (int) env('DEVICE_CONTROL_LOCAL_PREFIX', 16),
        // Seconds: the wait for one state read, the time one answer serves every screen, and the time the
        // service is left alone after it gave no answer.
        'state_seconds' => (int) env('DEVICE_CONTROL_STATE_SECONDS', 3),
        'state_keep_seconds' => (int) env('DEVICE_CONTROL_STATE_KEEP_SECONDS', 2),
        'down_seconds' => (int) env('DEVICE_CONTROL_DOWN_SECONDS', 15),
    ],

    'cloudflare' => [
        'dns_token' => env('CLOUDFLARE_DNS_TOKEN'),
    ],

    // Work row W-0532: the id of the Alexa skill of this box (amzn1.ask.skill...). Not a secret. Empty: every skill
    // that holds a key of a person is taken.
    'alexa' => [
        'skill_id' => env('ALEXA_SKILL_ID', ''),
    ],

];
