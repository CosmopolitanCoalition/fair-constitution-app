<?php

namespace App\Console\Commands;

use App\Services\Ads\AdCampaigns;
use Illuminate\Console\Command;

/**
 * W-1114. ads:work does the next step of the paid ads that are due, stops first, for a bounded time. The
 * scheduler runs it each minute while one is due.
 */
class AdsWorkCommand extends Command
{
    protected $signature = 'ads:work';

    protected $description = 'Do the next step of the paid ads that are due: stop, make, start, and read the results.';

    public function handle(AdCampaigns $ads): int
    {
        $this->info('Steps: '.$ads->due(max(1, (int) config('outside_ads.run_seconds', 50))));

        return self::SUCCESS;
    }
}
