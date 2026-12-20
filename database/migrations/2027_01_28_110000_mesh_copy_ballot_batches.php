<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operator ruling of 2026-12-20 (rubric mesh-ballot-copy-hour; work row W-1092).
 *
 * A ballot copy goes to the other boxes at once, sealed under the key of its batch. The key of a
 * batch goes out when the batch holds the set number of ballots, or one hour after its first
 * ballot. The fact that a person voted goes at once, apart from the ballot.
 *
 * ON THE BOX THAT HOLDS THE ELECTION
 *   mesh_copy_held.batch_id   the batch of a ballot row. No time and no sequence is added.
 *   mesh_copy_batches_out     one line per batch: its key (wrapped under the application key of
 *                             this box), how many ballots it holds, and when the key went out.
 *   mesh_copy_held_out        per receiving box: the rows and the keys that still wait for it.
 *                             It has no time and no sequence.
 *
 * ON THE BOX THAT KEEPS THE COPY
 *   mesh_copy_sealed          the ballot copies of a batch with no key yet. It has no time and no
 *                             sequence, so it does not pair a ballot with the arrival of a voter.
 *   mesh_copy_batches         one line per batch of a sending box: the key when it has arrived.
 *   mesh_copy_rows.batch_id   the batch of a kept row (the record that a person voted).
 *
 * This file makes tables and two empty columns. It does no work on existing rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mesh_copy_held') && ! Schema::hasColumn('mesh_copy_held', 'batch_id')) {
            Schema::table('mesh_copy_held', function (Blueprint $t) {
                $t->uuid('batch_id')->nullable();
            });
        }
        if (Schema::hasTable('mesh_copy_rows') && ! Schema::hasColumn('mesh_copy_rows', 'batch_id')) {
            Schema::table('mesh_copy_rows', function (Blueprint $t) {
                $t->uuid('batch_id')->nullable();
            });
        }
        if (! Schema::hasTable('mesh_copy_batches_out')) {
            Schema::create('mesh_copy_batches_out', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->text('key_wrapped')->nullable(); // removed when every receiving box has the key
                $t->unsignedInteger('ballots')->default(0);
                $t->timestampTz('opened_at');
                $t->timestampTz('released_at')->nullable();
                $t->index('released_at');
            });
        }
        if (! Schema::hasTable('mesh_copy_held_out')) {
            Schema::create('mesh_copy_held_out', function (Blueprint $t) {
                $t->uuid('peer_server_id');
                $t->string('table_name', 64); // a ballot table, or _key for the key of the batch
                $t->string('row_pk', 64);
                $t->uuid('batch_id');
                $t->primary(['peer_server_id', 'table_name', 'row_pk']);
                $t->index(['batch_id', 'peer_server_id']);
            });
        }
        if (! Schema::hasTable('mesh_copy_sealed')) {
            Schema::create('mesh_copy_sealed', function (Blueprint $t) {
                $t->uuid('source_server_id');
                $t->string('table_name', 64);
                $t->string('row_pk', 64);
                $t->uuid('batch_id');
                $t->longText('payload');
                $t->primary(['source_server_id', 'table_name', 'row_pk']);
                $t->index(['source_server_id', 'batch_id']);
            });
        }
        if (! Schema::hasTable('mesh_copy_batches')) {
            Schema::create('mesh_copy_batches', function (Blueprint $t) {
                $t->uuid('source_server_id');
                $t->uuid('batch_id');
                $t->text('key_sealed')->nullable(); // sealed to this box
                $t->timestampTz('first_hour'); // the hour of the first row, nothing finer
                $t->timestampTz('opened_at')->nullable(); // when the key arrived
                $t->primary(['source_server_id', 'batch_id']);
                $t->index(['source_server_id', 'opened_at']);
            });
        }
    }

    public function down(): void
    {
        foreach (['mesh_copy_batches', 'mesh_copy_sealed', 'mesh_copy_held_out', 'mesh_copy_batches_out'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['mesh_copy_held', 'mesh_copy_rows'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'batch_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropColumn('batch_id');
                });
            }
        }
    }
};
