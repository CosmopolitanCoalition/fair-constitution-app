<?php

namespace App\Services\Media\Worker;

/**
 * Lane media-worker (W-0633). A step cannot go on. The message is one plain sentence for the page.
 * $tail holds the last lines the program wrote, for the person who looks into it.
 */
class MediaStepFailed extends \RuntimeException
{
    public function __construct(string $message, public readonly string $tail = '')
    {
        parent::__construct($message);
    }
}
