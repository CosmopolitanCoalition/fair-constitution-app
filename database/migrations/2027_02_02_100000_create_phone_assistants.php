<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The phone assistant (W-0622): an incoming call on a number is answered by the assistant of the
 * person, or by the receptionist of the organization that owns the number.
 *
 * phone_assistants       one row per telephone number: the written instructions of the owner, what
 *                        each kind of caller may ask for, the hours, the languages, and the limits
 *                        of one call.
 * phone_assistant_calls  one row per call the phone assistant answered: the language of the caller,
 *                        the words of the call when the owner keeps them, the summary, the message
 *                        and how the call ended.
 *
 * New tables only. No row of an existing table is read or changed. No secret is kept here: the
 * mark of a sound stream is a hash, never the value.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('phone_assistants')) {
            Schema::create('phone_assistants', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('channel_id')->unique(); // outside_channels.id, the number
                $t->foreignUuid('user_id')->constrained()->cascadeOnDelete(); // the person who set up the number
                $t->boolean('enabled')->default(false);
                $t->string('greeting', 300)->nullable(); // the first words a caller hears
                $t->text('instructions')->nullable(); // how it speaks and what it says, in the owner's words
                $t->text('acts')->nullable(); // JSON: caller kind => list of message|transfer|book
                $t->string('transfer_target', 255)->nullable(); // a number in E.164 form or a sip: address
                $t->string('days', 7)->nullable(); // open days, digits 0 (Sunday) to 6; null is every day
                $t->unsignedSmallInteger('starts_min')->nullable(); // open hours, minutes after midnight in the owner's time zone
                $t->unsignedSmallInteger('ends_min')->nullable();
                $t->string('languages', 120)->nullable(); // JSON list of language codes; the first is the usual one
                $t->string('speech', 8)->default('turns'); // turns: the provider hears and speaks | stream: the box hears and speaks
                $t->string('brain', 8)->default('main'); // main: the owner's assistant service | local: the local model first
                $t->boolean('keep_words')->default(true); // keep the words of each call; the caller is told
                $t->unsignedSmallInteger('max_minutes')->default(5);
                $t->unsignedInteger('minute_price')->nullable(); // what the owner pays for one minute, in ten-thousandths of their currency
                $t->unsignedInteger('cost_limit')->nullable(); // the most one call may cost, in the same unit
                $t->timestampsTz();
                $t->index('user_id');
            });
        }

        if (! Schema::hasTable('phone_assistant_calls')) {
            Schema::create('phone_assistant_calls', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('call_id')->unique(); // telephone_calls.id
                $t->uuid('channel_id');
                $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
                $t->string('caller_kind', 8)->default('unknown'); // unknown | known | vip
                $t->string('language', 12)->nullable();
                $t->unsignedSmallInteger('turns')->default(0);
                $t->text('words')->nullable(); // sealed JSON list of what the caller and the assistant said
                $t->text('summary')->nullable();
                $t->text('message')->nullable(); // the message the caller left for the owner
                $t->string('outcome', 12)->nullable(); // message | transferred | booked | ended | limit | hung_up
                $t->string('stream_mark', 64)->nullable()->unique(); // sha256 of the one-call mark of the sound stream
                $t->unsignedInteger('seconds')->nullable();
                $t->unsignedInteger('cost_estimate')->nullable(); // minutes times the owner's price, never a bill
                $t->timestampTz('started_at')->nullable();
                $t->timestampTz('ended_at')->nullable();
                $t->timestampsTz();
                $t->index(['user_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('phone_assistant_calls');
        Schema::dropIfExists('phone_assistants');
    }
};
