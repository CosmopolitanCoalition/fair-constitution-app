<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane S1 (first-start engine): one row per first-start run. The box run (holder 'box') holds the
 * answers given before any person exists. A person run (holder 'person:<user id>') holds one
 * person's answers. The position ("at") lets a reload or a power cut resume at the same step.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('first_start_runs')) {
            return;
        }
        Schema::create('first_start_runs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('holder', 60)->unique();
            $t->uuid('user_id')->nullable()->index();
            $t->string('mode', 10);
            $t->string('at', 40)->nullable();
            $t->jsonb('answers')->nullable();
            $t->timestampTz('finished_at')->nullable();
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('first_start_runs');
    }
};
