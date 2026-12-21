<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operator ruling of 2026-12-20 (rubric mesh-copy-holder-can-read; work row W-1093).
 *
 * The owner of a copy chooses: closed (the box that keeps it cannot open it) or open (that box
 * gets the key and could open it). The box that keeps copies states what it accepts.
 *
 *   replication_copies.sealing          the owner's choice for this copy: sealed | open.
 *   replication_copies.holder_accepts   what the other box said it accepts, at the last ask.
 *   replication_holdings.sealing        on the keeping box: how this copy came.
 *   replication_holdings.key_sealed     the key of an open copy, sealed to the keeping box.
 *   replication_holdings.key_version    the version of that key.
 *   replication_accept                  one line: what this box accepts from other boxes.
 *   replication_refusals                on the keeping box: the copies it did not accept, with the reason.
 *
 * This file makes two tables and five columns. Each column has a fixed default or is empty, so
 * no existing row is read or written.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('replication_copies') && ! Schema::hasColumn('replication_copies', 'sealing')) {
            Schema::table('replication_copies', function (Blueprint $t) {
                $t->string('sealing', 8)->default('sealed');
                $t->string('holder_accepts', 16)->nullable();
            });
        }
        if (Schema::hasTable('replication_holdings') && ! Schema::hasColumn('replication_holdings', 'sealing')) {
            Schema::table('replication_holdings', function (Blueprint $t) {
                $t->string('sealing', 8)->default('sealed');
                $t->text('key_sealed')->nullable();
                $t->unsignedInteger('key_version')->nullable();
            });
        }
        if (! Schema::hasTable('replication_accept')) {
            Schema::create('replication_accept', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->boolean('accepts_sealed')->default(true);
                $t->boolean('accepts_open')->default(false);
                $t->uuid('set_by_user_id')->nullable();
                $t->timestampsTz();
            });
        }
        if (! Schema::hasTable('replication_refusals')) {
            Schema::create('replication_refusals', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('copy_wire_id')->unique();
                $t->uuid('link_id');
                $t->uuid('owner_server_id');
                $t->string('owner_name', 160)->nullable();
                $t->string('sealing', 8);
                $t->timestampsTz();
                $t->index('link_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('replication_refusals');
        Schema::dropIfExists('replication_accept');
        if (Schema::hasTable('replication_holdings') && Schema::hasColumn('replication_holdings', 'sealing')) {
            Schema::table('replication_holdings', function (Blueprint $t) {
                $t->dropColumn(['sealing', 'key_sealed', 'key_version']);
            });
        }
        if (Schema::hasTable('replication_copies') && Schema::hasColumn('replication_copies', 'sealing')) {
            Schema::table('replication_copies', function (Blueprint $t) {
                $t->dropColumn(['sealing', 'holder_accepts']);
            });
        }
    }
};
