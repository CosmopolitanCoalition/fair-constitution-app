<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-0717: the next district map of a legislature.
 *
 * legislature_next_maps  one row for each pick. A census year that is loaded makes a row
 *   (source census_rule). The draft map derived after it becomes the map of the row. A
 *   recorded legislative act that names a map makes a row of source legislative_act, and
 *   that row wins. The map of the row becomes the active map when the term ends
 *   (status applied). The table legislature_district_maps is not changed.
 *
 * No row of an existing table is read or written here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('legislature_next_maps')) {
            return;
        }

        Schema::create('legislature_next_maps', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('map_id')->nullable();
            $t->integer('census_year')->nullable();
            $t->string('source', 24); // census_rule | legislative_act
            $t->uuid('law_id')->nullable();
            $t->string('status', 12)->default('waiting'); // waiting | marked | applied | replaced
            $t->timestampTz('marked_at')->nullable();
            $t->timestampTz('applied_at')->nullable();
            $t->integer('applied_term_number')->nullable();
            $t->timestampsTz();
            $t->index(['legislature_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legislature_next_maps');
    }
};
