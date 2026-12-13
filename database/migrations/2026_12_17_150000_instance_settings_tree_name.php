<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * W-0500 - the name of this box in the community tree, for example "rivers.mecklenburg.nc.usa.earth".
 * The name is read from the right. It is empty until the node operator sets it.
 * The signed "where to reach me" document publishes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('instance_settings') && ! Schema::hasColumn('instance_settings', 'tree_name')) {
            Schema::table('instance_settings', function ($t) {
                $t->string('tree_name', 255)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('instance_settings') && Schema::hasColumn('instance_settings', 'tree_name')) {
            Schema::table('instance_settings', function ($t) {
                $t->dropColumn('tree_name');
            });
        }
    }
};
