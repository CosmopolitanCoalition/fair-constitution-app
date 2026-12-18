<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The network check of the reach page (lane S2, wn-reach-check). One row per run: who started it,
 * where it is, the result of each check as the queue writes it, and the verdict at the end.
 * No address of a person is kept here. The addresses are the box's own.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('node_network_checks')) {
            return;
        }
        Schema::create('node_network_checks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('started_by')->nullable();
            $t->string('status', 16)->default('queued'); // queued|running|done|failed
            $t->text('checks')->nullable();  // JSON list of {id, state, reason, params}
            $t->text('verdict')->nullable(); // JSON {way, reason, steps, router}
            $t->timestampTz('started_at')->nullable();
            $t->timestampTz('finished_at')->nullable();
            $t->timestampsTz();
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('node_network_checks');
    }
};
