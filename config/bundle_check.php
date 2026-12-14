<?php

/*
 * Lane bundle-check (W-0747). The check that runs before a bundle program or a host package is
 * added, and before one is removed.
 *
 * The score starts at 100. Each finding takes away the points in the table below. A finding with
 * 0 points is shown and takes nothing away. A score below "hold_below" holds the install until the
 * node operator confirms it on a card that names the findings.
 *
 * Every number and every sentence here is data. A changed table changes the score. The sentences
 * are shown to people who are not technical: plain words, one idea each. ":name" style words are
 * filled in by the check.
 */
return [

    // An install with a score below this number waits for the node operator to confirm it.
    'hold_below' => (int) env('BUNDLE_CHECK_HOLD_BELOW', 60),

    // Public registries and package sources this node knows by name.
    'registries' => [
        'docker.io', 'ghcr.io', 'lscr.io', 'quay.io', 'registry.gitlab.com', 'mcr.microsoft.com',
        'deb.debian.org', 'security.debian.org', 'archive.raspberrypi.com', 'archive.ubuntu.com', 'ports.ubuntu.com', 'github.com',
    ],

    // Tags that move to a new version without notice.
    'moving_tags' => ['', 'latest', 'stable', 'edge', 'main', 'master', 'nightly', 'dev', 'rolling', 'current'],
    // A tag that starts with one of these moves too, for example "latest-ffmpeg".
    'moving_prefixes' => ['latest'],

    // Signing keys this node trusts, by key id. The node operator adds them in .env, separated by commas.
    'signing_keys' => array_values(array_filter(array_map('trim', explode(',', (string) env('BUNDLE_CHECK_SIGNING_KEYS', ''))))),

    // Folders of the box that a program should never mount. An exact match or a folder below one of the prefixes.
    'system_paths' => ['/', '/etc', '/root', '/boot', '/usr', '/bin', '/sbin', '/lib', '/var', '/var/run', '/run', '/proc', '/sys', '/dev', '/home'],
    'system_prefixes' => ['/etc/', '/root/', '/boot/', '/proc/', '/sys/', '/dev/', '/var/run/', '/run/', '/usr/', '/bin/', '/sbin/', '/lib/'],

    // The services of this node that are always there. A program may depend on them.
    'core_services' => ['app', 'nginx', 'postgres', 'redis', 'redis_queue', 'horizon', 'scheduler'],

    // The host ports the node itself uses. A new program that asks for one of them collides.
    'core_ports' => array_values(array_filter([
        (int) env('NGINX_HOST_PORT', 8080),
        (int) env('POSTGRES_HOST_PORT', 5432),
    ])),

    // How many routines the removal check reads across the whole node. It reads a person's own routines always.
    'routine_read_limit' => (int) env('BUNDLE_CHECK_ROUTINE_READ_LIMIT', 500),

    // The colour band and its text label of one finding, by its points. The first band whose "max" is not passed is used.
    'levels' => [
        ['max' => 0, 'level' => 'good', 'label' => 'Fine'],
        ['max' => 9, 'level' => 'notice', 'label' => 'Note'],
        ['max' => 24, 'level' => 'warning', 'label' => 'Caution'],
        ['max' => PHP_INT_MAX, 'level' => 'danger', 'label' => 'Risk'],
    ],

    // The points each finding takes away. A finding marked "each" counts once for every item it names.
    'points' => [
        'source.catalogue' => 0,
        'source.registry' => 5,
        'source.unknown' => 30,
        'source.insecure' => 15,
        'pin.digest' => 0,
        'pin.version' => 5,
        'pin.moving' => 15,
        'sig.verified' => 0,
        'sig.trusted' => 0,
        'sig.checksum' => 3,
        'sig.unverifiable' => 10,
        'sig.absent' => 15,
        'perm.none' => 0,
        'perm.privileged' => 40,
        'perm.host_network' => 20,
        'perm.docker_socket' => 40,
        'perm.capability' => 8,
        'perm.device' => 10,
        'perm.system_path' => 25,
        'perm.host_path_writable' => 5,
        'perm.host_path_read' => 1,
        'perm.root' => 5,
        'perm.user_unset' => 3,
        'perm.user' => 0,
        'port.none' => 0,
        'port.public' => 10,
        'port.local' => 1,
        'port.conflict' => 15,
        'dep.none' => 0,
        'dep.present' => 0,
        'dep.missing' => 10,
        'dep.dependents' => 0,
        'data.none' => 0,
        'data.host' => 0,
        'data.volume' => 0,
    ],

    // The plain sentence of each finding.
    'sentences' => [
        'source.catalogue' => 'It comes from the catalogue of this project.',
        'source.registry' => 'It comes from :address, a known public source.',
        'source.unknown' => 'It comes from :address. This node does not know that address.',
        'source.insecure' => 'It is fetched over plain http. Anyone on the way can change it.',
        'pin.digest' => 'Its version is fixed by a content fingerprint. It cannot change without notice.',
        'pin.version' => 'Its version is fixed by a name (:tag). The publisher can still replace it.',
        'pin.moving' => 'It follows a moving name (:tag). What you get can change at any time.',
        'sig.verified' => 'Its content is checked against a fingerprint before it runs.',
        'sig.trusted' => 'It is signed with a key this node trusts (:key).',
        'sig.checksum' => 'It comes with a checksum. The file is checked against it when it is downloaded.',
        'sig.unverifiable' => 'It is signed, but this node cannot check that signature here (:key).',
        'sig.absent' => 'It has no signature and no checksum.',
        'perm.none' => 'It asks for no extra rights.',
        'perm.privileged' => 'It asks for full control of the box (privileged mode).',
        'perm.host_network' => 'It shares the network of the box instead of having its own.',
        'perm.docker_socket' => 'It asks for the Docker control socket. With it, it can start any program on the box.',
        'perm.capability' => 'It asks for the extra right :cap.',
        'perm.device' => 'It asks for the device :device.',
        'perm.system_path' => 'It uses the system folder :path of the box.',
        'perm.host_path_writable' => 'It can write to the folder :path on the box.',
        'perm.host_path_read' => 'It can read the folder :path on the box.',
        'perm.root' => 'It runs as the main administrator account (root).',
        'perm.user_unset' => 'It does not say which account it runs as. Many programs then run as root.',
        'perm.user' => 'It runs as the account :user.',
        'port.none' => 'It opens no ports.',
        'port.public' => 'It opens port :port (:proto) on every address of the box. Other machines can reach it.',
        'port.local' => 'It opens port :port (:proto) on this box only (:ip).',
        'port.conflict' => 'Port :port is already used on this box.',
        'dep.none' => 'It needs nothing else on this box.',
        'dep.present' => 'It needs :name, which is on this box.',
        'dep.missing' => 'It needs :name, which is not on this box.',
        'dep.dependents' => 'These use it: :names.',
        'data.none' => 'It keeps no data of its own.',
        'data.host' => 'It keeps data in the folder :path on the box.',
        'data.volume' => 'It keeps data in the storage area :path.',
    ],

    // The name of each part of the check, in the order the page shows them.
    'parts' => [
        'source' => 'Where it comes from',
        'sig' => 'Signature or checksum',
        'perm' => 'Rights it asks for',
        'port' => 'Ports it opens',
        'dep' => 'What it needs and what needs it',
        'data' => 'Data it keeps',
    ],
];
