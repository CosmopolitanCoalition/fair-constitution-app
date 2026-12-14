<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane timers (W-0623): timers and alarms of one person, and each person's ring choices.
 *
 * person_timers holds one row for each timer or alarm. The end time is stored on the node, so a
 * timer survives a reload of a page and a restart of the node. A paused timer has no end time and
 * keeps the seconds that were left. A ringing timer rings again at next_ring_at until the person
 * dismisses it or the ring limit is reached. show_room says the owner lets the shared display of
 * their household show the timer while another person is the active person there.
 *
 * timer_settings holds one row for each person who changed the ring choices. With no row the
 * defaults apply.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('person_timers')) {
            Schema::create('person_timers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id');
                $t->string('kind', 8)->default('timer');
                $t->string('name', 80)->default('');
                $t->unsignedInteger('duration_seconds')->default(0);
                $t->timestampTz('ends_at')->nullable();
                $t->unsignedInteger('remaining_seconds')->nullable();
                $t->string('status', 12)->default('running');
                $t->boolean('show_room')->default(false);
                $t->unsignedSmallInteger('ring_count')->default(0);
                $t->timestampTz('next_ring_at')->nullable();
                $t->timestampTz('rang_at')->nullable();
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
                $t->index(['user_id', 'status'], 'person_timers_user_status_idx');
                $t->index(['status', 'ends_at'], 'person_timers_status_ends_idx');
                $t->index(['status', 'next_ring_at'], 'person_timers_status_ring_idx');
                $t->index('finished_at', 'person_timers_finished_idx');
            });
        }
        if (! Schema::hasTable('timer_settings')) {
            Schema::create('timer_settings', function (Blueprint $t) {
                $t->uuid('user_id')->primary();
                $t->unsignedSmallInteger('repeat_seconds')->default(30);
                $t->unsignedSmallInteger('ring_limit')->default(10);
                $t->boolean('push')->default(true);
                $t->timestampsTz();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('timer_settings');
        Schema::dropIfExists('person_timers');
    }
};
