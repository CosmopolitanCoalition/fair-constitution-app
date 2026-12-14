<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane account-close-export (W-0651): a person's data export and the record of a closed account.
 *
 *   account_exports   one export a person asked for. The row holds the progress of the job that
 *                     writes the archive, the place of the archive in the person's own folder, the
 *                     hash of the short download link, and the time the archive is deleted.
 *   account_closures  one closed account. The row holds when the waiting period ends, how far the
 *                     removal of the private rows got, and the reopening act when there was one.
 *
 * Both tables are small: one row for each export and each closed account. No large table is read
 * or changed here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('account_exports')) {
            Schema::create('account_exports', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                // queued | running | ready | failed | removed
                $t->string('status', 12)->default('queued');
                $t->boolean('include_media')->default(true);
                // data | files | finish | done
                $t->string('step', 12)->default('data');
                // Where a stopped job continues: the next section or the next line of the file list.
                $t->text('cursor')->nullable();
                $t->unsignedInteger('units_total')->default(0);
                $t->unsignedInteger('units_done')->default(0);
                $t->unsignedBigInteger('bytes_total')->default(0);
                $t->unsignedBigInteger('bytes_done')->default(0);
                $t->string('path', 255)->nullable();
                $t->unsignedBigInteger('archive_bytes')->nullable();
                $t->char('sha256', 64)->nullable();
                $t->string('error', 300)->nullable();
                $t->char('link_hash', 64)->nullable();
                $t->timestampTz('link_expires_at')->nullable();
                $t->unsignedInteger('downloads')->default(0);
                $t->timestampTz('downloaded_at')->nullable();
                $t->timestampTz('started_at')->nullable();
                $t->timestampTz('finished_at')->nullable();
                $t->timestampTz('delete_after')->nullable();
                $t->timestampTz('removed_at')->nullable();
                $t->timestampsTz();
                $t->index(['user_id', 'created_at']);
                $t->index(['status', 'updated_at']);
                $t->index('delete_after');
            });
        }

        if (! Schema::hasTable('account_closures')) {
            Schema::create('account_closures', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                // closed | deceased
                $t->string('status', 12);
                $t->string('previous_status', 24)->default('registered');
                $t->uuid('closed_by')->nullable();
                $t->timestampTz('closed_at');
                // The end of the waiting period. The private rows are removed after it.
                $t->timestampTz('purge_after');
                $t->text('purge_state')->nullable();
                $t->timestampTz('purged_at')->nullable();
                $t->timestampTz('reopened_at')->nullable();
                $t->uuid('reopened_by')->nullable();
                $t->string('reopen_reason', 300)->nullable();
                // What the closing did: households, roles, credentials, copies. Plain JSON.
                $t->text('report')->nullable();
                $t->timestampsTz();
                $t->index(['user_id', 'closed_at']);
                $t->index(['purged_at', 'purge_after']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('account_closures');
        Schema::dropIfExists('account_exports');
    }
};
