<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Work rows W-1019 and W-1020 (operator rulings 2026-12-19, night: public-transcript-off,
 * transcript-outside-service).
 *
 *   transcript_off_powers     one decision of a public body on the power of its presiding person
 *                             to stop the transcript: given or taken back, with the act that
 *                             decided it. The last decision of a body is in force. Owner:
 *                             App\Services\Transcripts\TranscriptPower.
 *   transcript_service_choices  the means of speech to text and of translation one level chose:
 *                             a community (jurisdiction), a household, a person. Owner:
 *                             App\Services\Transcripts\ServiceChoices.
 *   transcript_service_offers a volunteer offers an own outside account to a community.
 *   meeting_transcripts       off_reason (the written reason of a stop), and the level and the
 *                             accounts the transcript used: service_level, service_owner_id,
 *                             speech_account_user_id, translation_means,
 *                             translation_account_user_id, outside_allowed.
 *   motions                   rule_payload (the accounts a service motion names). The kind check
 *                             takes 'transcript_power', 'transcript_power_end', 'transcript_service'.
 *
 * THE COST. Three new, empty tables. Each ADD COLUMN is nullable with no default: a change of the
 * catalogue only, and no row of an existing table is read or written. The kind check is set NOT
 * VALID, so no row is read. A transcript from before this change has no level: it reads as before.
 * Every step may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('transcript_off_powers')) {
            Schema::create('transcript_off_powers', function (Blueprint $t) {
                // The order of the decisions of a body: the last one is in force.
                $t->bigIncrements('seq');
                $t->uuid('id')->unique();
                $t->string('body_kind', 20);
                $t->uuid('body_id');
                $t->boolean('given');
                $t->string('source_type', 40)->nullable();
                $t->uuid('source_id')->nullable();
                $t->timestampTz('decided_at');
                $t->timestampTz('created_at')->nullable();
                $t->index(['body_kind', 'body_id', 'seq'], 'transcript_off_powers_body_index');
            });
        }
        if (! Schema::hasTable('transcript_service_choices')) {
            Schema::create('transcript_service_choices', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('level', 12);
                $t->uuid('owner_id');
                $t->string('speech_means', 12)->default('built_in');
                $t->uuid('speech_account_user_id')->nullable();
                $t->string('translation_means', 12)->default('built_in');
                $t->uuid('translation_account_user_id')->nullable();
                $t->boolean('private_rooms_outside')->default(false);
                $t->boolean('translate_incoming')->default(false);
                $t->string('source_type', 40)->nullable();
                $t->uuid('source_id')->nullable();
                $t->uuid('decided_by_user_id')->nullable();
                $t->timestampsTz();
                $t->unique(['level', 'owner_id'], 'transcript_service_choices_owner_unique');
            });
        }
        if (! Schema::hasTable('transcript_service_offers')) {
            Schema::create('transcript_service_offers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('jurisdiction_id');
                $t->uuid('user_id');
                $t->string('kind', 20);
                $t->timestampsTz();
                $t->unique(['jurisdiction_id', 'user_id', 'kind'], 'transcript_service_offers_unique');
            });
        }
        if (Schema::hasTable('meeting_transcripts') && ! Schema::hasColumn('meeting_transcripts', 'off_reason')) {
            Schema::table('meeting_transcripts', function (Blueprint $t) {
                $t->text('off_reason')->nullable();
                $t->string('service_level', 12)->nullable();
                $t->uuid('service_owner_id')->nullable();
                $t->uuid('speech_account_user_id')->nullable();
                $t->string('translation_means', 12)->nullable();
                $t->uuid('translation_account_user_id')->nullable();
                $t->boolean('outside_allowed')->nullable();
            });
        }
        if (Schema::hasTable('motions') && ! Schema::hasColumn('motions', 'rule_payload')) {
            Schema::table('motions', function (Blueprint $t) {
                $t->text('rule_payload')->nullable();
            });
        }
        if (DB::getDriverName() === 'pgsql' && Schema::hasTable('motions')) {
            DB::statement("SET lock_timeout = '5s'");
            try {
                $kind = DB::selectOne("SELECT pg_get_expr(conbin, conrelid) AS expression FROM pg_constraint
                    WHERE conrelid = 'motions'::regclass AND conname = 'motions_kind_check'");
                if ($kind === null || ! str_contains((string) $kind->expression, 'transcript_service')) {
                    DB::statement('ALTER TABLE motions DROP CONSTRAINT IF EXISTS motions_kind_check');
                    DB::statement("ALTER TABLE motions ADD CONSTRAINT motions_kind_check CHECK (kind IN ('procedural', 'referral', 'direct_to_floor', 'amendment', 'table', 'adjourn', 'replace_speaker', 'other', 'waive_reading', 'end_vote', 'move_vote', 'transcript_power', 'transcript_power_end', 'transcript_service')) NOT VALID");
                }
            } finally {
                DB::statement('RESET lock_timeout');
            }
        }
    }

    public function down(): void
    {
        // The decisions of a body and the reason of a stop are part of the record. They stay.
    }
};
