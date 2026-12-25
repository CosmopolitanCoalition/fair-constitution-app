<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1113, lane 4 - an assistant in a private room.
 *
 * room_assistants            one seat of one assistant in one room, with its own chat identity. user_id is the
 *                            person who added it, whose model answers. terms is what the room was told: who runs
 *                            the model and under which arrangement. A removed seat stays, so its old messages keep
 *                            their mark.
 * room_assistant_agreements  the answer of one member to those terms.
 * room_assistant_turns       one request to a seat: who asked, the day and how it ended. No words of the room.
 * room_assistant_rules       who has to agree before an assistant of the room answers: its admins, or every member.
 *
 * New tables only. No row that exists is read or changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('room_assistants')) {
            Schema::create('room_assistants', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('space_id')->index();
                $t->uuid('assistant_id')->index();
                $t->uuid('user_id')->nullable()->index();
                $t->string('name', 60);
                $t->string('matrix_user_id', 255)->unique();
                $t->string('model', 48); // local | own | subkey:<id> | node
                $t->text('terms');
                $t->string('terms_hash', 64);
                $t->unsignedSmallInteger('daily_limit')->default(30);
                $t->timestampTz('confirmed_at')->nullable();
                $t->timestampTz('removed_at')->nullable();
                $t->uuid('removed_by')->nullable();
                $t->timestampsTz();
            });
        }
        if (! Schema::hasTable('room_assistant_agreements')) {
            Schema::create('room_assistant_agreements', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->uuid('room_assistant_id')->index();
                $t->string('terms_hash', 64);
                $t->boolean('agreed');
                $t->timestampsTz();
                $t->unique(['user_id', 'room_assistant_id']);
            });
        }
        if (! Schema::hasTable('room_assistant_turns')) {
            Schema::create('room_assistant_turns', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('room_assistant_id');
                $t->string('event_id', 255);
                $t->uuid('user_id')->index();
                $t->date('day');
                $t->string('status', 16); // queued | running | answered | limit | refused | failed
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
                $t->unique(['room_assistant_id', 'event_id']);
                $t->index(['room_assistant_id', 'day']);
            });
        }
        if (! Schema::hasTable('room_assistant_rules')) {
            Schema::create('room_assistant_rules', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('space_id')->unique();
                $t->string('consent', 12)->default('admins'); // admins | everyone
                $t->uuid('changed_by')->nullable();
                $t->timestampsTz();
            });
        }
    }

    public function down(): void
    {
        foreach (['room_assistant_rules', 'room_assistant_turns', 'room_assistant_agreements', 'room_assistants'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
