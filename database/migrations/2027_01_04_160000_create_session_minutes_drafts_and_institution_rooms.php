<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane minutes-rooms (W-0692, W-0696).
 *
 * session_minutes_drafts holds the draft minutes of one legislature session, built from the
 * record by BuildSessionMinutesDraft. It is a working copy. The published minutes are rebuilt
 * from the record at publish time, so a change to this row never changes a recorded count.
 *
 * institution_rooms holds the standing rooms an institution adds itself, in its own order.
 * The rooms the formula gives each institution are not stored here, so they are never
 * duplicated. Making a room never creates a court or a committee.
 *
 * Both tables are new and small. No large table is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('session_minutes_drafts')) {
            Schema::create('session_minutes_drafts', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('session_id')->unique();
                $t->uuid('legislature_id')->index();
                $t->json('draft');
                $t->text('text');
                $t->uuid('published_record_id')->nullable();
                $t->timestampTz('built_at');
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('institution_rooms')) {
            Schema::create('institution_rooms', function (Blueprint $t) {
                $t->uuid('id')->primary();
                // 'legislature' or 'judiciary'.
                $t->string('institution_type', 16);
                $t->uuid('institution_id');
                $t->string('name', 120);
                // One of the room directory sections: chambers, committees, courts, boards.
                $t->string('category', 16);
                $t->integer('position')->default(0);
                // 'active' or 'retired'. A retired room keeps its row for the record.
                $t->string('status', 12)->default('active');
                // What is using the room now. A room in use cannot be retired.
                $t->string('in_use_by', 120)->nullable();
                $t->uuid('created_by_user_id')->nullable();
                $t->timestampTz('retired_at')->nullable();
                $t->timestampsTz();
                $t->index(['institution_type', 'institution_id', 'status', 'position'], 'institution_rooms_order_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('institution_rooms');
        Schema::dropIfExists('session_minutes_drafts');
    }
};
