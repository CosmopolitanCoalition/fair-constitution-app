<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-1047: a course exported from LifterLMS becomes a draft training track.
 *
 * education_tracks.owner_type / owner_id  the person or organization that imported the track.
 *                         Null for the tracks of the server catalog (config/cga/education.php).
 * education_tracks.import_id  the site_imports row that made the track.
 * education_lesson_bodies the body of an imported lesson, as a list of blocks (the block kinds of
 *                         a node site). The lessons of the server catalog keep their prose in the
 *                         K-2 source; they have no row here.
 * education_lesson_files  the pictures of an imported track, kept on the local disk.
 *
 * New tables and nullable columns: no work on an existing row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('education_tracks')) {
            Schema::table('education_tracks', function (Blueprint $t) {
                if (! Schema::hasColumn('education_tracks', 'owner_type')) {
                    $t->string('owner_type', 12)->nullable();
                }
                if (! Schema::hasColumn('education_tracks', 'owner_id')) {
                    $t->uuid('owner_id')->nullable();
                }
                if (! Schema::hasColumn('education_tracks', 'import_id')) {
                    $t->uuid('import_id')->nullable();
                }
            });
        }
        if (! Schema::hasTable('education_lesson_bodies')) {
            Schema::create('education_lesson_bodies', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('module_id')->unique();
                $t->text('blocks');
                $t->timestampsTz();
            });
        }
        if (! Schema::hasTable('education_lesson_files')) {
            Schema::create('education_lesson_files', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('track_id')->index();
                $t->string('name', 180);
                $t->string('mime', 80);
                $t->unsignedBigInteger('bytes')->default(0);
                $t->string('path', 255);
                $t->string('source_key', 255)->nullable();
                $t->timestampsTz();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('education_lesson_files');
        Schema::dropIfExists('education_lesson_bodies');
        if (Schema::hasTable('education_tracks')) {
            Schema::table('education_tracks', function (Blueprint $t) {
                foreach (['owner_type', 'owner_id', 'import_id'] as $c) {
                    if (Schema::hasColumn('education_tracks', $c)) {
                        $t->dropColumn($c);
                    }
                }
            });
        }
    }
};
