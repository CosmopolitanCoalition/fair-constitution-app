<?php

namespace App\Jobs;

use App\Services\Signing\SignatureRequests;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Row W-1115: asks the signing program how one request stands. The webhook, a cancel and a changed text start it.
 * It runs one time: the clock (signing:check) looks at every request that is due, so nothing is lost.
 */
class CheckSignatureRequest implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 85;

    public function __construct(public readonly string $requestId) {}

    public function handle(SignatureRequests $requests): void
    {
        $requests->check($this->requestId);
    }
}
