<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W-0449 - two tables for the video manager.
 *
 *   - media_uploads  one row per file a person uploads in pieces. The row holds
 *     how many bytes have arrived, so an upload that stops can go on from that
 *     byte. The bytes wait in <library root>/.uploads/<id>.part until the last
 *     piece arrives. Then the file moves to its final name in the library.
 *   - media_hidden_videos  films that stay on the box but are left out of the
 *     library page. A film that came with the library cannot be removed. It
 *     can be hidden.
 *
 * Both creates are guarded, so a second run does nothing. Both run on Postgres
 * and on SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('media_uploads')) {
            Schema::create('media_uploads', function (Blueprint $t) {
                $t->uuid('id')->primary();
                // the catalog id of the film this file belongs to, for example v-<slug>
                $t->string('video_id', 96);
                $t->string('subject', 160);
                // title and summary are set only when the upload makes a new film
                $t->string('title', 160)->nullable();
                $t->text('summary')->nullable();
                // master | audio | captions
                $t->string('kind', 16);
                // the track language code and its English name (null for a master)
                $t->string('code', 16)->nullable();
                $t->string('name', 64)->nullable();
                $t->bigInteger('total_bytes');
                $t->bigInteger('received_bytes')->default(0);
                // open | done | stopped
                $t->string('status', 16)->default('open');
                $t->string('created_by', 64)->nullable();
                $t->timestamps();

                $t->index(['status', 'updated_at'], 'media_uploads_status_idx');
                $t->index(['video_id', 'kind', 'code'], 'media_uploads_target_idx');
            });
        }

        if (! Schema::hasTable('media_hidden_videos')) {
            Schema::create('media_hidden_videos', function (Blueprint $t) {
                // one row per hidden film. The catalog id is the key.
                $t->string('video_id', 96)->primary();
                $t->string('hidden_by', 64)->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('media_hidden_videos');
        Schema::dropIfExists('media_uploads');
    }
};
