<?php

/**
 * Lane monitoring (W-0724, W-0739): the node-wide settings of machine and network monitoring.
 * The owner edits the priority table of each connection on the Machines and network page.
 */
return [
    // A connection is read again when its last read is older than this many seconds.
    'poll_seconds' => (int) env('MONITORING_POLL_SECONDS', 120),
    // A UniFi controller is read again after this many seconds. The scheduler runs once a minute, so 45 means
    // every minute: an access point that is down for one minute is seen.
    'poll_seconds_unifi' => (int) env('MONITORING_POLL_SECONDS_UNIFI', 45),
    // The most UniFi devices one read asks in detail, to learn which device each one is connected to.
    // A network with more devices is read in parts, one part each pass.
    'uplinks_read' => (int) env('MONITORING_UPLINKS_READ', 60),
    // The most connections one scheduler pass reads.
    'batch' => (int) env('MONITORING_BATCH', 50),
    // The rows asked for in one page of a read from Zabbix or UniFi.
    'page_size' => (int) env('MONITORING_PAGE_SIZE', 100),
    // The most pages of one kind one read takes. What is past the last page waits for the next pass.
    'max_pages' => (int) env('MONITORING_MAX_PAGES', 10),
    // The most devices the page shows for one controller.
    'devices_shown' => (int) env('MONITORING_DEVICES_SHOWN', 2000),
    // The most problems the page shows for one connection.
    'problems_shown' => (int) env('MONITORING_PROBLEMS_SHOWN', 200),
    // The deepest level the topology tree draws.
    'tree_depth' => (int) env('MONITORING_TREE_DEPTH', 12),
    // A read of a device over SNMP: the seconds one try waits, the tries before the device counts as offline, and the most ports read.
    'snmp_timeout' => (float) env('MONITORING_SNMP_TIMEOUT', 2),
    'snmp_tries' => (int) env('MONITORING_SNMP_TRIES', 3),
    'snmp_ports' => (int) env('MONITORING_SNMP_PORTS', 128),
    // The priority table a new connection starts with. 1 interrupts, 2 is said once, 3 waits for the digest, 0 is ignored.
    'priorities' => [
        // Zabbix severities: 0 not classified, 1 information, 2 warning, 3 average, 4 high, 5 disaster.
        'zabbix' => ['0' => 3, '1' => 3, '2' => 3, '3' => 2, '4' => 1, '5' => 1],
        // A device the box watches itself over SNMP. A port goes down each time a computer on it sleeps, so that starts as ignored.
        'snmp' => ['device_offline' => 2, 'port_down' => 0],
        'unifi' => ['device_offline' => 2, 'wan_down' => 1, 'unknown_client' => 2],
    ],
];
