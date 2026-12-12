<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Households. A household is private: a name and its members, each with a role and a relationship.
 * A calendar, a task list or a note can belong to a household; every active member then reads it.
 * organization_id is set when the household registers with a community and becomes a formal organization.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('households', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 120);
            $t->foreignUuid('created_by')->constrained('users')->cascadeOnDelete();
            $t->uuid('organization_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('household_members', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('role', 8)->default('adult'); // head | adult | child | guest
            $t->string('relationship', 60)->nullable(); // partner, parent, friend, any words
            $t->string('status', 8)->default('invited'); // invited | active | left
            $t->uuid('invited_by')->nullable();
            $t->timestampTz('joined_at')->nullable();
            $t->timestampsTz();
            $t->unique(['household_id', 'user_id']);
            $t->index(['user_id', 'status']);
        });
        foreach (['personal_calendars', 'task_projects', 'personal_notes'] as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'household_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->uuid('household_id')->nullable()->index();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['personal_calendars', 'task_projects', 'personal_notes'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('household_id'));
        }
        Schema::dropIfExists('household_members');
        Schema::dropIfExists('households');
    }
};
