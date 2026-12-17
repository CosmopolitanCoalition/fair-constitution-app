<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Setup flow 20 (W-0785, step G11) and step G8: two box settings for guest calls.
 *
 *   instance_settings.guest_walk_in   true lets a person with no account and no link press
 *                                     'Join as a guest' on a public meeting page. Off by default:
 *                                     the owner decides.
 *   instance_settings.guest_call_cap  the most guests in one call, set lower by the owner. Empty
 *                                     means the cap derived from the host.
 *
 * Each column is guarded, so a second run and a fixture without the table do nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('instance_settings')) {
            return;
        }
        Schema::table('instance_settings', function (Blueprint $t) {
            if (! Schema::hasColumn('instance_settings', 'guest_walk_in')) {
                $t->boolean('guest_walk_in')->default(false);
            }
            if (! Schema::hasColumn('instance_settings', 'guest_call_cap')) {
                $t->integer('guest_call_cap')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('instance_settings')) {
            return;
        }
        Schema::table('instance_settings', function (Blueprint $t) {
            foreach (['guest_walk_in', 'guest_call_cap'] as $column) {
                if (Schema::hasColumn('instance_settings', $column)) {
                    $t->dropColumn($column);
                }
            }
        });
    }
};
