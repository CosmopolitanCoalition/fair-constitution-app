<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane pair-surfaces (W-0510, W-0532). A paired device gets an owner, a room and a level.
 *
 * owner_type  person, household or organization. A device paired before this update is a person's.
 * owner_id    the id of that person, household or organization. Null means the person who paired it.
 * room        a plain room name, for example "Kitchen". Null when no room is set.
 * level       S1 speak only, S2 speak and show what the owner shares, S3 everything after a
 *             person signs in. A device paired before this update keeps what it did: S3.
 *
 * The index on api_key_id serves the level check that runs on every call of a device key.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('device_pairings')) {
            return;
        }
        $add = array_values(array_filter(['owner_type', 'owner_id', 'room', 'level'], fn ($c) => ! Schema::hasColumn('device_pairings', $c)));
        if ($add !== []) {
            Schema::table('device_pairings', function (Blueprint $t) use ($add) {
                if (in_array('owner_type', $add, true)) {
                    $t->string('owner_type', 16)->default('person');
                }
                if (in_array('owner_id', $add, true)) {
                    $t->uuid('owner_id')->nullable();
                }
                if (in_array('room', $add, true)) {
                    $t->string('room', 60)->nullable();
                }
                if (in_array('level', $add, true)) {
                    $t->string('level', 2)->default('S3');
                }
            });
        }
        if (in_array('owner_id', $add, true)) {
            Schema::table('device_pairings', function (Blueprint $t) {
                $t->index(['owner_type', 'owner_id'], 'device_pairings_owner_index');
                $t->index('api_key_id', 'device_pairings_api_key_index');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('device_pairings')) {
            return;
        }
        if (Schema::hasColumn('device_pairings', 'owner_id')) {
            Schema::table('device_pairings', function (Blueprint $t) {
                $t->dropIndex('device_pairings_owner_index');
                $t->dropIndex('device_pairings_api_key_index');
            });
        }
        foreach (['owner_type', 'owner_id', 'room', 'level'] as $c) {
            if (Schema::hasColumn('device_pairings', $c)) {
                Schema::table('device_pairings', fn (Blueprint $t) => $t->dropColumn($c));
            }
        }
    }
};
