<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane join (W-0780, design S2.7): what a new organization will do with money.
 *
 * The setup card 'Start an organization' asks one question after the name and the type: collect
 * dues, post jobs, sell goods or services, issue shares, take payments from outside, or none yet.
 * One row holds the answer of one person for one organization. organization_id is empty while the
 * organization cannot be registered yet (the person has no home place); the row then keeps the
 * name and the type, so the Finish card can start it later. Each chosen tile opens later from a
 * Finish card for the organization. No money moves here.
 *
 * Nothing references this table; it references users and organizations by id only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organization_money_plans')) {
            return;
        }
        Schema::create('organization_money_plans', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('organization_id')->nullable();
            $t->string('name', 160);
            $t->string('type', 32);
            $t->text('tiles'); // JSON list of tile names
            $t->string('status', 16)->default('planned'); // planned | started
            $t->timestampsTz();
            $t->index('user_id', 'organization_money_plans_user_index');
            $t->index('organization_id', 'organization_money_plans_org_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_money_plans');
    }
};
