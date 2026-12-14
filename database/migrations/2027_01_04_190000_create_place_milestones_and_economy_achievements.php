<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane milestones (W-0706): two new small tables. No existing table is changed.
 *
 * place_milestones holds the firsts of a place: the first certified election, the first
 * seated legislature, the first budget, the first stipend run, resident levels and so on.
 * A row names a place and a milestone id. It never names a person: there is no user column.
 * parent_jurisdiction_id is copied from the place when the milestone is awarded, so the wall
 * of a parent's child places reads this table alone and never walks the places table.
 *
 * economy_achievements holds the economy firsts of one person (a listing, a trade, an answer
 * to a request for help, a joint ledger, a tax return). These rows stay on this node: the
 * achievements ledger federates and is append-only, and an economy first is private until
 * the person chooses to show it on their profile (shown_on_profile).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('place_milestones')) {
            Schema::create('place_milestones', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('jurisdiction_id');
                $table->uuid('parent_jurisdiction_id')->nullable();
                $table->string('milestone_key', 24);
                $table->timestampTz('earned_at');
                // The institutional row that proved it (an election, a budget, a stipend run).
                $table->string('source_table', 40)->nullable();
                $table->string('source_id', 64)->nullable();
                $table->unsignedBigInteger('audit_seq')->nullable();
                $table->timestampsTz();

                $table->unique(['jurisdiction_id', 'milestone_key'], 'place_milestones_place_key_uq');
                $table->index(['jurisdiction_id', 'earned_at'], 'place_milestones_place_wall_idx');
                $table->index(['parent_jurisdiction_id', 'earned_at'], 'place_milestones_child_wall_idx');
            });
        }

        if (! Schema::hasTable('economy_achievements')) {
            Schema::create('economy_achievements', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('user_id');
                $table->string('award_key', 24);
                $table->timestampTz('earned_at');
                $table->boolean('shown_on_profile')->default(false);
                $table->timestampsTz();

                $table->unique(['user_id', 'award_key'], 'economy_achievements_user_key_uq');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('economy_achievements');
        Schema::dropIfExists('place_milestones');
    }
};
