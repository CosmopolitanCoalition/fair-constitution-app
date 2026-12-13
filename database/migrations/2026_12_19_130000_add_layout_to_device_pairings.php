<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The page layout of a paired screen (W-0549). "standard" is the usual display. "car" is the
 * layout with large buttons and a short set of pages. The device can ask for one when it asks
 * for a code. The person who approves the code has the last word.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('device_pairings') || Schema::hasColumn('device_pairings', 'layout')) {
            return;
        }
        Schema::table('device_pairings', function (Blueprint $t) {
            $t->string('layout', 16)->default('standard');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('device_pairings') && Schema::hasColumn('device_pairings', 'layout')) {
            Schema::table('device_pairings', function (Blueprint $t) {
                $t->dropColumn('layout');
            });
        }
    }
};
