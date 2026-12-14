<?php

namespace App\Jobs;

use App\Services\ProfileCard\LinkProofs;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Lane profile-card (W-0679): reads the outside page of one profile link and records whether it
 * proves the link. It runs on the queue, so the owner's page answers at once. It is tried once:
 * a failed read counts as one failed check.
 */
class CheckProfileLinkProof implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public string $linkId) {}

    public function handle(LinkProofs $proofs): void
    {
        $proofs->check($this->linkId);
    }
}
