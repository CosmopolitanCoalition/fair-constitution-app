<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Schema;

/**
 * The sqlite fixture tables that tie a member to a unit: districts, the places
 * of each district, the races and the Type B panel places. Only the columns
 * RepresentativesResolver reads. The members table itself stays the test's own.
 */
trait RepresentationTables
{
    protected function makeRepresentationTables(): void
    {
        foreach (['legislature_districts', 'legislature_district_jurisdictions', 'election_races', 'legislature_type_b_panel_jurisdictions'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('legislature_districts', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id')->index();
            $t->uuid('jurisdiction_id')->nullable();
            $t->integer('district_number')->default(1);
            $t->integer('seats')->default(5);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislature_district_jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('district_id')->index();
            $t->uuid('jurisdiction_id')->nullable()->index();
            $t->uuid('subdivision_id')->nullable();
        });
        Schema::create('election_races', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('election_id')->nullable();
            $t->uuid('district_id')->nullable();
            $t->uuid('type_b_panel_id')->nullable();
            $t->uuid('jurisdiction_id');
            $t->string('seat_kind')->default('type_a');
            $t->integer('seats')->default(5);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislature_type_b_panel_jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('panel_id')->index();
            $t->uuid('grouping_id')->nullable();
            $t->uuid('jurisdiction_id')->index();
        });
    }
}
