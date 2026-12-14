<?php

// Lane home-shares (W-0729): the home file share of the node (bundle "folders").
return [
    // The address of this box on the home network. The file server answers on this address only.
    // The default 127.0.0.1 reaches nothing outside the box: the operator sets the home address.
    'bind_address' => env('FOLDERS_BIND_ADDRESS', '127.0.0.1'),
    // The home network, as address/size, for example 192.168.1.0/24. Only computers in it may connect.
    'home_network' => env('FOLDERS_HOME_NETWORK', ''),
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
