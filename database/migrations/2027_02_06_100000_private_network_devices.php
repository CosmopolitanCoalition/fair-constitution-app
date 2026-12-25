<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1112 - the phones and computers of a household on the private network, and the way out to the internet.
 *
 * node_network_devices is used on the box of the household: one row for each phone or computer a person added.
 * primary_server_id is the meeting point that gave its code.
 * node_network_guests is used on the box that is the meeting point in use: the same devices as its program sees
 * them, each with the box it belongs to (server_id). No key is in a table: key_id is only the number of a key.
 * node_network: exits is true while the devices of the household may send all their internet traffic through
 * this box. lets_in is JSON, the linked boxes whose devices may open this box. houses is JSON, what the linked
 * boxes said about letting the devices of this box in. own_* is the DNS record of the name devices use.
 * node_network_members holds the same two choices of each box, and the address its devices open, as the box says them.
 * The columns are empty or hold a fixed value, so no existing row is written.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('node_network') && ! Schema::hasColumn('node_network', 'exits')) {
            Schema::table('node_network', function (Blueprint $t) {
                $t->boolean('exits')->default(false);
                $t->text('lets_in')->nullable();
                $t->text('houses')->nullable();
                $t->string('own_address', 64)->nullable();
                $t->string('own_dns', 12)->nullable();
            });
        }
        if (Schema::hasTable('node_network_members') && ! Schema::hasColumn('node_network_members', 'exits')) {
            Schema::table('node_network_members', function (Blueprint $t) {
                $t->boolean('exits')->default(false);
                $t->text('lets_in')->nullable();
                $t->string('own_url', 300)->nullable();
            });
        }
        if (! Schema::hasTable('node_network_guests')) {
            Schema::create('node_network_guests', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('server_id')->index();
                $t->uuid('device_id')->unique();
                $t->string('key_id', 40)->nullable();
                $t->timestampTz('key_at')->nullable();
                $t->string('node_id', 40)->nullable();
                $t->string('address', 64)->nullable();
                $t->boolean('online')->default(false);
                $t->timestampTz('last_seen_at')->nullable();
                $t->timestampsTz();
            });
        }
        if (! Schema::hasTable('node_network_devices')) {
            Schema::create('node_network_devices', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id')->index();
                $t->string('name', 80);
                $t->string('kind', 10);
                $t->uuid('primary_server_id')->nullable();
                $t->string('address', 64)->nullable();
                $t->boolean('online')->default(false);
                $t->timestampTz('key_at')->nullable();
                $t->timestampTz('last_seen_at')->nullable();
                $t->timestampsTz();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('node_network_devices');
        Schema::dropIfExists('node_network_guests');
        if (Schema::hasTable('node_network_members') && Schema::hasColumn('node_network_members', 'exits')) {
            Schema::table('node_network_members', fn (Blueprint $t) => $t->dropColumn(['exits', 'lets_in', 'own_url']));
        }
        if (Schema::hasTable('node_network') && Schema::hasColumn('node_network', 'exits')) {
            Schema::table('node_network', fn (Blueprint $t) => $t->dropColumn(['exits', 'lets_in', 'houses', 'own_address', 'own_dns']));
        }
    }
};
