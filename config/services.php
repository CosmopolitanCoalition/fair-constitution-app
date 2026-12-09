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
    // The room device service on the box (volume, microphone, camera). Set on a box with a local display.
    'device' => [
        'url' => env('DEVICE_CONTROL_URL'),
        'token' => env('DEVICE_CONTROL_TOKEN'),
        'user' => env('DEVICE_CONTROL_USER'),
    ],

    'cloudflare' => [
        'dns_token' => env('CLOUDFLARE_DNS_TOKEN'),
    ],

];
