<?php

// Settings of resource offers (the Sharing page). Both are shares of the host, never a size.
return [
    // The share of the disk this node keeps for itself. The rest of the free space can be offered.
    'disk_reserve' => (float) env('RESOURCE_OFFERS_DISK_RESERVE', 0.2),
    // The share of the host memory this node keeps free on top of what its services use.
    'memory_reserve' => (float) env('RESOURCE_OFFERS_MEMORY_RESERVE', 0.15),
];
