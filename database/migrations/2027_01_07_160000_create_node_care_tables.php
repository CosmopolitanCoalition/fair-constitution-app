<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane node-watch-copies (W-0742, W-0668).
 *
 * node_watches          one row per watch. On the watched node the side is "watched". On the
 *                       node that checks it the side is "watcher". Both rows carry the same wire_id.
 * node_care_settings    one row: the space and the number of copies this node keeps for each
 *                       node that sends copies here. The node operator sets it.
 * node_copy_homes        on the node that sends copies: the linked node chosen as a copy home.
 * node_copies            on the node that sends copies: each copy, its size and its state.
 * node_copy_chunks       on the node that sends copies: each chunk the copy home confirmed, with its checksum.
 * node_copy_holdings     on the copy home: each copy it holds for another node. It cannot open it.
 * node_copy_held_chunks  on the copy home: each chunk it holds, with its checksum.
 * node_copy_drills       on the node that sends copies: each restore drill and its result.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('node_watches')) {
            Schema::create('node_watches', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('wire_id')->unique();
                $t->string('side', 8); // watched | watcher
                $t->uuid('link_id')->nullable(); // the peer_links row on this node the watch hangs on
                $t->uuid('peer_server_id');
                $t->string('peer_name', 160)->nullable();
                $t->string('status', 10)->default('pending'); // pending | active | refused | ended
                $t->string('owner_name', 160)->nullable(); // the owner of the watched node
                $t->string('contact', 190)->nullable(); // the address the owner gave the watcher for this watch only
                $t->uuid('notify_user_id')->nullable(); // on the watcher: the person told
                $t->uuid('asked_by_user_id')->nullable(); // on the watched node: the owner who asked
                $t->integer('every_seconds');
                $t->integer('misses_allowed');
                $t->integer('misses')->default(0);
                $t->string('state', 8)->default('unknown'); // up | down | unknown
                $t->timestampTz('down_since')->nullable();
                $t->timestampTz('last_check_at')->nullable();
                $t->timestampTz('last_ok_at')->nullable();
                $t->timestampTz('next_check_at')->nullable();
                $t->timestampTz('quiet_until')->nullable();
                $t->string('quiet_reason', 200)->nullable();
                $t->string('decided_by_name', 160)->nullable();
                $t->string('ended_side', 8)->nullable(); // watched | watcher
                $t->timestampTz('ended_at')->nullable();
                // The message this node still has to deliver: decision | end.
                $t->string('owed', 10)->nullable();
                $t->timestampsTz();
                $t->index(['side', 'status', 'next_check_at']);
                $t->index('owed');
            });
        }

        if (! Schema::hasTable('node_care_settings')) {
            Schema::create('node_care_settings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->bigInteger('copy_space_bytes')->nullable();
                $t->integer('copy_keep')->nullable();
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('node_copy_homes')) {
            Schema::create('node_copy_homes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('link_id')->unique();
                $t->uuid('peer_server_id');
                $t->string('peer_name', 160)->nullable();
                $t->integer('every_hours');
                $t->string('status', 8)->default('active'); // active | stopped
                $t->uuid('created_by')->nullable();
                $t->timestampTz('last_started_at')->nullable();
                $t->timestampTz('next_run_at')->nullable();
                $t->timestampsTz();
                $t->index(['status', 'next_run_at']);
            });
        }

        if (! Schema::hasTable('node_copies')) {
            Schema::create('node_copies', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('wire_id')->unique();
                $t->uuid('home_id')->index();
                $t->string('source_dir', 500);
                $t->timestampTz('source_made_at')->nullable();
                $t->json('tables')->nullable();
                $t->integer('chunk_bytes');
                $t->integer('chunks');
                $t->bigInteger('plain_bytes');
                $t->bigInteger('sealed_bytes')->default(0);
                $t->integer('acked')->default(0);
                $t->string('whole_sha', 64)->nullable();
                $t->string('status', 10)->default('sending'); // sending | confirmed | removed | failed
                $t->string('error', 300)->nullable();
                $t->timestampTz('confirmed_at')->nullable();
                $t->timestampTz('removed_at')->nullable();
                $t->timestampsTz();
                $t->index(['status', 'created_at']);
            });
        }

        if (! Schema::hasTable('node_copy_chunks')) {
            Schema::create('node_copy_chunks', function (Blueprint $t) {
                $t->uuid('copy_id');
                $t->integer('idx');
                $t->string('sha256', 64);
                $t->integer('bytes');
                $t->timestampTz('created_at')->nullable();
                $t->primary(['copy_id', 'idx']);
            });
        }

        if (! Schema::hasTable('node_copy_holdings')) {
            Schema::create('node_copy_holdings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('wire_id')->unique();
                $t->uuid('owner_server_id');
                $t->string('owner_name', 160)->nullable();
                $t->uuid('link_id');
                $t->integer('chunks');
                $t->integer('have')->default(0);
                $t->bigInteger('bytes')->default(0);
                $t->timestampTz('made_at')->nullable();
                $t->string('whole_sha', 64)->nullable();
                $t->string('status', 10)->default('receiving'); // receiving | complete | removed
                $t->timestampTz('completed_at')->nullable();
                $t->timestampTz('removed_at')->nullable();
                $t->timestampsTz();
                $t->index(['owner_server_id', 'status']);
            });
        }

        if (! Schema::hasTable('node_copy_held_chunks')) {
            Schema::create('node_copy_held_chunks', function (Blueprint $t) {
                $t->uuid('holding_id');
                $t->integer('idx');
                $t->string('sha256', 64);
                $t->integer('bytes');
                $t->timestampTz('created_at')->nullable();
                $t->primary(['holding_id', 'idx']);
            });
        }

        if (! Schema::hasTable('node_copy_drills')) {
            Schema::create('node_copy_drills', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('copy_id')->index();
                $t->string('item_kind', 8); // table | person
                $t->string('table_name', 64);
                $t->uuid('user_id')->nullable();
                $t->string('status', 10); // matches | differs | failed
                $t->json('result')->nullable();
                $t->string('error', 300)->nullable();
                $t->uuid('created_by')->nullable();
                $t->timestampsTz();
            });
        }
    }

    public function down(): void
    {
        foreach (['node_copy_drills', 'node_copy_held_chunks', 'node_copy_holdings', 'node_copy_chunks', 'node_copies', 'node_copy_homes', 'node_care_settings', 'node_watches'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
