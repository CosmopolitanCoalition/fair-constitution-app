<?php

namespace App\Services\Media;

use RuntimeException;

/**
 * W-0449 - the video manager refused a step of an upload. `reason` is a short
 * fixed word the page turns into a sentence in the reader's language. `extra`
 * carries facts the page needs, such as the byte the box waits for.
 */
class VideoUploadRefused extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly int $status = 422,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }
}
