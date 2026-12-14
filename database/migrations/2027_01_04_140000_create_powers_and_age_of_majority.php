<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * powers-age lane (W-0715, W-0716).
 *
 * constitutional_settings.age_of_majority  The age of consent and majority (Art. V §5). Nullable
 *     with no default, so adding it writes no row and rewrites nothing. A null means the place
 *     inherits the value of the nearest ancestor that sets it, and 18 when none does.
 * household_members.birth_date  Set by the head or the member. It drives the minor mark. The
 *     table holds real households only, so it is small.
 * war_declarations  One row per declaration of war that a chamber adopted (F-LEG-045).
 * military_allocations  One row per military resource allocation (F-LEG-046): the budget line
 *     it drafted and its last day. The sweep reads (status, ends_at).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('constitutional_settings') && ! Schema::hasColumn('constitutional_settings', 'age_of_majority')) {
            Schema::table('constitutional_settings', function (Blueprint $t) {
                $t->smallInteger('age_of_majority')->nullable();
            });
        }
        if (Schema::hasTable('household_members') && ! Schema::hasColumn('household_members', 'birth_date')) {
            Schema::table('household_members', function (Blueprint $t) {
                $t->date('birth_date')->nullable();
            });
        }
        if (! Schema::hasTable('war_declarations')) {
            Schema::create('war_declarations', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('jurisdiction_id');
                $t->uuid('legislature_id');
                $t->uuid('proposal_id');
                $t->uuid('vote_id')->nullable();
                $t->uuid('law_id')->nullable();
                $t->string('title', 200);
                $t->text('statement');
                $t->timestampTz('declared_at');
                $t->timestampsTz();
                $t->index(['jurisdiction_id', 'declared_at']);
            });
        }
        if (! Schema::hasTable('military_allocations')) {
            Schema::create('military_allocations', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('jurisdiction_id');
                $t->uuid('legislature_id');
                $t->uuid('budget_id');
                $t->uuid('budget_line_id');
                $t->uuid('filed_by_member_id')->nullable();
                $t->string('purpose', 255);
                $t->decimal('amount', 18, 2);
                $t->date('ends_on');
                $t->timestampTz('ends_at');
                $t->string('status', 8)->default('open'); // open | ended
                $t->timestampTz('ended_at')->nullable();
                $t->timestampsTz();
                $t->index(['status', 'ends_at']);
                $t->index(['jurisdiction_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('military_allocations');
        Schema::dropIfExists('war_declarations');
        if (Schema::hasTable('household_members') && Schema::hasColumn('household_members', 'birth_date')) {
            Schema::table('household_members', fn (Blueprint $t) => $t->dropColumn('birth_date'));
        }
        if (Schema::hasTable('constitutional_settings') && Schema::hasColumn('constitutional_settings', 'age_of_majority')) {
            Schema::table('constitutional_settings', fn (Blueprint $t) => $t->dropColumn('age_of_majority'));
        }
    }
};
