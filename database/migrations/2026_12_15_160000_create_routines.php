<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Routines: a named list of steps a person owns, and a record of each run.
 * A routine may carry the words that start it and a time of day. The day of the last
 * scheduled run is kept on the routine, so one day never runs it twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('routines')) {
            Schema::create('routines', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
                $t->string('name', 80);
                $t->string('phrase', 80)->nullable(); // words that start it, lower case, no punctuation
                $t->json('steps'); // list of {kind, text}
                $t->string('run_at', 5)->nullable(); // "07:30" in the owner's time zone
                $t->string('days', 20)->nullable(); // "1,2,3,4,5" with Monday as 1; empty means every day
                $t->boolean('enabled')->default(true);
                $t->string('last_run_on', 10)->nullable(); // the owner's local day of the last scheduled run
                $t->timestampTz('last_run_at')->nullable();
                $t->timestampsTz();
                $t->softDeletesTz();
                $t->index('user_id');
                $t->index(['enabled', 'run_at']);
            });
        }
        if (! Schema::hasTable('routine_runs')) {
            Schema::create('routine_runs', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('routine_id')->constrained('routines')->cascadeOnDelete();
                $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
                $t->string('via', 12); // voice|button|schedule
                $t->text('said');
                $t->timestampTz('spoken_at')->nullable(); // when the room read a scheduled run aloud
                $t->timestampTz('created_at');
                $t->index(['user_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('routine_runs');
        Schema::dropIfExists('routines');
    }
};
