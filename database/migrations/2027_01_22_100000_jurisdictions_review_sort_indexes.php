<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * W-1083: the geodata review table sorts on the server.
 *
 * Three review kinds page the jurisdictions 50 rows at a time: orphans, the parent audit and the
 * population audit (DataReviewService::REVIEW_SORTS). Each sorts by name, ISO code or level. Each
 * index below starts with the filter column of its kind and then one sort column, and ends with
 * the tie column id. A page in that order reads the index in order and stops after the page. A
 * page sorted by two columns reads the first column from the index; PostgreSQL sorts the rows
 * that share a value of the first column (incremental sort), not the whole kind.
 *
 * The partial predicate of each index is the WHERE of its kind, so the planner can use it.
 *
 * Built CONCURRENTLY, one index per statement, outside a transaction: a box stays usable during
 * the build, and a stop costs one index. A stopped concurrent build leaves an invalid index of the
 * same name; it is dropped before the build of that name runs again. No row of jurisdictions
 * changes. PostgreSQL only: the sqlite fixture takes no index.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** @return array<string, string> name => columns and predicate */
    private function indexes(): array
    {
        $orphan = 'WHERE deleted_at IS NULL AND parent_id IS NULL AND adm_level > 0';
        $parent = 'WHERE deleted_at IS NULL AND adm_level > 0';
        $population = 'WHERE deleted_at IS NULL';

        return [
            'jurisdictions_review_orphan_level_idx' => "(adm_level, iso_code, name, id) $orphan",
            'jurisdictions_review_orphan_iso_idx' => "(iso_code, name, id) $orphan",
            'jurisdictions_review_orphan_name_idx' => "(name, id) $orphan",
            'jurisdictions_review_parent_level_idx' => "(parent_assigned_via, adm_level, iso_code, name, id) $parent",
            'jurisdictions_review_parent_iso_idx' => "(parent_assigned_via, iso_code, name, id) $parent",
            'jurisdictions_review_parent_name_idx' => "(parent_assigned_via, name, id) $parent",
            'jurisdictions_review_population_level_idx' => "(population_assigned_via, adm_level, iso_code, name, id) $population",
            'jurisdictions_review_population_iso_idx' => "(population_assigned_via, iso_code, name, id) $population",
            'jurisdictions_review_population_name_idx' => "(population_assigned_via, name, id) $population",
        ];
    }

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach ($this->indexes() as $name => $definition) {
            $invalid = DB::scalar(
                'SELECT NOT i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ?',
                [$name]
            );
            if ($invalid) {
                DB::statement("DROP INDEX CONCURRENTLY IF EXISTS $name");
            }
            DB::statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS $name ON jurisdictions $definition");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (array_keys($this->indexes()) as $name) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS $name");
        }
    }
};
