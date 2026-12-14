<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Court chain lane (W-0688, W-0707).
 *
 * W-0688: a constitutional finding may name several offending laws. Each named
 * law is one finding_offending_laws row (the table is in the baseline). The row
 * now carries its own state and how it was resolved. Each law gets its own
 * remedy recommendation, so remedy_recommendations gains law_id, and the one
 * recommendation per challenge index becomes one per challenge and law. A
 * one-law finding keeps law_id NULL and keeps the old one-per-challenge rule.
 * A remedial bill may name the one finding law it answers.
 *
 * W-0707: the courts:link-parents command keeps its place in
 * court_chain_cursors, so a stopped run resumes where it stopped.
 *
 * All tables touched here are small (one row per finding, recommendation or
 * bill). Every new column is nullable with no default, so no row is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('finding_offending_laws')) {
            Schema::table('finding_offending_laws', function (Blueprint $t) {
                if (! Schema::hasColumn('finding_offending_laws', 'status')) {
                    $t->string('status', 28)->nullable();
                }
                if (! Schema::hasColumn('finding_offending_laws', 'resolution_path')) {
                    $t->string('resolution_path', 24)->nullable();
                }
                if (! Schema::hasColumn('finding_offending_laws', 'resolution_ref_type')) {
                    $t->string('resolution_ref_type', 40)->nullable();
                }
                if (! Schema::hasColumn('finding_offending_laws', 'resolution_ref_id')) {
                    $t->uuid('resolution_ref_id')->nullable();
                }
                if (! Schema::hasColumn('finding_offending_laws', 'resolved_at')) {
                    $t->timestampTz('resolved_at', 0)->nullable();
                }
            });
        }

        if (Schema::hasTable('remedy_recommendations') && ! Schema::hasColumn('remedy_recommendations', 'law_id')) {
            Schema::table('remedy_recommendations', function (Blueprint $t) {
                $t->uuid('law_id')->nullable();
            });
        }

        if (Schema::hasTable('remedy_recommendations') && DB::getDriverName() === 'pgsql') {
            // One recommendation per challenge for a one-law finding (law_id NULL),
            // one per challenge and law for a finding that names several laws.
            DB::statement('DROP INDEX IF EXISTS remedy_recommendations_challenge_unique');
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS remedy_recommendations_challenge_unique ON remedy_recommendations (challenge_id) WHERE deleted_at IS NULL AND law_id IS NULL');
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS remedy_recommendations_challenge_law_unique ON remedy_recommendations (challenge_id, law_id) WHERE deleted_at IS NULL AND law_id IS NOT NULL');
        }

        if (Schema::hasTable('bills') && ! Schema::hasColumn('bills', 'targets_finding_law_id')) {
            Schema::table('bills', function (Blueprint $t) {
                $t->uuid('targets_finding_law_id')->nullable();
            });
        }

        if (! Schema::hasTable('court_chain_cursors')) {
            Schema::create('court_chain_cursors', function (Blueprint $t) {
                $t->string('key', 64)->primary();
                $t->string('cursor', 64)->nullable();
                $t->unsignedBigInteger('scanned')->default(0);
                $t->unsignedBigInteger('changed')->default(0);
                $t->timestampTz('updated_at', 0)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('court_chain_cursors');

        if (Schema::hasTable('remedy_recommendations') && DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS remedy_recommendations_challenge_law_unique');
            DB::statement('DROP INDEX IF EXISTS remedy_recommendations_challenge_unique');
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS remedy_recommendations_challenge_unique ON remedy_recommendations (challenge_id) WHERE deleted_at IS NULL');
        }

        foreach ([
            'bills' => ['targets_finding_law_id'],
            'remedy_recommendations' => ['law_id'],
            'finding_offending_laws' => ['status', 'resolution_path', 'resolution_ref_type', 'resolution_ref_id', 'resolved_at'],
        ] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $present = array_values(array_filter($columns, fn ($c) => Schema::hasColumn($table, $c)));
            if ($present !== []) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($present));
            }
        }
    }
};
