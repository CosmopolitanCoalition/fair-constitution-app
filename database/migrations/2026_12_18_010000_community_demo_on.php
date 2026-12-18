<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * W-0828: the switch of the display-only community demo (App\Support\DemoDisplayMode).
 * Off by default. The demo writes no other row, so off leaves nothing behind.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('instance_settings') || Schema::hasColumn('instance_settings', 'community_demo_on')) {
            return;
        }
        Schema::table('instance_settings', function (Blueprint $t) {
            $t->boolean('community_demo_on')->default(false);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('instance_settings') && Schema::hasColumn('instance_settings', 'community_demo_on')) {
            Schema::table('instance_settings', function (Blueprint $t) {
                $t->dropColumn('community_demo_on');
            });
        }
    }
};
