<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The geography lock of the setup flow (W-0611).
 *
 * geography_lock_events: one row per act. A lock row records that the node operator agreed the
 * geography; a lift row records that an operator opened it again. The newest row is the current
 * state. Rows are never changed or deleted, so the history of who locked and who lifted, and when,
 * stays readable. The snapshot holds the cheap summary of the geography at the moment of the act.
 * The lock is a fact of the setup flow only. The geodata and districting engines do not read it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('geography_lock_events')) {
            Schema::create('geography_lock_events', function (Blueprint $t) {
                $t->uuid('id')->primary();
                // The order of the acts. Two acts in the same second still read in the right order.
                $t->unsignedBigInteger('seq')->unique();
                $t->string('action', 8);
                $t->uuid('actor_user_id')->nullable();
                $t->string('actor_name', 255)->nullable();
                $t->text('note')->nullable();
                $t->json('snapshot')->nullable();
                $t->timestampTz('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('geography_lock_events');
    }
};
