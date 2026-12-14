<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * household-of-one lane (W-0491): the home household of each person.
 *
 * One row per person who has one. The person is the key, so two requests that meet can write only
 * one row, and the second one reads the first. A person gets the row at their first sign-in or
 * first household read, never from this migration: no pass over the people table runs here.
 * kept_at records that the person chose to keep their household of one after joining another.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('households') || Schema::hasTable('household_homes')) {
            return;
        }
        Schema::create('household_homes', function (Blueprint $t) {
            $t->uuid('user_id')->primary();
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->uuid('household_id')->index();
            $t->timestampTz('kept_at')->nullable();
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('household_homes');
    }
};
