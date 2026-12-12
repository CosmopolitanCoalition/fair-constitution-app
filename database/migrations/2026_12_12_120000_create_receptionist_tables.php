<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The receptionist: what a phone or chat agent may offer callers for one person.
 * An appointment type names a kind of booking and its length. The profile holds the rules.
 * Slots come from the person's availability windows and calendar, so no second schedule exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointment_types', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $t->string('slug', 40);
            $t->string('name', 120);
            $t->unsignedSmallInteger('minutes')->default(30);
            $t->string('description', 300)->nullable();
            $t->boolean('active')->default(true);
            $t->timestampsTz();
            $t->unique(['user_id', 'slug']);
        });

        Schema::create('receptionist_profiles', function (Blueprint $t) {
            $t->uuid('user_id')->primary();
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->boolean('enabled')->default(false);
            $t->string('greeting', 300)->nullable();
            $t->boolean('allow_unknown')->default(true);
            $t->boolean('confirm_by_text')->default(true);
            $t->unsignedSmallInteger('notice_hours')->default(2);
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receptionist_profiles');
        Schema::dropIfExists('appointment_types');
    }
};
