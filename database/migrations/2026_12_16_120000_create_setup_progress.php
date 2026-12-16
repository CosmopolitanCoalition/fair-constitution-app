<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow wave V1 (W-0774, design steps R9 and S1.4): the progress of the setup flow.
 *
 * setup_progress holds one row per box for a box step (scope 'box', subject 'box') and one row per
 * person for a person step (scope 'person', subject the user id). state is done, skipped, parked or
 * running. summary is a short answer summary with no secret. The probe of a step reads real state
 * and wins over the stored row (App\Services\Setup\SetupProgress).
 *
 * instance_settings.community_setup_completed_at is the second completion stamp: the personal part
 * sets setup_completed_at, the community part (the old wizard, Step 6) sets this one as well. A box
 * that finished the old wizard before this day gets the stamp from setup_completed_at. This file
 * reads only setup_completed_at and setup_mode: the columns first_run and node_kind come from later
 * migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('setup_progress')) {
            Schema::create('setup_progress', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('scope', 16); // box | person
                $t->string('subject', 36); // 'box', or the user id
                $t->string('step_id', 16);
                $t->string('state', 16); // done | skipped | parked | running
                $t->string('summary', 255)->nullable();
                $t->integer('run_count')->default(0);
                $t->timestampTz('done_at')->nullable();
                $t->uuid('done_by')->nullable();
                $t->timestampsTz();
                $t->unique(['scope', 'subject', 'step_id'], 'setup_progress_scope_subject_step_unique');
            });
        }

        if (Schema::hasTable('instance_settings') && ! Schema::hasColumn('instance_settings', 'community_setup_completed_at')) {
            Schema::table('instance_settings', function (Blueprint $t) {
                $t->timestampTz('community_setup_completed_at')->nullable();
            });
        }

        // The one settings row: a bounded update. A box on the personal path has not done the
        // community part, so it keeps the stamp empty.
        if (Schema::hasTable('instance_settings') && Schema::hasColumn('instance_settings', 'setup_completed_at')) {
            $query = DB::table('instance_settings')
                ->whereNotNull('setup_completed_at')
                ->whereNull('community_setup_completed_at');
            if (Schema::hasColumn('instance_settings', 'setup_mode')) {
                $query->where(fn ($q) => $q->whereNull('setup_mode')->orWhere('setup_mode', '!=', 'personal'));
            }
            $query->update(['community_setup_completed_at' => DB::raw('setup_completed_at')]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('setup_progress');
        if (Schema::hasTable('instance_settings') && Schema::hasColumn('instance_settings', 'community_setup_completed_at')) {
            Schema::table('instance_settings', function (Blueprint $t) {
                $t->dropColumn('community_setup_completed_at');
            });
        }
    }
};
