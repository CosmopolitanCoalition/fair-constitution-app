<?php

namespace App\Console\Commands;

use App\Services\Education\EducationCatalogService;
use App\Services\Education\SeatedMemberTrainingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * learn:seed (W-0788): put the Learn tracks on a box that has none. Safe to run again.
 *
 * A box with Learn tracks is left as it is: the command writes nothing. A box with no tracks gets
 * the content catalog of config/cga/education.php, through EducationCatalogService::publish (the
 * same writer as education:seed and the S8.1 save).
 *
 * Seeding live tracks arms the training gate. A box with no seated role holder (a fresh box) has
 * nobody to redirect, so the seed is safe there. On a box with seated role holders the command
 * also trains them, as education:seed does, so nobody meets a wall of redirects. --fresh-only
 * skips that box instead and writes nothing: the install migration
 * (2027_01_10_100000_seed_learn_tracks) uses it, so an update never arms a played world.
 */
class LearnSeedCommand extends Command
{
    /** The tables whose rows hold a seat or a role that the training gate reads. */
    public const HOLDER_TABLES = ['legislature_members', 'election_board_members', 'executive_members', 'board_seats', 'judicial_seats', 'advocates'];

    protected $signature = 'learn:seed {--fresh-only : Seed only a box with no seated role holder}';

    protected $description = 'Seed the Learn tracks on a box that has none. Safe to run again.';

    public function handle(EducationCatalogService $catalog, SeatedMemberTrainingService $pretrain): int
    {
        if (! Schema::hasTable('education_tracks')) {
            $this->line('The Learn tables are not on this box yet. Nothing was seeded.');

            return self::SUCCESS;
        }
        if (self::trackCount() > 0) {
            $this->line('This box has Learn tracks. Nothing was seeded.');

            return self::SUCCESS;
        }
        if (config('cga.education.content', []) === []) {
            $this->error('The content catalog is empty. Nothing was seeded.');

            return self::FAILURE;
        }
        $holders = self::hasSeatedHolders();
        if ($holders && $this->option('fresh-only')) {
            $this->line('This box has seated role holders. Run learn:seed without --fresh-only, or education:seed, to seed and train them.');

            return self::SUCCESS;
        }

        $counts = $catalog->publish();
        $this->info("Seeded {$counts['tracks']} Learn tracks, {$counts['modules']} modules and {$counts['questions']} questions.");

        if ($holders) {
            $tally = $pretrain->armSeatedMembers(fn (string $line) => $this->line($line));
            $this->info(sprintf('Trained %d of %d seated role holders. %d were trained already. %d failed.',
                $tally['filed'], $tally['holders'], $tally['already'], $tally['failed']));
        }

        return self::SUCCESS;
    }

    /** The live Learn tracks of this box. */
    public static function trackCount(): int
    {
        return (int) DB::table('education_tracks')->whereNull('deleted_at')->count();
    }

    /** True when any table of HOLDER_TABLES has a row. One indexed probe per table. */
    public static function hasSeatedHolders(): bool
    {
        foreach (self::HOLDER_TABLES as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                return true;
            }
        }

        return false;
    }
}
