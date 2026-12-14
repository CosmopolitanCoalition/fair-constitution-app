<?php

/**
 * Lane monitoring (W-0724, W-0739): the node-wide settings of machine and network monitoring.
 * The owner edits the priority table of each connection on the Machines and network page.
 */
return [
    // A connection is read again when its last read is older than this many seconds.
    'poll_seconds' => (int) env('MONITORING_POLL_SECONDS', 120),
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
    // The priority table a new connection starts with. 1 interrupts, 2 is said once, 3 waits for the digest, 0 is ignored.
    'priorities' => [
        // Zabbix severities: 0 not classified, 1 information, 2 warning, 3 average, 4 high, 5 disaster.
        'zabbix' => ['0' => 3, '1' => 3, '2' => 3, '3' => 2, '4' => 1, '5' => 1],
        'unifi' => ['device_offline' => 2, 'wan_down' => 1, 'unknown_client' => 2],
    ],
];
