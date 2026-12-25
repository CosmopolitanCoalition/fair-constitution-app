<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1113, lane 3 - what one person marked on their own list of assistants: pinned at the top, or
 * put away in the archive. The marks of a shared assistant are of the person who made them, so
 * they change nothing for the others. One new table. No row that exists is read or changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('assistant_marks')) {
            return;
        }
        Schema::create('assistant_marks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('assistant_id')->index();
            $t->timestampTz('pinned_at')->nullable();
            $t->timestampTz('archived_at')->nullable();
            $t->timestampsTz();
            $t->unique(['user_id', 'assistant_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_marks');
    }
};
