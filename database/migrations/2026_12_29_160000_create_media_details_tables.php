<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane media-details (W-0727): details and art of the items in a person's media library.
 *
 *   - media_details      one row per library item: a film file, a show folder or an album folder.
 *     It holds the name and year read from the file or folder name, the details the online
 *     catalogue gave (title, year, plot, people, artist text), the paths of the poster and the
 *     backdrop inside the owner's media folder, and the state of the lookup. The art files stay
 *     in the owner's folder beside the item. The row only names them.
 *   - media_detail_runs  one row per person: where the lookup run stands. The folders still to
 *     read, the counts, the time spent, and the time the provider asked the run to wait until.
 *     A run that stops goes on from the last committed step.
 *
 * Every create is guarded, so a second run does nothing. It runs on Postgres and on SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('media_details')) {
            Schema::create('media_details', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                // sha256 of "<kind>:<path>": a fixed-width unique key for a long path
                $t->string('item_key', 64);
                // film | show | album
                $t->string('kind', 16);
                // relative to the person's media folder: a file for a film, a folder for a show or an album
                $t->string('path', 1024);
                // the cleaned name and the year the lookup searches for
                $t->string('query_title', 200);
                $t->unsignedSmallInteger('query_year')->nullable();
                // pending | matched | picked | none | cleared | failed
                $t->string('state', 16)->default('pending');
                $t->string('provider', 24)->nullable();
                $t->string('provider_ref', 64)->nullable();
                $t->string('title', 300)->nullable();
                $t->unsignedSmallInteger('year')->nullable();
                $t->text('plot')->nullable();
                // JSON list of {name, role}
                $t->text('people')->nullable();
                $t->string('artist', 300)->nullable();
                // relative to the person's media folder
                $t->string('poster_path', 1024)->nullable();
                $t->boolean('poster_downloaded')->default(false);
                $t->string('backdrop_path', 1024)->nullable();
                $t->boolean('backdrop_downloaded')->default(false);
                $t->unsignedSmallInteger('tries')->default(0);
                $t->string('error', 255)->nullable();
                $t->timestampTz('looked_at')->nullable();
                $t->timestampsTz();
                $t->unique(['user_id', 'item_key'], 'media_details_owner_item_unique');
                $t->index(['user_id', 'state'], 'media_details_owner_state_idx');
                $t->index(['user_id', 'kind', 'path'], 'media_details_owner_kind_idx');
            });
        }

        if (! Schema::hasTable('media_detail_runs')) {
            Schema::create('media_detail_runs', function (Blueprint $t) {
                $t->uuid('user_id')->primary();
                // finding | looking | waiting | stopped | done | failed
                $t->string('state', 16)->default('finding');
                // JSON list of folders still to read: [relative path, depth, offset]
                $t->text('pending')->nullable();
                $t->unsignedInteger('found')->default(0);
                $t->unsignedInteger('looked')->default(0);
                // milliseconds spent in lookup steps, for the time left
                $t->bigInteger('look_ms')->default(0);
                $t->timestampTz('resume_at')->nullable();
                $t->string('message', 255)->nullable();
                $t->timestampTz('started_at')->nullable();
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('media_detail_runs');
        Schema::dropIfExists('media_details');
    }
};
