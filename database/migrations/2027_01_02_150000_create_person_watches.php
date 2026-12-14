<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane watches (W-0737): the watches of one person.
 *
 * A watch is made by words such as "tell me if WAN latency goes above 80 ms" or "tell me when the
 * front door opens". It names a source (a measure of a connected monitoring service, a device or
 * sensor through Home Assistant, a timer, or a calendar event), a condition, an optional end time and
 * a priority. The node checks it itself. Nothing is written into the outside service. When the
 * condition is met the watch raises one signal through the notifier and ends, unless the person said
 * "every time".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('person_watches')) {
            return;
        }
        Schema::create('person_watches', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            // The short name the person uses for it, for example "WAN latency" or "Front door".
            $t->string('name', 120);
            // monitor, device, timer or calendar.
            $t->string('source_kind', 12);
            // The connection the source is read through, for example zabbix or home_assistant. Null for a timer or an event.
            $t->string('source_provider', 24)->nullable();
            // The item id, the entity id, the timer id or the event id.
            $t->string('source_ref', 200);
            // above, below, becomes, changes, ends (a timer) or starts (an event).
            $t->string('condition', 12);
            $t->decimal('threshold', 18, 6)->nullable();
            // The unit the person said, for example ms. Readings are said in it.
            $t->string('unit', 16)->nullable();
            // A reading of the source times this scale is in the person's unit.
            $t->decimal('scale', 20, 10)->default(1);
            // The states that count as met, as a JSON list, for a becomes condition. The baseline for a changes condition.
            $t->text('states')->nullable();
            // The state word the person said, for example "open".
            $t->string('state_word', 40)->nullable();
            // The condition must hold this many seconds before the signal. Zero means at once.
            $t->unsignedInteger('hold_seconds')->default(0);
            // For an event: the signal comes this many seconds before it starts.
            $t->unsignedInteger('lead_seconds')->default(0);
            $t->boolean('every_time')->default(false);
            // A signal goes only while the watch is armed. It arms again when the condition stops being met.
            $t->boolean('armed')->default(true);
            $t->unsignedSmallInteger('priority')->default(2);
            $t->timestampTz('ends_at')->nullable();
            // active, done, cancelled, expired or gone.
            $t->string('status', 12)->default('active');
            $t->string('last_value', 120)->nullable();
            $t->timestampTz('met_since')->nullable();
            $t->timestampTz('next_check_at')->nullable();
            $t->timestampTz('last_checked_at')->nullable();
            $t->unsignedInteger('fired_count')->default(0);
            $t->timestampTz('fired_at')->nullable();
            $t->string('ended_reason', 160)->nullable();
            $t->timestampTz('ended_at')->nullable();
            $t->timestampsTz();
            $t->index(['user_id', 'status'], 'person_watches_user_status_idx');
            $t->index(['status', 'next_check_at'], 'person_watches_status_next_idx');
            $t->index(['source_kind', 'source_ref', 'status'], 'person_watches_source_idx');
            $t->index('ended_at', 'person_watches_ended_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('person_watches');
    }
};
