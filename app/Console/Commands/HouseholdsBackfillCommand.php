<?php

namespace App\Console\Commands;

use App\Services\Household\Households;
use App\Support\RealPeople;
use Illuminate\Console\Command;

/** Gives every real person a household of their own. Safe to run again: a person who has one is passed over. */
class HouseholdsBackfillCommand extends Command
{
    protected $signature = 'households:backfill {--chunk=200 : People per batch}';

    protected $description = 'Make a household of one for each real person who has none';

    public function handle(Households $households): int
    {
        $started = microtime(true);
        $total = RealPeople::query()->count();
        $seen = 0;
        RealPeople::chunks(max(1, (int) $this->option('chunk')), function ($people) use ($households, &$seen, $total, $started) {
            foreach ($people as $p) {
                $households->home((string) $p->id);
            }
            $seen += $people->count();
            $this->line(sprintf('  %d of %d people  %.1fs', $seen, $total, microtime(true) - $started));
        });
        $this->info("Done: $seen people have a household.");

        return self::SUCCESS;
    }
}
