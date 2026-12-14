<?php

namespace App\Services\Monitoring;

use RuntimeException;

/**
 * Lane monitoring: a read from Zabbix or UniFi failed. Its message is one plain sentence that is
 * safe to show to the owner: it never holds an address or a key.
 */
class MonitorReadFailed extends RuntimeException {}
