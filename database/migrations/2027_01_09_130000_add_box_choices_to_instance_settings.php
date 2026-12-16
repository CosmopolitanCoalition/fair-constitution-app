<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow wave V2, lane connect (W-0781): two box choices the owner makes in the setup flow.
 *
 * instance_settings.registration_mode: who may make an account on this box (open, invite or
 * closed). Empty means the box has not chosen: App\Support\RegistrationGate then reads the
 * settings file (config cga.registration). The stored value comes first.
 *
 * instance_settings.box_choices: a small JSON object of further box choices made in stages 5 to 7:
 * the home file share network (folders), and per household whether a shared screen takes screen
 * guests (screen_guests). App\Support\BoxChoices is the one reader and writer.
 *
 * Both columns are added to the one settings row table. No row is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('instance_settings')) {
            return;
        }
        if (! Schema::hasColumn('instance_settings', 'registration_mode')) {
            Schema::table('instance_settings', function (Blueprint $t) {
                $t->string('registration_mode', 16)->nullable();
            });
        }
        if (! Schema::hasColumn('instance_settings', 'box_choices')) {
            Schema::table('instance_settings', function (Blueprint $t) {
                $t->json('box_choices')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('instance_settings')) {
            return;
        }
        foreach (['registration_mode', 'box_choices'] as $column) {
            if (Schema::hasColumn('instance_settings', $column)) {
                Schema::table('instance_settings', function (Blueprint $t) use ($column) {
                    $t->dropColumn($column);
                });
            }
        }
    }
};
