<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The relocation rule of residency (ResidencyService::declare, WF-CIV-03): a person with a home
 * (an ACTIVE claim) who declares a new home keeps the old one ACTIVE while the new claim waits for
 * its check-in days, so no right ever gaps. The baseline index `residency_claims_one_open_per_user`
 * allowed one open claim per person in total, ACTIVE included, so every such declaration failed on
 * PostgreSQL with a duplicate key (found by `flows:prove-practice` on a big box, 2026-12-19).
 *
 * It is replaced by two rules that say what the service does:
 *   residency_claims_one_pending_per_user  one claim waiting for confirmation per person
 *   residency_claims_one_active_per_user   one confirmed home per person
 * Nothing on a box can break them: the old rule was stricter than both.
 *
 * Concurrent builds, outside a transaction, under a lock time limit; rerunnable (an INVALID index
 * left by a cancelled build is dropped and built again).
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement("SET lock_timeout = '10s'");
        $this->dropInvalid('residency_claims_one_pending_per_user');
        DB::statement("CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS residency_claims_one_pending_per_user ON residency_claims (user_id) WHERE status IN ('declared', 'ping_monitoring', 'threshold_met', 'verified') AND deleted_at IS NULL");
        $this->dropInvalid('residency_claims_one_active_per_user');
        DB::statement("CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS residency_claims_one_active_per_user ON residency_claims (user_id) WHERE status = 'active' AND deleted_at IS NULL");
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS residency_claims_one_open_per_user');
        DB::statement('RESET lock_timeout');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        // Back to the baseline rule. It fails while a person holds a home and a waiting claim.
        DB::statement("CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS residency_claims_one_open_per_user ON residency_claims (user_id) WHERE status NOT IN ('superseded', 'lapsed') AND deleted_at IS NULL");
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS residency_claims_one_pending_per_user');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS residency_claims_one_active_per_user');
    }

    private function dropInvalid(string $name): void
    {
        $index = DB::selectOne('SELECT indisvalid FROM pg_index WHERE indexrelid = to_regclass(?)', [$name]);
        if ($index !== null && ! $index->indisvalid) {
            if (DB::selectOne('SELECT pid FROM pg_stat_progress_create_index WHERE index_relid = to_regclass(?)', [$name])) {
                throw new RuntimeException("Index {$name} is being built by another session. Wait for that build, then run again.");
            }
            DB::statement('DROP INDEX CONCURRENTLY '.$name);
        }
    }
};
