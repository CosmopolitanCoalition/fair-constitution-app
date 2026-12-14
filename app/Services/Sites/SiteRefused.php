<?php

namespace App\Services\Sites;

use RuntimeException;

/**
 * Lane sites (W-0748): a refused change to a site. The message is one plain sentence the
 * editor shows to the person.
 */
class SiteRefused extends RuntimeException {}
