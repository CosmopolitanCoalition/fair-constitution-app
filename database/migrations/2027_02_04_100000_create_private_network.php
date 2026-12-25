<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1112 - the private network between linked boxes.
 *
 * node_network has one row for this box: whether it is a meeting point (serving), whether it joins (joins),
 * and which box is the meeting point in use (primary_*). network_id names one network and epoch counts how
 * often the role moved. successors, offers, told and owed are JSON. No key is in this table: api_secret_id
 * names the vault row.
 * node_network_members is used on the box that is the meeting point in use: one row for each box on the network.
 * New tables only: no existing row is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('node_network')) {
            Schema::create('node_network', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->boolean('serving')->default(false);
                $t->string('host', 253)->nullable();
                $t->boolean('joins')->default(false);
                $t->boolean('moves_by_itself')->default(true);
                $t->uuid('network_id')->nullable();
                $t->integer('epoch')->default(0);
                $t->uuid('primary_server_id')->nullable();
                $t->string('primary_name', 200)->nullable();
                $t->string('primary_url', 300)->nullable();
                $t->boolean('primary_closed')->default(false);
                $t->uuid('before_server_id')->nullable();
                $t->text('successors')->nullable();
                $t->text('offers')->nullable();
                $t->text('told')->nullable();
                $t->text('owed')->nullable();
                $t->uuid('api_secret_id')->nullable();
                $t->timestampTz('api_ends_at')->nullable();
                $t->timestampTz('hello_at')->nullable();
                $t->timestampTz('primary_ok_at')->nullable();
                $t->timestampTz('failed_since')->nullable();
                $t->string('address', 64)->nullable();
                $t->string('note', 40)->nullable();
                $t->uuid('updated_by')->nullable();
                $t->timestampsTz();
            });
        }
        if (! Schema::hasTable('node_network_members')) {
            Schema::create('node_network_members', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('server_id')->unique();
                $t->string('name', 200)->nullable();
                $t->string('status', 12)->default('asked');
                $t->text('links')->nullable();
                $t->boolean('can_serve')->default(false);
                $t->string('url', 300)->nullable();
                $t->string('key_id', 40)->nullable();
                $t->timestampTz('key_at')->nullable();
                $t->string('node_id', 40)->nullable();
                $t->string('address', 64)->nullable();
                $t->boolean('online')->default(false);
                $t->timestampTz('last_seen_at')->nullable();
                $t->timestampsTz();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('node_network_members');
        Schema::dropIfExists('node_network');
    }
};
