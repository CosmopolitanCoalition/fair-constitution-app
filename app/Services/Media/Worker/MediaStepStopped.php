<?php

namespace App\Services\Media\Worker;

/**
 * Lane media-worker (W-0633). The worker switch stopped the program in the middle of a step.
 * The step is not counted. It runs again when the worker is switched on.
 */
class MediaStepStopped extends \RuntimeException {}
