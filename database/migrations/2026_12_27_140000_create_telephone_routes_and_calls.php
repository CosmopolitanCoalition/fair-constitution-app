<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Calls and texts through Twilio (W-0622), on the telephone channels of W-0547.
 *
 * telephone_routes  the owner's rules for an incoming call on one number: ring my devices, forward
 *                   to a second number, send to a PBX address, or voicemail. A rule may hold days
 *                   and hours. The first rule that matches the moment of the call is used.
 * telephone_calls   one row per incoming call: the rule that was used, how it ended, and the
 *                   voicemail recording that is stored for the owner only.
 *
 * A text and an outgoing call stay in outside_messages. No secret is kept in these tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('telephone_routes')) {
            Schema::create('telephone_routes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                if (Schema::hasTable('outside_channels')) {
                    $t->foreignUuid('channel_id')->constrained('outside_channels')->cascadeOnDelete();
                } else {
                    $t->uuid('channel_id');
                }
                $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
                $t->unsignedSmallInteger('position')->default(0);
                $t->string('action', 12); // devices|forward|pbx|voicemail
                $t->string('target', 255)->nullable(); // forward: a number in E.164 form; pbx: a sip: address
                $t->string('days', 7)->nullable(); // digits 0 (Sunday) to 6 (Saturday); null is every day
                $t->unsignedSmallInteger('starts_min')->nullable(); // minutes after midnight in the owner's time zone
                $t->unsignedSmallInteger('ends_min')->nullable();
                $t->unsignedSmallInteger('ring_seconds')->default(20);
                $t->boolean('voicemail_after')->default(true); // no answer: the caller may leave a voicemail
                $t->boolean('enabled')->default(true);
                $t->timestampsTz();
                $t->index(['channel_id', 'position']);
            });
        }

        if (! Schema::hasTable('telephone_calls')) {
            Schema::create('telephone_calls', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('channel_id');
                $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
                $t->uuid('thread_id')->nullable(); // null when the caller's number was hidden
                $t->uuid('message_id')->nullable(); // the call's row in outside_messages
                $t->string('direction', 3)->default('in');
                $t->string('external_id', 64)->nullable(); // the provider's id of the call
                $t->string('remote', 40)->nullable(); // the caller's number, null when hidden
                $t->string('route_action', 12)->nullable();
                $t->text('route_targets')->nullable(); // JSON list of the numbers and addresses that rang
                $t->unsignedSmallInteger('ring_seconds')->default(20);
                $t->boolean('voicemail_after')->default(true);
                $t->unsignedSmallInteger('stage')->default(0); // which group of targets is ringing
                // ringing -> answered | missed | recording -> voicemail
                $t->string('status', 16)->default('ringing');
                $t->unsignedInteger('duration_seconds')->nullable(); // as the provider reported it
                $t->string('recording_path', 255)->nullable(); // on the private disk, read by the owner only
                $t->unsignedInteger('recording_seconds')->nullable();
                $t->timestampTz('ended_at')->nullable();
                $t->timestampsTz();
                $t->unique(['channel_id', 'external_id'], 'telephone_calls_external_unique');
                $t->index(['user_id', 'created_at']);
                $t->index('message_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('telephone_calls');
        Schema::dropIfExists('telephone_routes');
    }
};
