<?php

namespace App\Console\Commands;

use App\Services\Powers\MinorMarks;
use Illuminate\Console\Command;

/**
 * household:age-marks - applies the minor mark to every household member with a birth date,
 * from the age of majority of the place they live in (powers-age lane W-0716). A person who has
 * a birthday comes of age on that day. The scheduler runs it once a day. It reads household rows
 * only, in chunks of 200, and prints progress after each chunk.
 */
class HouseholdAgeMarksCommand extends Command
{
    protected $signature = 'household:age-marks';

    protected $description = 'Mark household members as minors or adults from their birth date and the age of majority';

    public function handle(MinorMarks $marks): int
    {
        $started = microtime(true);
        $changed = $marks->refreshAll(function (int $seen, int $changed) use ($started) {
            $this->line(sprintf('Read %d, changed %d, %.1f s', $seen, $changed, microtime(true) - $started));
        });
        $this->info("Changed {$changed} members.");

        return self::SUCCESS;
    }
}
