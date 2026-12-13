<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Files a household shares. The row holds the name people see; the bytes live on the private disk
 * under households/<household id>/<file id>, so the name never becomes part of a path.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('household_files')) {
            return;
        }
        Schema::create('household_files', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $t->uuid('user_id')->nullable()->index(); // the person who added the file
            $t->string('name', 180);
            $t->string('mime', 120);
            $t->unsignedBigInteger('bytes');
            $t->string('path', 255);
            $t->timestampsTz();
            $t->softDeletesTz();
            $t->index(['household_id', 'deleted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('household_files');
    }
};
