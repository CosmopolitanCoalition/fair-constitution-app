<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * W-0559 - the personal first run of a new node.
 * first_run: JSON record of the first-run answers (what the box is for, when the owner step and
 * the name step were done, when the first run ended). Null means the question was never answered.
 * first_run_owner_id: the user id of the node owner. It is written once, by the first account.
 * A box that already finished setup keeps both columns null and never sees the first run.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('instance_settings')) {
            return;
        }
        if (! Schema::hasColumn('instance_settings', 'first_run')) {
            Schema::table('instance_settings', function ($t) {
                $t->jsonb('first_run')->nullable();
            });
        }
        if (! Schema::hasColumn('instance_settings', 'first_run_owner_id')) {
            Schema::table('instance_settings', function ($t) {
                $t->uuid('first_run_owner_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('instance_settings')) {
            return;
        }
        foreach (['first_run', 'first_run_owner_id'] as $column) {
            if (Schema::hasColumn('instance_settings', $column)) {
                Schema::table('instance_settings', function ($t) use ($column) {
                    $t->dropColumn($column);
                });
            }
        }
    }
};
