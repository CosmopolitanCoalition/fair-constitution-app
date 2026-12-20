<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operator ruling of 2026-12-19, night (rubric box-settings-constitutional): institutions start at
 * once and scale with the real population; branches come online at population breakpoints.
 *
 *   constitutional_settings   six amendable settings, empty by design (a place inherits; the
 *                             defaults are in InstitutionBreakpoints): breakpoint_committees,
 *                             breakpoint_executive, breakpoint_court, breakpoint_departments,
 *                             breakpoint_election_board, election_board_min_members.
 *   institution_openings      one row for each institution of a place that opened: the cause
 *                             (the population or an act), the count of confirmed residents, the
 *                             setting and its value (new table).
 *
 * THE COST, stated for a table of 3 million rows. No row of an existing table is read or written.
 * Each ADD COLUMN is nullable with no default, a change of the catalogue only. The new table is
 * empty. A place that is already started gets its openings from the clock
 * (EvaluateInstitutionBreakpointsJob), a bounded chunk of started places at each sweep, not here.
 * Every step may run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('constitutional_settings') && ! Schema::hasColumn('constitutional_settings', 'breakpoint_executive')) {
            Schema::table('constitutional_settings', function (Blueprint $table) {
                $table->integer('breakpoint_committees')->nullable();
                $table->integer('breakpoint_executive')->nullable();
                $table->integer('breakpoint_court')->nullable();
                $table->integer('breakpoint_departments')->nullable();
                $table->integer('breakpoint_election_board')->nullable();
                $table->smallInteger('election_board_min_members')->nullable();
            });
        }

        if (! Schema::hasTable('institution_openings')) {
            Schema::create('institution_openings', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('jurisdiction_id');
                $table->string('institution', 24);
                $table->string('cause', 16);
                $table->integer('residents');
                $table->string('setting_key', 48)->nullable();
                $table->integer('breakpoint')->nullable();
                $table->integer('open_seats')->nullable();
                $table->string('subject_type', 32)->nullable();
                $table->uuid('subject_id')->nullable();
                $table->text('note')->nullable();
                $table->timestampTz('opened_at');
                $table->timestampTz('created_at')->nullable();
                $table->timestampTz('updated_at')->nullable();
                $table->unique(['jurisdiction_id', 'institution'], 'institution_openings_one_each');
            });
        }
    }

    public function down(): void
    {
        // The openings are part of the record. They stay.
    }
};
