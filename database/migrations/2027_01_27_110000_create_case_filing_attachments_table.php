<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0936 - a photo or a file with evidence or a brief (F-ADV-003, F-ADV-004).
 *
 * case_filing_attachments  one row for one file an advocate attached to a filing of a case. The
 *                          file is on the private disk of the box (disk, path). The row keeps its
 *                          name, its kind, its size and its SHA-256, the same figures the record of
 *                          the filing keeps, so a reader can check that the file is the one filed.
 *                          deleted_at: the row left with a demo session; purged_at: its file was
 *                          removed from the disk after that.
 *
 * A new table. No row of an existing table is read or written here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('case_filing_attachments')) {
            return;
        }
        Schema::create('case_filing_attachments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('filing_id'); // case_filings.id
            $t->uuid('case_id');
            $t->string('disk', 32)->default('local');
            $t->string('path', 255);
            $t->string('name', 255);
            $t->string('mime', 120);
            $t->unsignedBigInteger('bytes');
            $t->char('sha256', 64);
            $t->uuid('uploaded_by_user_id')->nullable();
            $t->timestampTz('created_at')->nullable();
            $t->timestampTz('deleted_at')->nullable();
            $t->timestampTz('purged_at')->nullable();
            $t->index('filing_id');
            $t->index('case_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('case_filing_attachments');
    }
};
