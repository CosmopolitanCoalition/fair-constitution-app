<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reading a sealed copy back into the tables (W-0505, lane copies-restore).
 *
 * replication_restores   the record of each restore and each key file: who, when, which copy,
 *                        what the preview found, what the owner chose, and what was written.
 * replication_copies     key_exported_at: when the person last took a key file of this copy.
 *                        index_sha: the hash of the sealed list of parts last given to the holder.
 *                        origin: "imported" for a copy brought to this box with a key file.
 * replication_holdings   claim_check: the hash of the secret that lets the same person, on a new
 *                        box, take over the copy. The holder never learns the key from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('replication_restores')) {
            Schema::create('replication_restores', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('kind', 12)->default('restore'); // restore | key_export | key_import
                $t->uuid('copy_id');
                $t->string('owner_type', 10);
                $t->uuid('owner_id');
                $t->string('store', 40);
                $t->uuid('user_id'); // the person who acted
                $t->string('status', 12)->default('previewed'); // previewed | done | refused
                $t->string('choice', 8)->nullable(); // mine | copy | both
                $t->char('manifest_sha', 64)->nullable(); // the list of parts the preview read
                $t->text('summary')->nullable(); // JSON: counts per table and the rows that differ
                $t->string('reason', 300)->nullable();
                $t->unsignedInteger('added')->default(0);
                $t->unsignedInteger('same')->default(0);
                $t->unsignedInteger('differ')->default(0);
                $t->unsignedInteger('kept')->default(0);
                $t->unsignedInteger('replaced')->default(0);
                $t->unsignedInteger('both')->default(0);
                $t->unsignedInteger('skipped')->default(0);
                $t->unsignedInteger('failed')->default(0);
                $t->timestampTz('confirmed_at')->nullable();
                $t->timestampsTz();
                $t->index(['user_id', 'created_at']);
                $t->index(['copy_id', 'created_at']);
            });
        }

        if (Schema::hasTable('replication_copies')) {
            Schema::table('replication_copies', function (Blueprint $t) {
                if (! Schema::hasColumn('replication_copies', 'key_exported_at')) {
                    $t->timestampTz('key_exported_at')->nullable();
                }
                if (! Schema::hasColumn('replication_copies', 'index_sha')) {
                    $t->char('index_sha', 64)->nullable();
                }
                if (! Schema::hasColumn('replication_copies', 'origin')) {
                    $t->string('origin', 10)->nullable();
                }
            });
        }

        if (Schema::hasTable('replication_holdings') && ! Schema::hasColumn('replication_holdings', 'claim_check')) {
            Schema::table('replication_holdings', function (Blueprint $t) {
                $t->char('claim_check', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('replication_restores');
        foreach (['replication_copies' => ['key_exported_at', 'index_sha', 'origin'], 'replication_holdings' => ['claim_check']] as $table => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        }
    }
};
