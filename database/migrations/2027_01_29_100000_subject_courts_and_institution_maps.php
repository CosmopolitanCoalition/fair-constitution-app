<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-0711 (operator ruling, rubric subject-courts = A: keep; "a map is a general feature").
 *
 * 1. judiciaries.subject. Empty: the general court of the place. Set: a court for one subject.
 *    No existing row is written: the column has no default, and every court of today is general.
 * 2. The rule "one live court for each place" (judiciaries_jurisdiction_live_uq) becomes two rules:
 *    one live general court for each place, and one working court for each subject of a place.
 *    The new rules are made before the old one is dropped, so there is no moment with no rule.
 * 3. institution_maps, institution_map_areas and institution_map_places: a map that a legislature,
 *    a court, a municipal area of a place, or an organization holds, with its purpose. A map groups
 *    whole places. It holds no geometry, and it is apart from the maps of the election districts.
 * 4. The chamber proposal kind institution_map. Postgres only: the installed rule is kept and widened.
 */
return new class extends Migration
{
    private const KIND_RULE = 'chamber_vote_proposals_kind_check';

    public function up(): void
    {
        if (Schema::hasTable('judiciaries')) {
            if (! Schema::hasColumn('judiciaries', 'subject')) {
                Schema::table('judiciaries', function (Blueprint $t) {
                    $t->string('subject', 64)->nullable();
                });
            }
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS judiciaries_one_general_uq ON judiciaries (jurisdiction_id) WHERE deleted_at IS NULL AND subject IS NULL');
            DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS judiciaries_one_per_subject_uq ON judiciaries (jurisdiction_id, lower(subject)) WHERE deleted_at IS NULL AND subject IS NOT NULL AND status <> 'dissolved'");
            // Replaced by the two rules above.
            DB::statement('DROP INDEX IF EXISTS judiciaries_jurisdiction_live_uq');
        }

        if (! Schema::hasTable('institution_maps')) {
            Schema::create('institution_maps', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('holder_type', 16);
                $t->uuid('holder_id');
                $t->uuid('jurisdiction_id')->nullable(); // the place whose legislature decides; empty for an organization
                $t->string('purpose', 120);
                $t->string('name', 160);
                $t->text('description')->nullable();
                $t->string('status', 16)->default('proposed');
                $t->uuid('vote_id')->nullable();
                $t->uuid('created_by_user_id')->nullable();
                $t->timestampTz('adopted_at')->nullable();
                $t->timestampTz('archived_at')->nullable();
                $t->timestampsTz();
                $t->index(['holder_type', 'holder_id', 'status']);
            });
            DB::statement("CREATE UNIQUE INDEX institution_maps_one_active_uq ON institution_maps (holder_type, holder_id, lower(purpose)) WHERE status = 'active'");
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("ALTER TABLE institution_maps ADD CONSTRAINT institution_maps_holder_check CHECK (holder_type IN ('legislature', 'judiciary', 'place', 'organization'))");
                DB::statement("ALTER TABLE institution_maps ADD CONSTRAINT institution_maps_status_check CHECK (status IN ('proposed', 'active', 'archived', 'rejected'))");
            }
        }
        if (! Schema::hasTable('institution_map_areas')) {
            Schema::create('institution_map_areas', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('map_id')->constrained('institution_maps')->cascadeOnDelete();
                $t->string('name', 160);
                $t->smallInteger('position');
                $t->unique(['map_id', 'position']);
            });
        }
        if (! Schema::hasTable('institution_map_places')) {
            Schema::create('institution_map_places', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('map_id')->constrained('institution_maps')->cascadeOnDelete();
                $t->foreignUuid('area_id')->constrained('institution_map_areas')->cascadeOnDelete();
                $t->uuid('jurisdiction_id');
                $t->unique(['map_id', 'jurisdiction_id']);
                $t->index('area_id');
                $t->index('jurisdiction_id');
            });
        }

        if (DB::getDriverName() !== 'pgsql' || ! Schema::hasTable('chamber_vote_proposals')) {
            return;
        }
        $old = DB::selectOne("SELECT pg_get_expr(conbin, conrelid) AS expression FROM pg_constraint
            WHERE conrelid = 'chamber_vote_proposals'::regclass AND conname = ?", [self::KIND_RULE]);
        if ($old !== null && ! str_contains($old->expression, 'institution_map')) {
            DB::statement('ALTER TABLE chamber_vote_proposals DROP CONSTRAINT '.self::KIND_RULE);
            DB::statement('ALTER TABLE chamber_vote_proposals ADD CONSTRAINT '.self::KIND_RULE
                ." CHECK (({$old->expression}) OR proposal_kind IN ('institution_map')) NOT VALID");
        }
    }

    public function down(): void
    {
        // Recorded courts and maps survive a code rollback. The old rule cannot return while a place has two courts.
    }
};
