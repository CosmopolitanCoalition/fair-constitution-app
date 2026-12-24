<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1111 - code changes by several developers and agents on one node.
 *
 * One row per change request: who asked, which agent works on it, its branch, the words, the diff
 * as text with its hash, the checks, its place in the join queue and what became of it. A change
 * that a linked box offers is a row of the same table. Beside it: the agents of this node, the
 * parts of the code each open change request holds, the notes (progress, messages between agents,
 * reviews, steps), and the offers of a joined change to linked boxes.
 *
 * New tables only. No row of another table is read or written.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('code_work_settings')) {
            Schema::create('code_work_settings', function (Blueprint $t) {
                $t->string('id', 8)->primary();                 // always "node"
                $t->boolean('review_needed')->default(false);   // an approval needs a passed review first
                $t->boolean('take_offers')->default(false);     // changes that linked boxes offer are kept for the owner to read
                $t->uuid('changed_by')->nullable();
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('code_agents')) {
            Schema::create('code_agents', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('name', 40)->unique();               // lower case letters, digits and dashes: part of the branch name
                $t->string('label', 80);
                $t->uuid('user_id');                            // the developer who made it and whose sign-in it runs with
                $t->boolean('builds')->default(true);
                $t->boolean('reviews')->default(true);
                $t->boolean('enabled')->default(true);
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('code_changes')) {
            Schema::create('code_changes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('ref', 12)->unique();                // the short name people say and read
                $t->string('task_id', 64)->nullable();          // the id of a task, when the request belongs to one
                $t->uuid('user_id');                            // who asked, or who took the offer of a linked box
                $t->string('agent_name', 40);
                $t->string('branch', 120);
                $t->string('origin', 8)->default('here');       // here | linked
                $t->uuid('peer_server_id')->nullable();         // the linked box that offered it
                $t->string('peer_name', 160)->nullable();
                $t->uuid('wire_id')->nullable()->unique();      // the id of the offer on both boxes
                $t->string('answer_owed', 10)->nullable();      // the answer the linked box has not received yet: kept | declined | applied | refused
                // waiting|working|checking|ready|conflict|refused|failed|cancelled|rejected|queued|joining|joined|join_failed|rolling_back|rolled_back|offered|declined
                $t->string('status', 16)->default('waiting');
                $t->text('request');
                $t->string('summary', 300)->nullable();
                $t->text('words')->nullable();                  // what the agent wrote about its change
                $t->longText('diff')->nullable();
                $t->string('diff_hash', 64)->nullable();
                $t->text('files')->nullable();                  // JSON list of repository paths
                $t->text('tests')->nullable();                  // JSON list of test files
                $t->text('checks')->nullable();                 // JSON list of {name, ok, output}
                $t->text('problem')->nullable();                // why it stopped, in words for the page
                $t->string('base_commit', 64)->nullable();
                $t->boolean('contained')->nullable();           // did the agent run in a contained place
                $t->unsignedBigInteger('queue_no')->nullable(); // its place in the join queue
                $t->uuid('approved_by')->nullable();
                $t->timestampTz('approved_at')->nullable();
                $t->timestampTz('joined_at')->nullable();
                $t->timestampTz('rolled_back_at')->nullable();
                $t->string('rollback_command', 300)->nullable();
                $t->text('db_marker')->nullable();
                $t->text('result')->nullable();
                $t->timestampTz('started_at')->nullable();
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
                $t->index(['status', 'queue_no']);
                $t->index(['created_at']);
                $t->index(['task_id']);
            });
        }

        if (! Schema::hasTable('code_change_claims')) {
            Schema::create('code_change_claims', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('change_id');
                $t->string('path', 300);                        // a file, or a folder that ends in "/"
                $t->string('source', 8)->default('asked');      // asked | agent | diff
                $t->timestampTz('released_at')->nullable();
                $t->timestampTz('created_at')->nullable();
                $t->index(['released_at', 'path']);
                $t->index(['change_id']);
            });
        }

        if (! Schema::hasTable('code_change_notes')) {
            Schema::create('code_change_notes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('change_id')->nullable();
                $t->string('kind', 12);                         // step | message | review
                $t->string('from_kind', 8);                     // agent | person | node
                $t->string('from_name', 80);
                $t->uuid('from_user_id')->nullable();
                $t->uuid('to_change_id')->nullable();           // a message for the agent of one change request; null is for all
                $t->string('verdict', 8)->nullable();           // pass | change, for a review
                $t->string('diff_hash', 64)->nullable();        // the exact change a review read
                $t->boolean('ok')->default(true);
                $t->text('body')->nullable();
                $t->timestampTz('created_at')->nullable();
                $t->index(['change_id', 'created_at']);
                $t->index(['kind', 'created_at']);
            });
        }

        if (! Schema::hasTable('code_change_offers')) {
            Schema::create('code_change_offers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('wire_id')->unique();
                $t->uuid('change_id');
                $t->uuid('link_id')->nullable();
                $t->uuid('peer_server_id');
                $t->string('peer_name', 160)->nullable();
                $t->string('status', 10)->default('offered');   // offered | kept | declined | applied | refused
                $t->boolean('owed')->default(true);             // the other box has not received it yet
                $t->uuid('sent_by_user_id');
                $t->timestampsTz();
                $t->index(['change_id']);
                $t->index(['owed']);
            });
        }
    }

    public function down(): void
    {
        foreach (['code_change_offers', 'code_change_notes', 'code_change_claims', 'code_changes', 'code_agents', 'code_work_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
