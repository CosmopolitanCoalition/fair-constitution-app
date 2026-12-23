<?php

namespace App\Console\Commands;

use App\Domain\Ballots\BallotBox;
use Illuminate\Console\Command;

/**
 * W-0757: moves waiting ballots into the ballot table in groups (BallotBox::mix). It runs each
 * minute, apart from every request that casts a ballot, and prints numbers only. An open vote with no
 * ballot key gets one here (W-0762).
 */
class BallotsMixCommand extends Command
{
    protected $signature = 'ballots:mix';

    protected $description = 'Move waiting ballots into the ballot table in mixed groups';

    public function handle(BallotBox $box): int
    {
        $opened = $box->openVotes();
        $done = $box->mix();
        $this->line("Races and questions looked at: {$done['groups']}. Ballots mixed: {$done['mixed']}. Not possible now: {$done['stuck']}. Votes that got their ballot key: {$opened}.");

        return self::SUCCESS;
    }
}
