<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane org-proceedings (W-0699). The own proceedings of an organization or a household: motions and
 * the vote of each member, recorded meetings with minutes, and internal disputes heard by members.
 * body_type is 'organization' or 'household'; body_id is the id of that row.
 *
 * body_proceeding_rules holds the decision rule and the public choice of a household. An organization
 * keeps both on organizations.settings, changed through its settings act (F-ORG-001).
 *
 * These tables are new and small. No large table is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('body_proceeding_rules')) {
            Schema::create('body_proceeding_rules', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('body_type', 16);
                $t->uuid('body_id');
                $t->string('motion_rule', 16)->default('majority'); // majority | supermajority | unanimity
                $t->boolean('is_public')->default(false);
                $t->uuid('changed_by')->nullable();
                $t->timestampsTz();
                $t->unique(['body_type', 'body_id']);
            });
        }
        if (! Schema::hasTable('body_meetings')) {
            Schema::create('body_meetings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('body_type', 16);
                $t->uuid('body_id');
                $t->string('title', 160);
                $t->text('agenda')->nullable(); // JSON list of agenda lines
                $t->uuid('opened_by');
                $t->timestampTz('opened_at');
                $t->uuid('closed_by')->nullable();
                $t->timestampTz('closed_at')->nullable();
                $t->string('status', 12)->default('open'); // open | adjourned
                $t->text('minutes')->nullable();
                $t->timestampsTz();
                $t->index(['body_type', 'body_id', 'opened_at']);
            });
        }
        if (! Schema::hasTable('body_motions')) {
            Schema::create('body_motions', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('body_type', 16);
                $t->uuid('body_id');
                $t->uuid('meeting_id')->nullable()->index();
                $t->text('text');
                $t->uuid('proposed_by');
                $t->string('rule', 16);
                $t->text('voters'); // JSON list of the user ids who may vote, fixed when the motion opens
                $t->unsignedInteger('serving');
                $t->unsignedInteger('quorum_required');
                $t->unsignedInteger('required_yes');
                $t->unsignedInteger('yes')->default(0);
                $t->unsignedInteger('no')->default(0);
                $t->unsignedInteger('abstain')->default(0);
                $t->string('status', 12)->default('open'); // open | adopted | failed | withdrawn
                $t->text('why')->nullable();
                $t->timestampTz('opened_at');
                // Ruling vote-closing-committee-board (2026-12-19, night): every vote has a closing time.
                // A box that made the table before that rule gets the column from 2027_01_18_100000.
                $t->timestampTz('closes_at')->nullable();
                $t->timestampTz('decided_at')->nullable();
                $t->timestampsTz();
                $t->index(['body_type', 'body_id', 'opened_at']);
            });
        }
        if (! Schema::hasTable('body_motion_votes')) {
            Schema::create('body_motion_votes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('motion_id');
                $t->uuid('user_id');
                $t->string('value', 8); // yes | no | abstain
                $t->timestampTz('cast_at');
                $t->unique(['motion_id', 'user_id']);
            });
        }
        if (! Schema::hasTable('body_cases')) {
            Schema::create('body_cases', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('body_type', 16);
                $t->uuid('body_id');
                $t->string('title', 160);
                $t->text('statement');
                $t->uuid('filed_by');
                $t->uuid('against_user_id')->nullable();
                $t->text('hearers')->nullable(); // JSON list of the user ids the body named to hear it
                $t->uuid('hearers_named_by')->nullable();
                $t->string('status', 12)->default('filed'); // filed | hearing | decided
                $t->text('outcome')->nullable();
                $t->uuid('decided_by')->nullable();
                $t->timestampTz('decided_at')->nullable();
                $t->timestampsTz();
                $t->index(['body_type', 'body_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        foreach (['body_cases', 'body_motion_votes', 'body_motions', 'body_meetings', 'body_proceeding_rules'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
