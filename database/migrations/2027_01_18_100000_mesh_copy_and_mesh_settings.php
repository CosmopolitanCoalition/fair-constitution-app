<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operator rulings of 2026-12-19, night (rubric mesh-leave-during-election and
 * mesh-handback-unreachable; work rows W-0996, W-0997, W-0998).
 *
 * THE COPY OF COMMUNITY RECORDS (W-0996)
 *   mesh_copy_journal   one line per changed row of a copied table: the table, the row id and
 *                       whether the row was written or deleted. Written by the capture triggers
 *                       (MeshCopyCapture). The triggers exist only while this box has a node to
 *                       copy to, so a box with no such node pays nothing.
 *   mesh_copy_held      the changed rows of the two ballot tables. It has no sequence and no
 *                       exact time, only the hour, so it does not pair a voter with a ballot.
 *   mesh_copy_peers     per receiving node: how far the first copy and the journal were sent.
 *   mesh_copy_rows      on the receiving node: the newest copy of each row of another node,
 *                       sealed to this node where the row is private.
 *   mesh_copy_sources   on the receiving node: per sending node, how far its copy reaches.
 *
 * THE MESH SETTINGS (W-0998)
 *   mesh_settings, mesh_setting_proposals, mesh_setting_answers: a value the node operators of a
 *   mesh agree on. The first one is the wait for a node that does not answer, in days.
 *   constitutional_settings.mesh_unreachable_wait_days: the value a seated legislature sets for
 *   its own place. Empty by design, so the mesh value applies until a legislature sets one.
 *
 * THE RESYNC (W-0998)
 *   mesh_resyncs: one row per resync with a node, with its result in words.
 *
 * This file makes tables and one empty column. It does no work on existing rows. The first copy
 * of existing rows is the queued job (MeshCopyPushJob), in committed chunks.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mesh_copy_journal')) {
            Schema::create('mesh_copy_journal', function (Blueprint $t) {
                $t->bigIncrements('seq');
                $t->string('table_name', 64);
                $t->string('row_pk', 64);
                $t->char('op', 1); // U written | D deleted
                $t->timestampTz('created_at')->nullable();
            });
        }
        if (! Schema::hasTable('mesh_copy_held')) {
            Schema::create('mesh_copy_held', function (Blueprint $t) {
                $t->timestampTz('bucket'); // the hour of the write, nothing finer
                $t->string('table_name', 64);
                $t->string('row_pk', 64);
                $t->primary(['bucket', 'table_name', 'row_pk']);
            });
        }
        if (! Schema::hasTable('mesh_copy_peers')) {
            Schema::create('mesh_copy_peers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('peer_server_id')->unique();
                $t->boolean('active')->default(true);
                $t->unsignedBigInteger('journal_seq')->default(0); // the journal is sent through this line
                $t->string('baseline_table', 64)->nullable(); // the first copy: the table it is in
                $t->string('baseline_pk', 64)->nullable(); // and the last row id sent of that table
                $t->timestampTz('baseline_done_at')->nullable();
                $t->timestampTz('held_bucket')->nullable(); // the ballot rows: the last closed hour sent
                $t->string('held_table', 64)->nullable();
                $t->string('held_pk', 64)->nullable();
                $t->unsignedBigInteger('rows_sent')->default(0);
                $t->timestampTz('last_sent_at')->nullable();
                $t->string('last_error', 500)->nullable();
                $t->timestampTz('last_error_at')->nullable();
                $t->timestampsTz();
            });
        }
        if (! Schema::hasTable('mesh_copy_rows')) {
            Schema::create('mesh_copy_rows', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->uuid('source_server_id');
                $t->string('table_name', 64);
                $t->string('row_pk', 64);
                $t->char('op', 1);
                $t->boolean('sealed')->default(true);
                $t->longText('payload')->nullable();
                $t->timestampTz('row_time')->nullable(); // the row's own time of change on the sending node
                $t->timestampTz('received_at');
                $t->timestampTz('applied_at')->nullable(); // set when this node opened the row into its own tables
                $t->string('error', 300)->nullable();
                $t->unique(['source_server_id', 'table_name', 'row_pk']);
                $t->index(['source_server_id', 'applied_at', 'table_name', 'id'], 'mesh_copy_rows_open_idx');
            });
        }
        if (! Schema::hasTable('mesh_copy_sources')) {
            Schema::create('mesh_copy_sources', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('source_server_id')->unique();
                $t->unsignedBigInteger('through_seq')->default(0);
                $t->boolean('baseline_done')->default(false);
                $t->unsignedBigInteger('rows_received')->default(0);
                $t->timestampTz('last_received_at')->nullable();
                $t->timestampTz('opened_at')->nullable();
                $t->uuid('opened_by_user_id')->nullable();
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('mesh_settings')) {
            Schema::create('mesh_settings', function (Blueprint $t) {
                $t->string('key', 64)->primary();
                $t->string('value', 64);
                $t->string('source', 12)->default('desk'); // desk | agreed
                $t->uuid('agreed_wire_id')->nullable();
                $t->timestampsTz();
            });
        }
        if (! Schema::hasTable('mesh_setting_proposals')) {
            Schema::create('mesh_setting_proposals', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('wire_id')->unique(); // the same value on every node
                $t->string('key', 64);
                $t->string('value', 64);
                $t->uuid('proposer_server_id')->nullable(); // empty: this node proposed it
                $t->string('proposer_name', 160)->nullable();
                $t->text('nodes'); // the node ids that decide, JSON, the proposer included
                $t->string('status', 12)->default('open'); // open | agreed | refused
                $t->uuid('proposed_by_user_id')->nullable();
                $t->timestampTz('decided_at')->nullable();
                $t->timestampsTz();
                $t->index(['status', 'created_at']);
            });
        }
        if (! Schema::hasTable('mesh_setting_answers')) {
            Schema::create('mesh_setting_answers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('wire_id');
                $t->uuid('server_id'); // the node that answers
                $t->string('answer', 4)->nullable(); // yes | no
                $t->text('signature')->nullable(); // that node's signature over the answer
                $t->string('owed', 10)->nullable(); // propose | answer | result: a message this node still owes
                $t->uuid('owed_to_server_id')->nullable();
                $t->unsignedInteger('attempts')->default(0);
                $t->timestampsTz();
                $t->unique(['wire_id', 'server_id']);
                $t->index('owed');
            });
        }

        if (! Schema::hasTable('mesh_resyncs')) {
            Schema::create('mesh_resyncs', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('peer_server_id');
                $t->string('peer_name', 160)->nullable();
                $t->uuid('started_by_user_id')->nullable();
                $t->string('status', 12); // working | in_step | refused | unreachable
                $t->boolean('authenticated')->default(false);
                $t->unsignedBigInteger('rows_behind')->default(0);
                $t->unsignedBigInteger('rows_sent')->default(0);
                $t->unsignedInteger('messages_sent')->default(0);
                $t->string('sentence', 500)->nullable();
                $t->timestampTz('ended_at')->nullable();
                $t->timestampsTz();
                $t->index(['peer_server_id', 'created_at']);
            });
        }

        if (Schema::hasTable('constitutional_settings') && ! Schema::hasColumn('constitutional_settings', 'mesh_unreachable_wait_days')) {
            Schema::table('constitutional_settings', function (Blueprint $t) {
                $t->smallInteger('mesh_unreachable_wait_days')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['mesh_resyncs', 'mesh_setting_answers', 'mesh_setting_proposals', 'mesh_settings', 'mesh_copy_sources', 'mesh_copy_rows',
            'mesh_copy_peers', 'mesh_copy_held', 'mesh_copy_journal'] as $table) {
            Schema::dropIfExists($table);
        }
        if (Schema::hasTable('constitutional_settings') && Schema::hasColumn('constitutional_settings', 'mesh_unreachable_wait_days')) {
            Schema::table('constitutional_settings', function (Blueprint $t) {
                $t->dropColumn('mesh_unreachable_wait_days');
            });
        }
    }
};
