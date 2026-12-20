<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-1082: the intake of a handover runs in bounded, committed parts.
 *
 *   1. handover_intake_undo: one row for each row a handover wrote into this node's own tables
 *      before the place was taken. A refused key or a later fault reads these rows, newest
 *      first, and puts this node's tables back (App\Services\Federation\Copy\MeshCopyRestore).
 *      The rows of a handover are deleted when the place is taken or when the undo ended.
 *   2. authority_handovers.intake_started_at, intake_opened, intake_left: when the receiving
 *      node started to open the records, and the progress the handover page shows.
 *
 * COST ON A LARGE BOX: one new, empty table and three nullable columns with no default.
 * PostgreSQL changes the catalogue only. No existing row is read or written. Each step may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('handover_intake_undo')) {
            Schema::create('handover_intake_undo', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->uuid('handover_id');
                $t->unsignedBigInteger('store_row_id')->nullable(); // the row of mesh_copy_rows that was opened
                $t->string('table_name', 64);
                $t->string('row_pk', 64);
                $t->char('op', 1); // I this node got a new row | U a row was changed | D a row was deleted
                $t->longText('before')->nullable(); // U: the earlier values of the changed columns | D: the deleted row
                $t->timestampTz('created_at')->nullable();
                $t->index(['handover_id', 'id'], 'handover_intake_undo_walk_idx');
            });
        }
        if (Schema::hasTable('authority_handovers') && ! Schema::hasColumn('authority_handovers', 'intake_started_at')) {
            Schema::table('authority_handovers', function (Blueprint $t) {
                $t->timestampTz('intake_started_at')->nullable();
                $t->unsignedBigInteger('intake_opened')->nullable();
                $t->unsignedBigInteger('intake_left')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('handover_intake_undo');
        if (Schema::hasTable('authority_handovers') && Schema::hasColumn('authority_handovers', 'intake_started_at')) {
            Schema::table('authority_handovers', function (Blueprint $t) {
                $t->dropColumn(['intake_started_at', 'intake_opened', 'intake_left']);
            });
        }
    }
};
