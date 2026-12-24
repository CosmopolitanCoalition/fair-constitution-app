<?php

/*
 * Lane node-mail (W-0501, W-0683): the defaults of the node's own mail server and of the account
 * mails. The node operator changes the limits on the page "Mail on this node". A value saved there
 * wins. Each default below can also be set in the .env file.
 */

return [
    // The shared secret the mail container sends with each message it hands to the app. When it is
    // empty, `php artisan node:mail-config` makes one in storage/app/mail/inbound.secret.
    'inbound_secret' => env('NODE_MAIL_INBOUND_SECRET'),

    // The folder under storage/ where the configuration for the mail container is written.
    'dir' => env('NODE_MAIL_DIR', 'app/mail'),

    // The address the mail container uses to reach this app inside the box network.
    'app_url' => env('NODE_MAIL_APP_URL', 'http://nginx'),

    // The mailer in config/mail.php that reaches the node's own mail server.
    'mailer' => env('NODE_MAIL_MAILER', 'node'),

    // W-0501: the mail server inside the box network, as the port test finds it.
    'host' => env('NODE_MAIL_HOST', 'mail'),

    // The mail servers the test of port 25 opens to see if the line lets mail out. It reads their greeting and sends no mail.
    'port_test_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('NODE_MAIL_PORT_TEST_HOSTS', 'gmail-smtp-in.l.google.com,mta5.am0.yahoodns.net'))))),

    // The port two boxes use between them when one carries the mail of the other. It is not the port a mail program uses.
    'path_port' => (int) env('MAIL_PATH_PORT', 2465),

    // The second port for mail from outside, for a relay service that delivers on another port than 25.
    'service_port' => (int) env('MAIL_SERVICE_PORT', 2525),

    // The name in the DNS record of the signing key.
    'dkim_selector' => env('NODE_MAIL_DKIM_SELECTOR', 'cga1'),

    // The largest message the server takes, in kilobytes.
    'max_message_kb' => (int) env('NODE_MAIL_MAX_MESSAGE_KB', 25600),

    // The largest file in a message that is kept, in kilobytes. A larger file is left out and named in the text.
    'max_attachment_kb' => (int) env('NODE_MAIL_MAX_ATTACHMENT_KB', 10240),

    // The most messages one outside sender may deliver to this node in one hour.
    'inbound_per_sender_hour' => (int) env('NODE_MAIL_INBOUND_PER_SENDER_HOUR', 120),

    // The most messages one person of this node may send out in one hour.
    'outbound_per_person_hour' => (int) env('NODE_MAIL_OUTBOUND_PER_PERSON_HOUR', 60),

    // The most "forgot password" requests for one address, and from one sender, in one hour.
    'reset_per_address_hour' => (int) env('NODE_MAIL_RESET_PER_ADDRESS_HOUR', 3),
    'reset_per_sender_hour' => (int) env('NODE_MAIL_RESET_PER_SENDER_HOUR', 10),

    // How long a password reset link works, in minutes.
    'reset_link_minutes' => (int) env('NODE_MAIL_RESET_LINK_MINUTES', 60),

    // How long an address confirmation link works, in hours.
    'confirm_link_hours' => (int) env('NODE_MAIL_CONFIRM_LINK_HOURS', 48),

    // How many days the mail log is kept, and how many days a password request or an ended confirmation link is kept.
    'log_days' => (int) env('NODE_MAIL_LOG_DAYS', 90),
    'request_days' => (int) env('NODE_MAIL_REQUEST_DAYS', 7),

    // How many approved messages one run of the sender handles.
    'send_batch' => (int) env('NODE_MAIL_SEND_BATCH', 50),

    // How many people of a household receive a message sent to the household's address.
    'group_members_max' => (int) env('NODE_MAIL_GROUP_MEMBERS_MAX', 50),

    // W-0508: hosted inboxes. The operator of the host changes the first three on the page "Mail on this box".
    'hosted' => [
        // How many days mail waits for the box of the person, the room of one inbox, and the most inboxes.
        'keep_days' => (int) env('NODE_MAIL_HOSTED_KEEP_DAYS', 30),
        'quota_mb' => (int) env('NODE_MAIL_HOSTED_QUOTA_MB', 50),
        'people_max' => (int) env('NODE_MAIL_HOSTED_PEOPLE_MAX', 1000),
        // How often the box of the person collects, and how many inboxes one run handles.
        'collect_minutes' => (int) env('NODE_MAIL_HOSTED_COLLECT_MINUTES', 5),
        'batch' => (int) env('NODE_MAIL_HOSTED_BATCH', 100),
    ],
];
