<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane media (W-0727): facts about the artist of an album, from the music catalogue that needs
 * no key. One new text column on media_details holds a small JSON document: the name, the kind
 * (a person or a group), the country, the first and last year, a short note and the styles.
 *
 * The column is empty for every row that exists. No row is read or written here. The create is
 * guarded, so a second run does nothing. It runs on Postgres and on SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('media_details') && ! Schema::hasColumn('media_details', 'artist_info')) {
            Schema::table('media_details', function (Blueprint $t) {
                $t->text('artist_info')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('media_details') && Schema::hasColumn('media_details', 'artist_info')) {
            Schema::table('media_details', function (Blueprint $t) {
                $t->dropColumn('artist_info');
            });
        }
    }
};
