<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backup delivery: where this node sends its backups, and what happened each time.
 *
 * backup_targets holds the one place the operator chose: a folder, an rsync-over-ssh destination
 * or an S3-compatible bucket. A key or password for it lives in the credential vault (user_secrets);
 * this table keeps only the id of that vault row.
 *
 * backup_events holds one row per check of a backup and one row per delivery of a backup to a
 * target. A delivery that stopped is continued on the same row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('backup_targets')) {
            Schema::create('backup_targets', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('kind', 16); // folder|rsync|s3
                $t->string('destination', 500);
                $t->text('options')->nullable(); // JSON: port, endpoint, region, prefix
                $t->uuid('secret_id')->nullable();
                $t->uuid('set_by')->nullable();
                $t->timestampsTz();
            });
        }
        if (! Schema::hasTable('backup_events')) {
            Schema::create('backup_events', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('action', 16); // check|deliver
                $t->string('kind', 16); // people|matrix|files
                $t->string('backup', 40); // the backup folder's name
                $t->uuid('target_id')->nullable();
                $t->string('status', 16); // running|done|failed
                $t->unsignedInteger('files_total')->default(0);
                $t->unsignedInteger('files_done')->default(0);
                $t->unsignedBigInteger('bytes_total')->default(0);
                $t->unsignedBigInteger('bytes_done')->default(0);
                $t->unsignedSmallInteger('attempts')->default(1);
                $t->text('detail')->nullable();
                $t->timestampTz('started_at')->nullable();
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
                $t->index(['action', 'kind', 'started_at'], 'backup_events_latest_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_events');
        Schema::dropIfExists('backup_targets');
    }
};
