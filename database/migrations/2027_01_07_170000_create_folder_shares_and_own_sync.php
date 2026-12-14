<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane home-shares (W-0729, W-0723).
 *
 *   folder_share_logins     one sign-in per person for the home file share. It holds the share
 *                           name, a fixed number for the file server, and the password in the
 *                           one form the file server needs (the NT hash), encrypted at rest.
 *                           The password itself is never stored. A revoked row keeps no hash.
 *   folder_share_settings   per household: may a child write, and may a guest read.
 *   own_sync_fields         per item field of a person's calendar and tasks: the hash of the
 *                           value and its change clock (a version vector of the person's nodes).
 *   own_sync_conflicts      a field changed on two nodes of one person during a gap. Both values
 *                           are kept until the person chooses.
 *   own_sync_peers          per link to another node of the same person: when the last sync ran
 *                           and how far the change scan has read.
 *
 * Every create is guarded, so a second run does nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('folder_share_logins')) {
            Schema::create('folder_share_logins', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id')->unique();
                $t->string('username', 32)->unique();
                $t->unsignedInteger('uid')->unique();
                $t->text('nt_hash')->nullable();
                $t->timestampTz('made_at')->nullable();
                $t->timestampTz('revoked_at')->nullable();
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('folder_share_settings')) {
            Schema::create('folder_share_settings', function (Blueprint $t) {
                $t->uuid('household_id')->primary();
                $t->boolean('child_write')->default(true);
                $t->string('guest_access', 8)->default('read'); // read | none
                $t->uuid('updated_by')->nullable();
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('own_sync_fields')) {
            Schema::create('own_sync_fields', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('owner_user_id');
                $t->string('store', 16); // calendar | tasks
                $t->uuid('item_id');
                $t->string('field', 32);
                $t->string('hash', 64);
                $t->text('clock'); // JSON: server id => counter
                $t->timestampsTz();
                $t->unique(['store', 'item_id', 'field']);
                $t->index(['owner_user_id', 'store']);
            });
        }

        if (! Schema::hasTable('own_sync_conflicts')) {
            Schema::create('own_sync_conflicts', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('owner_user_id');
                $t->string('store', 16);
                $t->uuid('item_id');
                $t->string('field', 32);
                $t->text('local_value')->nullable(); // JSON
                $t->text('local_clock');
                $t->text('remote_value')->nullable(); // JSON
                $t->text('remote_clock');
                $t->string('remote_hash', 64);
                $t->uuid('remote_server_id')->nullable();
                $t->string('remote_name', 160)->nullable();
                $t->string('status', 8)->default('open'); // open | chosen | closed
                $t->string('chosen', 8)->nullable(); // here | there
                $t->timestampTz('resolved_at')->nullable();
                $t->timestampsTz();
                $t->index(['owner_user_id', 'status']);
                $t->index(['store', 'item_id', 'field', 'status']);
            });
        }

        if (! Schema::hasTable('own_sync_peers')) {
            Schema::create('own_sync_peers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('owner_user_id');
                $t->uuid('link_id')->unique();
                $t->uuid('peer_server_id');
                $t->timestampTz('last_run_at')->nullable();
                $t->timestampTz('last_ok_at')->nullable();
                $t->string('last_result', 200)->nullable();
                // How far each side has read, per store: "time|id" of the last item. JSON:
                // {"mine": {"calendar": .., "tasks": ..}, "theirs": {"calendar": .., "tasks": ..}}.
                $t->text('cursors')->nullable();
                $t->timestampsTz();
                $t->index('owner_user_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('own_sync_peers');
        Schema::dropIfExists('own_sync_conflicts');
        Schema::dropIfExists('own_sync_fields');
        Schema::dropIfExists('folder_share_settings');
        Schema::dropIfExists('folder_share_logins');
    }
};
