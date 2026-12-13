<?php

namespace App\Services\Matrix;

use Illuminate\Http\Client\ConnectionException;

/**
 * Thrown by a timeline read while reads are paused after a slow homeserver answer.
 * No outside call was made. The pause itself was logged once, so this exception writes no log line.
 */
class MatrixReadPaused extends ConnectionException
{
    /** Keeps `report($e)` in a caller from writing one log line per paused read. */
    public function report(): void
    {
    }
}
