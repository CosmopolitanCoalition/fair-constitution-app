<?php

namespace App\Services\Recordings;

use RuntimeException;

/** Work row W-1119, lane 3. A refused act of a recording: one plain sentence, an HTTP status, and what the browser needs to go on. */
class RecordingRefused extends RuntimeException
{
    /** @param array<string, mixed> $more */
    public function __construct(string $sentence, public readonly int $status = 422, public readonly array $more = [])
    {
        parent::__construct($sentence);
    }
}
