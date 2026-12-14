<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane feed-sources (W-0752): the last choice of feed sources and view, one row per person.
 *
 * feed_source_choices.sources  a JSON list of source keys (place:<id>, organization:<id>,
 *                              household:<id>, circle:<id>, following, public).
 * feed_source_choices.view     the view of the posts page (all, short, pictures, text, long, live).
 *
 * This is a preference only. The sources themselves are read from the person's groups at each read
 * (FeedSources), so a key the person no longer has is left out. Guarded, so a second run does nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('feed_source_choices')) {
            Schema::create('feed_source_choices', function (Blueprint $t) {
                $t->uuid('user_id')->primary();
                $t->text('sources');
                $t->string('view', 20)->default('all');
                $t->timestampsTz();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('feed_source_choices');
    }
};
