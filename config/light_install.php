<?php

/*
 * Light install (light-install lane, W-0722): the env values the light installer writes, read
 * here so they also work when the configuration is cached (php artisan config:cache).
 * App\Support\LightInstall reads them.
 */
return [
    // "light" on a box installed by scripts/install/light-install.sh; "full" everywhere else.
    'profile' => env('CGA_INSTALL_PROFILE', 'full'),

    // The memory in MB the full install needs on this host, as the installer derived it.
    'bound_mb' => env('CGA_LIGHT_BOUND_MB'),

    // The release this box runs, from the installer.
    'version' => env('CGA_VERSION'),
];
