<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-0967 (operator ruling 2026-12-19): transcription and translation of meetings.
 * The one owner of these tables is App\Services\Transcripts\MeetingTranscripts.
 *
 *   meeting_transcripts              one transcript of one room: on or closed, the means, who turned it on
 *   meeting_transcript_segments      one spoken line: speaker when known, start and end, language, text, source.
 *                                    A correction is a new row that names the line it corrects. A line is never edited.
 *   meeting_transcript_chunks        one bounded piece of room audio that waits for speech to text (the work queue)
 *   meeting_transcript_translations  one line in one caption language
 *   meeting_caption_choices          the caption language a person picked
 *
 * Cost: five new, empty tables. No existing row of any table is read or written. No backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('meeting_transcripts')) {
            Schema::create('meeting_transcripts', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('room_kind', 20);
                $t->uuid('room_id');
                $t->string('title', 255);
                $t->boolean('is_private')->default(false);
                $t->uuid('jurisdiction_id')->nullable();
                $t->string('status', 12);
                $t->string('means', 12);
                $t->boolean('translate')->default(false);
                $t->string('spoken_language', 12)->default('auto');
                $t->text('caption_languages')->nullable();
                $t->uuid('started_by_user_id')->nullable();
                $t->timestampTz('started_at');
                $t->uuid('closed_by_user_id')->nullable();
                $t->timestampTz('closed_at')->nullable();
                $t->uuid('public_record_id')->nullable();
                $t->unsignedBigInteger('docket_through_seq')->nullable();
                $t->timestampsTz();
                $t->index(['room_kind', 'room_id', 'status'], 'meeting_transcripts_room_index');
            });
        }
        if (! Schema::hasTable('meeting_transcript_segments')) {
            Schema::create('meeting_transcript_segments', function (Blueprint $t) {
                $t->bigIncrements('seq');
                $t->uuid('id')->unique();
                $t->uuid('transcript_id');
                $t->uuid('speaker_user_id')->nullable();
                $t->string('speaker_name', 120)->nullable();
                $t->timestampTz('starts_at');
                $t->timestampTz('ends_at');
                $t->string('language', 12)->nullable();
                $t->text('text');
                $t->string('source', 12);
                $t->string('provider', 40)->nullable();
                $t->uuid('corrects_segment_id')->nullable();
                $t->uuid('corrected_by_user_id')->nullable();
                $t->timestampTz('created_at');
                $t->index(['transcript_id', 'seq'], 'meeting_transcript_segments_transcript_index');
            });
        }
        if (! Schema::hasTable('meeting_transcript_chunks')) {
            Schema::create('meeting_transcript_chunks', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('transcript_id');
                $t->uuid('speaker_user_id')->nullable();
                $t->string('speaker_name', 120)->nullable();
                $t->timestampTz('starts_at');
                $t->timestampTz('ends_at');
                $t->string('path', 255);
                $t->unsignedInteger('bytes');
                $t->string('status', 12);
                $t->unsignedSmallInteger('attempts')->default(0);
                $t->string('note', 255)->nullable();
                $t->timestampsTz();
                $t->index(['status', 'created_at'], 'meeting_transcript_chunks_status_index');
                $t->index(['transcript_id', 'status'], 'meeting_transcript_chunks_transcript_index');
            });
        }
        if (! Schema::hasTable('meeting_transcript_translations')) {
            Schema::create('meeting_transcript_translations', function (Blueprint $t) {
                $t->bigIncrements('seq');
                $t->uuid('transcript_id');
                $t->uuid('segment_id');
                $t->string('language', 12);
                $t->text('text');
                $t->string('means', 12);
                $t->string('provider', 40)->nullable();
                $t->timestampTz('created_at');
                $t->unique(['segment_id', 'language'], 'meeting_transcript_translations_segment_language_unique');
                $t->index(['transcript_id', 'language'], 'meeting_transcript_translations_transcript_index');
            });
        }
        if (! Schema::hasTable('meeting_caption_choices')) {
            Schema::create('meeting_caption_choices', function (Blueprint $t) {
                $t->uuid('user_id')->primary();
                $t->string('language', 12);
                $t->timestampTz('updated_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('meeting_caption_choices');
        Schema::dropIfExists('meeting_transcript_translations');
        Schema::dropIfExists('meeting_transcript_chunks');
        Schema::dropIfExists('meeting_transcript_segments');
        Schema::dropIfExists('meeting_transcripts');
    }
};
