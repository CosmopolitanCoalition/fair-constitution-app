<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0504 - the rules of a room of messages (operator ruling 2026-12-20).
 *
 * room_rules        one row for one room: who reads the earlier messages ("all" is every member,
 *                   "joined" is each member from the time that member joined), and how the room
 *                   names its admins ("everyone", "one" person, or a "few" people). A room with no
 *                   row keeps its first rule: the person who made the room is the one admin.
 * room_rule_admins  the people who are admins when the room names one person or a few.
 * dm_members.joined_seq  the number of the last message of the conversation at the time the
 *                   person joined. Null on a row made before this file: the join time is used.
 *
 * No row of an existing table is read or written here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('room_rules')) {
            Schema::create('room_rules', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('room_kind', 16); // private_room | conversation
                $t->uuid('room_id');
                $t->string('history', 8)->nullable(); // all | joined; null keeps the first rule of the room
                $t->string('admins', 8)->default('one'); // everyone | one | few
                $t->uuid('changed_by')->nullable();
                $t->timestampsTz();
                $t->unique(['room_kind', 'room_id']);
            });
        }

        if (! Schema::hasTable('room_rule_admins')) {
            Schema::create('room_rule_admins', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('room_kind', 16);
                $t->uuid('room_id');
                $t->uuid('user_id');
                $t->timestampTz('created_at')->nullable();
                $t->unique(['room_kind', 'room_id', 'user_id']);
            });
        }

        if (Schema::hasTable('dm_members') && ! Schema::hasColumn('dm_members', 'joined_seq')) {
            Schema::table('dm_members', function (Blueprint $t) {
                $t->unsignedBigInteger('joined_seq')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('dm_members') && Schema::hasColumn('dm_members', 'joined_seq')) {
            Schema::table('dm_members', fn (Blueprint $t) => $t->dropColumn('joined_seq'));
        }
        Schema::dropIfExists('room_rule_admins');
        Schema::dropIfExists('room_rules');
    }
};
