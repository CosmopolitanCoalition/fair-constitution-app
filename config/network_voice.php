<?php

/**
 * Lane network-voice (W-0738): the settings of the assistant tools for the network.
 * Each value can be changed in the environment of the node.
 */
return [
    // The most open problems one answer reads aloud. The rest are on the Machines and network page.
    'problems_spoken' => (int) env('NETWORK_VOICE_PROBLEMS_SPOKEN', 10),
    // The most open problems one acknowledge request compares the words with.
    'problems_matched' => (int) env('NETWORK_VOICE_PROBLEMS_MATCHED', 200),
    // The most connections of one kind one request reads through.
    'sources_read' => (int) env('NETWORK_VOICE_SOURCES_READ', 5),
    // The most items one search for a measure asks Zabbix for. Zabbix sorts by name, so a small number hides an exact match.
    'items_found' => (int) env('NETWORK_VOICE_ITEMS_FOUND', 200),
    // The most numbers one graph read asks Zabbix for. They are then folded down to graph_points.
    'read_points' => (int) env('NETWORK_VOICE_READ_POINTS', 2000),
    // The most points the line chart draws.
    'graph_points' => (int) env('NETWORK_VOICE_GRAPH_POINTS', 240),
    // How long the last graph stays ready for the screen, in seconds.
    'graph_seconds' => (int) env('NETWORK_VOICE_GRAPH_SECONDS', 900),
    // The most clients one access point question reads from one UniFi controller.
    'clients_read' => (int) env('NETWORK_VOICE_CLIENTS_READ', 2000),
    // How long an acknowledge card waits for a yes, in minutes.
    'card_minutes' => (int) env('NETWORK_VOICE_CARD_MINUTES', 10),
];
