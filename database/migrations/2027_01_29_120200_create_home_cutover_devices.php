<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0667: the cut-over list of a household. Each device of the home is moved from the old system
 * only after it was seen working on this box.
 *
 * home_cutover_devices   one device of the home: its name, the old system that runs it today, the
 *                        day it was seen working on this box (and how: a real answer of the device,
 *                        a command that worked, or the owner's own mark) and the day it was moved.
 *
 * The move day is never before the seen day: the service refuses it, and the list says so.
 * One new table: no work on an existing row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('home_cutover_devices')) {
            Schema::create('home_cutover_devices', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('household_id');
                $t->string('name', 80);
                $t->string('old_system', 80)->nullable();
                // The connected device of a member that reaches it on this box (user_integrations.provider), when there is one.
                $t->uuid('connection_owner_id')->nullable();
                $t->string('connection', 24)->nullable();
                $t->date('seen_on')->nullable();
                $t->string('seen_how', 8)->nullable(); // answer | command | owner
                $t->date('moved_on')->nullable();
                $t->uuid('created_by');
                $t->timestampsTz();
                $t->unique(['household_id', 'name']);
                $t->index(['connection_owner_id', 'connection']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('home_cutover_devices');
    }
};
