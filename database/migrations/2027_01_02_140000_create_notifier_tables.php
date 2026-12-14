<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane notifier (W-0736): the one notifier.
 *
 *   notifier_signals     one row for each signal raised, and for each summary and digest made from them
 *   notifier_deliveries  the record: each decision for one person and one channel, with why
 *   notifier_settings    a person's digest times, channels per priority and flood window
 *   notifier_presence    whether a person is at home, as the person or a connected service last said
 *
 * Quiet hours are not stored here. They stay in notification_settings, which the phone app also reads.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notifier_signals')) {
            Schema::create('notifier_signals', function (Blueprint $t) {
                $t->uuid('id')->primary();
                // signal, summary (a flood made into one) or digest (the waiting P3 signals of one person).
                $t->string('kind', 12)->default('signal');
                // The part of the application that raised it, in one word.
                $t->string('source', 40);
                // person, household, guests or node, as in DisplayAlerts. The id is null for the node.
                $t->string('audience_kind', 16);
                $t->uuid('audience_id')->nullable();
                $t->unsignedSmallInteger('priority');
                $t->string('correlation_key', 120)->nullable();
                $t->string('title', 160);
                $t->text('body')->nullable();
                $t->uuid('room_id')->nullable();
                // How many signals a summary or a digest stands for. One for a plain signal.
                $t->unsignedInteger('count')->default(1);
                $t->uuid('created_by')->nullable();
                $t->timestampsTz();
                $t->index('created_at');
            });
        }
        if (! Schema::hasTable('notifier_deliveries')) {
            Schema::create('notifier_deliveries', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('signal_id');
                $t->uuid('user_id');
                $t->unsignedSmallInteger('priority');
                // screen, speech, push, digest (waits for the digest), summary (waits for a flood summary) or none.
                $t->string('channel', 16);
                // sent, held, collapsed or dropped.
                $t->string('decision', 16);
                $t->string('reason', 40)->nullable();
                // The rules the signal passed for this person, in order, as a JSON list.
                $t->text('steps')->nullable();
                $t->string('correlation_key', 120)->nullable();
                $t->timestampTz('release_at')->nullable();
                // A held row is closed when it is sent, folded into a digest or a summary.
                $t->timestampTz('closed_at')->nullable();
                // A speech row is handed to one room loop once.
                $t->timestampTz('spoken_at')->nullable();
                // The display alert id, or the number of phones.
                $t->string('ref', 64)->nullable();
                $t->timestampsTz();
                $t->index(['user_id', 'created_at']);
                $t->index(['decision', 'release_at']);
                $t->index(['user_id', 'correlation_key', 'created_at']);
                $t->index('signal_id');
            });
        }
        if (! Schema::hasTable('notifier_settings')) {
            Schema::create('notifier_settings', function (Blueprint $t) {
                $t->uuid('user_id')->primary();
                // Times of day as HH:MM, comma separated, in the person's time zone.
                $t->string('digest_times', 60)->nullable();
                // Channels for each priority, comma separated.
                $t->string('p1_channels', 40)->nullable();
                $t->string('p2_channels', 40)->nullable();
                $t->string('p3_channels', 40)->nullable();
                $t->unsignedSmallInteger('flood_window_minutes')->nullable();
                $t->unsignedSmallInteger('flood_count')->nullable();
                $t->timestampsTz();
            });
        }
        if (! Schema::hasTable('notifier_presence')) {
            Schema::create('notifier_presence', function (Blueprint $t) {
                $t->uuid('user_id')->primary();
                // home or away.
                $t->string('state', 8);
                $t->string('source', 40)->nullable();
                $t->timestampsTz();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notifier_presence');
        Schema::dropIfExists('notifier_settings');
        Schema::dropIfExists('notifier_deliveries');
        Schema::dropIfExists('notifier_signals');
    }
};
