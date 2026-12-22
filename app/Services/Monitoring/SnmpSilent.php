<?php

namespace App\Services\Monitoring;

/** Work row W-0849: the device gave no answer. SNMP gives no answer for a wrong community word too. */
class SnmpSilent extends \RuntimeException {}
