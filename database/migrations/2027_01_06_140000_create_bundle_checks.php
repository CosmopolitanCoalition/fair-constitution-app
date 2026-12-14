<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane bundle-check (W-0747). One row per check shown before a bundle program or a host package is
 * added or removed, with the decision taken on it.
 *
 *   kind       install, remove or remove_data
 *   decision   shown (nobody decided yet), stopped, proceeded, confirmed (the operator confirmed a held install)
 *
 * The declaration is kept as it was checked, with its fingerprint. A confirmation counts only for
 * that fingerprint: a changed declaration needs a new check.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bundle_checks')) {
            return;
        }
        Schema::create('bundle_checks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('kind', 12);
            $t->string('subject_kind', 12); // program|bundle|package
            $t->string('subject', 80);
            $t->string('subject_name', 120);
            $t->json('declaration')->nullable();
            $t->string('declaration_hash', 64)->nullable();
            $t->smallInteger('score')->nullable();
            $t->smallInteger('threshold')->nullable();
            $t->boolean('held')->default(false);
            $t->json('result');
            $t->string('decision', 12)->default('shown');
            $t->uuid('checked_by')->nullable();
            $t->uuid('decided_by')->nullable();
            $t->timestampTz('decided_at')->nullable();
            $t->timestampsTz();
            $t->index(['subject', 'kind', 'decision']);
            $t->index(['checked_by', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bundle_checks');
    }
};
