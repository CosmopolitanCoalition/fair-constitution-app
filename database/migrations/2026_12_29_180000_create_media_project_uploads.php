<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane project-files. A large recording sent into a content project in pieces.
 *
 *   media_project_uploads   one upload on its way. It keeps the size the sender stated, the bytes
 *                           that arrived and the state (open, done or stopped). The bytes wait in
 *                           the work folder inside the owner's media folder. When the last piece
 *                           arrives the file moves to the project folder and becomes a recording
 *                           item of the project (item_id).
 *
 * No table holds a media file. The files stay in the owner's media folder.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('media_project_uploads')) {
            return;
        }
        Schema::create('media_project_uploads', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('project_id');
            $t->string('name', 200);
            $t->unsignedBigInteger('total_bytes');
            $t->unsignedBigInteger('received_bytes')->default(0);
            // open|done|stopped
            $t->string('status', 16)->default('open');
            $t->uuid('item_id')->nullable();
            $t->uuid('created_by');
            $t->timestampsTz();
            $t->index(['project_id', 'status']);
            $t->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_project_uploads');
    }
};
