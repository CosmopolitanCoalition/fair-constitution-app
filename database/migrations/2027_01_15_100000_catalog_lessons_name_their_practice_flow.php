<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Operator ruling 2026-12-19 (rubric flow-practice-training): the training of a role is the guided
 * tutorial of its tools followed by its check questions. Each lesson of the content catalog
 * (config/cga/education.php, key `practice`) names the guided flow that is its tutorial.
 *
 * The Learn tracks are seeded before the column practice_flow exists, so a box that already holds
 * the tracks gets the names here. Bounded: one update for each lesson of the catalog (six today).
 * Rerunnable: it writes only a lesson that names no flow yet, so a name set on the box is kept.
 * A box with no tracks changes nothing; EducationCatalogService::publish writes the names later.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('education_modules') || ! Schema::hasTable('education_tracks')
            || ! Schema::hasColumn('education_modules', 'practice_flow')) {
            return;
        }
        foreach ((array) config('cga.education.content', []) as $trackKey => $track) {
            foreach ((array) ($track['modules'] ?? []) as $module) {
                if (! isset($module['practice'], $module['key'])) {
                    continue;
                }
                $trackId = DB::table('education_tracks')->where('key', $trackKey)->whereNull('deleted_at')->value('id');
                if ($trackId === null) {
                    continue;
                }
                DB::table('education_modules')->where('track_id', $trackId)->where('key', $module['key'])
                    ->whereNull('deleted_at')->whereNull('practice_flow')
                    ->update(['practice_flow' => (string) $module['practice']]);
            }
        }
    }

    public function down(): void
    {
        // The names stay: they are content, and the column has its own migration.
    }
};
