<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane publish-tools (W-0647). A short description of a content project.
 *
 * The assistant writes the first drafts of outside posts from the project's title, this
 * description and its transcript. When the assistant makes a new project for a deck, the concept
 * of the deck becomes the description. The column is empty for every project made before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('media_projects') && ! Schema::hasColumn('media_projects', 'description')) {
            Schema::table('media_projects', function (Blueprint $t) {
                $t->text('description')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('media_projects') && Schema::hasColumn('media_projects', 'description')) {
            Schema::table('media_projects', function (Blueprint $t) {
                $t->dropColumn('description');
            });
        }
    }
};
