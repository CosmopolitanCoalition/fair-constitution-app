<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-1119, lane 4: the names of the speakers in a transcript, when several people share one device.
 *
 *   meeting_transcripts.speaker_names           the switch of this transcript. Off by default
 *   meeting_transcripts.speaker_names_by        who turned it on
 *   meeting_transcript_segments.speaker_no      the number of a voice with no name ("Speaker 1")
 *   meeting_transcript_segments.speaker_by      where the name comes from: 'print' (an agreed voice print),
 *                                               'account' (the person who is signed in on the device), 'number'
 *   meeting_transcript_segments.heard_from_user_id  the account whose device sent the sound
 *   meeting_transcript_segments.level           the loudness of the line, in decibels below the loudest sound
 *   voice_prints.meetings_at                    when the person agreed that meetings use the own voice print. Empty: no
 *
 * No voice of a person who did not agree is in any table: MeetingSpeakers keeps what tells voices apart in the
 * cache of this box, sealed, for the time of the meeting.
 *
 * Cost: new columns with no value or one constant value. No existing row is read or written, and no table is rewritten.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'meeting_transcripts' => ['speaker_names', 'speaker_names_by'],
        'meeting_transcript_segments' => ['speaker_no', 'speaker_by', 'heard_from_user_id', 'level'],
        'voice_prints' => ['meetings_at'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            $new = Schema::hasTable($table) ? array_filter($columns, fn (string $c) => ! Schema::hasColumn($table, $c)) : [];
            if ($new !== []) {
                Schema::table($table, function (Blueprint $t) use ($new) {
                    foreach ($new as $c) {
                        match ($c) {
                            'speaker_names' => $t->boolean($c)->default(false),
                            'speaker_names_by', 'heard_from_user_id' => $t->uuid($c)->nullable(),
                            'speaker_no', 'level' => $t->smallInteger($c)->nullable(),
                            'speaker_by' => $t->string($c, 8)->nullable(),
                            'meetings_at' => $t->timestampTz($c)->nullable(),
                        };
                    }
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            $old = Schema::hasTable($table) ? array_values(array_filter($columns, fn (string $c) => Schema::hasColumn($table, $c))) : [];
            if ($old !== []) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($old));
            }
        }
    }
};
