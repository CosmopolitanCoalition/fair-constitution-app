<?php

namespace App\Services\Sites;

/**
 * W-1037: the disk of the box has no room for the next file of a site. An import or a move stops
 * on this refusal and goes on from the same item later. It never skips the file.
 */
class SiteNoRoom extends SiteRefused {}
