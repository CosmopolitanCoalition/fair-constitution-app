<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane content-board (W-0639). The published mark of a content project.
 *
 *   media_projects.published_at   the time the project was published. Empty until then.
 *
 * The content board shows a project in the "published" column when this mark is set. A later
 * fleet sets it. This lane only reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('media_projects') || Schema::hasColumn('media_projects', 'published_at')) {
            return;
        }
        Schema::table('media_projects', function (Blueprint $t) {
            $t->timestampTz('published_at')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('media_projects') && Schema::hasColumn('media_projects', 'published_at')) {
            Schema::table('media_projects', function (Blueprint $t) {
                $t->dropColumn('published_at');
            });
        }
    }
};
