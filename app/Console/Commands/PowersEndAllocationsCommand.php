<?php

namespace App\Console\Commands;

use App\Services\Powers\MilitaryAllocations;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * powers:end-allocations - ends every military resource allocation whose last day has passed,
 * and lapses the appropriation of each (Art. V §5, powers-age lane W-0715). The scheduler runs
 * it every minute. With nothing due it is one small indexed query.
 */
class PowersEndAllocationsCommand extends Command
{
    protected $signature = 'powers:end-allocations';

    protected $description = 'End military resource allocations whose last day has passed';

    public function handle(MilitaryAllocations $allocations): int
    {
        if (! Schema::hasTable('military_allocations')) {
            $this->info('No allocations table on this node.');

            return self::SUCCESS;
        }
        $started = microtime(true);
        $result = $allocations->endDue(null, function (int $ended, int $lapsed) use ($started) {
            $this->line(sprintf('Ended %d, lapsed %d, %.1f s', $ended, $lapsed, microtime(true) - $started));
        });
        $this->info("Ended {$result['ended']} allocations. Lapsed {$result['lapsed']} appropriations.");

        return self::SUCCESS;
    }
}
