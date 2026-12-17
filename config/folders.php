<?php

// Setup flow S7.4 (W-0781): the owner gives the home address and the home network on the server
// tools page. They are kept in storage/app/folders-network.json. A value in .env comes first.
// The file server's port is published by docker compose from .env: FOLDERS_BIND_ADDRESS, else
// FOLDERS_PAGE_BIND_ADDRESS. The host step (scripts/ops/bundle_supervisor.py) copies the page value
// into FOLDERS_PAGE_BIND_ADDRESS before each start of the file share. This file never reads that name.
// A box with a cached config reads this file once, at config:cache. S7.4 rebuilds that cache after
// a save (App\Services\Setup\Steps\S7_4), so every reader sees the new values.
$foldersNetworkFile = storage_path('app/folders-network.json');
$foldersNetwork = (static function (string $file): array {
    $read = is_readable($file) ? json_decode((string) @file_get_contents($file), true) : null;

    return is_array($read) ? $read : [];
})($foldersNetworkFile);

// Lane home-shares (W-0729): the home file share of the node (bundle "folders").
return [
    // The address of this box on the home network. The file server answers on this address only.
    // The default 127.0.0.1 reaches nothing outside the box: the operator sets the home address.
    'bind_address' => env('FOLDERS_BIND_ADDRESS') ?: ($foldersNetwork['bind_address'] ?? '127.0.0.1'),
    // The home network, as address/size, for example 192.168.1.0/24. Only computers in it may connect.
    'home_network' => env('FOLDERS_HOME_NETWORK') ?: ($foldersNetwork['home_network'] ?? ''),
    // The .env values alone, so S7.4 can tell which value comes first when the config is cached.
    'bind_address_env' => env('FOLDERS_BIND_ADDRESS') ?: null,
    'home_network_env' => env('FOLDERS_HOME_NETWORK') ?: null,
    // The file the server tools page writes (setup flow S7.4).
    'network_file' => $foldersNetworkFile,
    // The name the computers on the home network see for this box.
    'server_name' => env('FOLDERS_SERVER_NAME', 'statecraft'),
    // The folder that holds the shares, on the private disk of household files.
    'root' => 'folders',
    // The folder inside the file server container where that folder is mounted.
    'container_root' => '/shares',
    // Where the node writes the file server's settings, under storage/app.
    'config_dir' => 'folders-config',
    // The group that the app and the file server share, so both read and write the files.
    'group_id' => (int) env('FOLDERS_GROUP_ID', 33),
    // The first number given to a share sign-in. Each sign-in keeps its number.
    'first_uid' => 21000,
    // Folders that are never shared, under the folders root. The locked folder is one of them.
    'never_shared' => ['locked'],
    // The most files one scan looks at in one shared folder, and how deep it looks.
    'scan_files' => (int) env('FOLDERS_SCAN_FILES', 2000),
    'scan_depth' => 4,
    // A file changed less than this many seconds ago is still being written. The next scan takes it.
    'settle_seconds' => 10,
];
