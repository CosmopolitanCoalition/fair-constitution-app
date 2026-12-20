<?php

namespace App\Console\Commands;

use App\Services\Legislature\NextDistrictMap;
use Illuminate\Console\Command;

/**
 * Work row W-0717: records that a census year was loaded for one legislature. The draft
 * map derived from it becomes the next map and takes effect when the term ends.
 */
class DistrictsCensusYearCommand extends Command
{
    protected $signature = 'districts:census-year {legislature : The id of the legislature} {year : The census year} {--map= : The id of the draft map derived from it}';

    protected $description = 'Record a loaded census year for a legislature and mark the derived draft as its next district map';

    public function handle(NextDistrictMap $next): int
    {
        $year = (int) $this->argument('year');

        if ($year < 1) {
            $this->error('The census year is not a year.');

            return self::FAILURE;
        }

        $pick = $next->censusLoaded((string) $this->argument('legislature'), $year, $this->option('map') ?: null);

        if ($pick === null) {
            $this->info('The census year is recorded. No derived draft map exists yet, or the legislature has no active map.');

            return self::SUCCESS;
        }

        $this->info(sprintf('Next map: %s (%s). It takes effect when the term ends.', (string) $pick->map_id, (string) $pick->source));

        return self::SUCCESS;
    }
}
