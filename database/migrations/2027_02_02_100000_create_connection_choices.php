<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-1108: what a person answered for a connection the setup offers, and the step a phone opens.
 *
 * connection_choices: one row for each person, owner and service that the person put off ("later",
 * with the time of the reminder and the task that carries it) or refused ("no"). A connection that
 * is made has no row here: the saved connection itself says so.
 * connection_phone_steps: one short-lived, single-use link that opens one connection step on a phone.
 * Only the hash of the link is kept. New tables only; no row of another table changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('connection_choices')) {
            Schema::create('connection_choices', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
                $t->string('owner_type', 14); // user | household | organization
                $t->uuid('owner_id');
                $t->string('service', 24);
                $t->string('choice', 8); // later | no
                $t->string('when_word', 10)->nullable(); // tonight | tomorrow | weekend | week | date
                $t->timestampTz('remind_at')->nullable();
                $t->uuid('task_id')->nullable(); // personal_tasks.id, the reminder
                $t->timestampsTz();
                $t->unique(['user_id', 'owner_type', 'owner_id', 'service'], 'connection_choices_one');
            });
        }
        if (! Schema::hasTable('connection_phone_steps')) {
            Schema::create('connection_phone_steps', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
                $t->char('link_hash', 64)->unique(); // SHA-256 of the link. The link itself is never kept.
                $t->string('owner_type', 14);
                $t->uuid('owner_id');
                $t->string('service', 24);
                $t->timestampTz('expires_at');
                $t->timestampTz('opened_at')->nullable(); // the phone used the link. It works one time.
                $t->timestampTz('closed_at')->nullable(); // the phone left the step, or the screen saw it done
                $t->timestampsTz();
                $t->index(['user_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('connection_phone_steps');
        Schema::dropIfExists('connection_choices');
    }
};
