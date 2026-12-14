<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lane districts-read (W-0670). Two covering indexes for the parent lookups the districts
 * map page makes. Both are partial (live rows only) and hold the columns the page reads,
 * so Postgres answers from the index and never visits the wide jurisdiction row on the
 * slow disk.
 *
 * jurisdictions_live_parent_page_idx  (parent_id) INCLUDE (id, name, slug, adm_level,
 *     population, iso_code). Serves the list of a scope's children ("WHERE j.parent_id =
 *     :scope_id AND j.deleted_at IS NULL" in LegislatureController::districts and
 *     districtsAt) and the child counts ("SELECT COUNT(*) ... WHERE parent_id = ...").
 *     The existing jurisdictions_parent_pop_idx holds population only, so the name, slug
 *     and level of each child still came from the table row.
 * jurisdictions_live_id_parent_idx  (id) INCLUDE (parent_id). Serves the upward climbs
 *     ("WHERE id IN (...) AND deleted_at IS NULL" reading id and parent_id) in
 *     App\Support\DistrictChildSeats and App\Support\DistrictsAtReader. The primary key
 *     index holds no parent_id, so each step of a climb read the table row.
 *
 * Built CONCURRENTLY outside a transaction, so a live box keeps serving. Postgres only:
 * the sqlite test fixture has no such table shape to index.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS jurisdictions_live_parent_page_idx
                       ON jurisdictions (parent_id) INCLUDE (id, name, slug, adm_level, population, iso_code)
                       WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS jurisdictions_live_id_parent_idx
                       ON jurisdictions (id) INCLUDE (parent_id)
                       WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS jurisdictions_live_parent_page_idx');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS jurisdictions_live_id_parent_idx');
    }
};
