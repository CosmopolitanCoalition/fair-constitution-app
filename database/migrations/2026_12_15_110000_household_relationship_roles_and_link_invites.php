<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two additions to households. A membership records whether the person is a minor. An invite link
 * for a person with no account yet keeps the name, the email, the role and the relationship the
 * head chose, beside the one-time invite that carries the link.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('household_members')) {
            return;
        }
        if (! Schema::hasColumn('household_members', 'is_minor')) {
            Schema::table('household_members', function (Blueprint $t) {
                $t->boolean('is_minor')->default(false);
            });
            // A member with the child role is a minor. The table holds real households only, so it is small.
            DB::table('household_members')->where('role', 'child')->update(['is_minor' => true]);
        }
        if (! Schema::hasTable('household_link_invites')) {
            Schema::create('household_link_invites', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
                $t->uuid('invite_id')->unique(); // the row in invites that carries the link code
                $t->string('name', 120);
                $t->string('email', 255);
                $t->string('role', 8)->default('adult'); // adult | child | guest
                $t->string('relationship', 60)->nullable();
                $t->boolean('is_minor')->default(false);
                $t->string('status', 10)->default('pending'); // pending | joined | cancelled
                $t->uuid('invited_by');
                $t->uuid('joined_user_id')->nullable();
                $t->timestampTz('expires_at');
                $t->timestampsTz();
                $t->index(['household_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('household_link_invites');
        if (Schema::hasTable('household_members') && Schema::hasColumn('household_members', 'is_minor')) {
            Schema::table('household_members', fn (Blueprint $t) => $t->dropColumn('is_minor'));
        }
    }
};
