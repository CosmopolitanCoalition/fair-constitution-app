<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane exec-articles (W-0714): proposals to add, amend or repeal an additional
 * article of a jurisdiction.
 *
 * An adopted article is a law of kind constitutional_article. Its text and
 * every amendment live in law_versions, so the full history is kept. This
 * table holds the proposal: who made it, the text, and which vote decides it.
 * With constituent jurisdictions the vote is a multi_jurisdiction_votes row of
 * kind additional_articles. Without constituents it is a chamber vote at the
 * legislature's supermajority (a chamber_vote_proposals row).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('article_proposals')) {
            return;
        }

        Schema::create('article_proposals', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('legislature_id');
            $t->uuid('proposed_by_member_id')->nullable();
            // add, amend or repeal.
            $t->string('action', 8);
            // The article (a laws row). Set for amend and repeal; set for add once adopted.
            $t->uuid('law_id')->nullable();
            $t->string('title', 255)->nullable();
            $t->text('body')->nullable();
            // Settings the article states, as JSON. They are checked against the
            // hard rules. They are not applied: settings change through a setting bill.
            $t->text('provisions')->nullable();
            // constituents or chamber.
            $t->string('path', 12);
            $t->uuid('process_id')->nullable();
            $t->uuid('chamber_proposal_id')->nullable();
            $t->uuid('vote_id')->nullable();
            // open, adopted or rejected.
            $t->string('status', 12)->default('open');
            $t->unsignedSmallInteger('result_version_no')->nullable();
            $t->timestampTz('decided_at')->nullable();
            $t->timestampsTz();
            $t->index(['jurisdiction_id', 'created_at']);
            $t->index('process_id');
            $t->index('chamber_proposal_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('article_proposals');
    }
};
