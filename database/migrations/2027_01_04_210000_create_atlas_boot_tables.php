<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane atlas-boot (W-0693, W-0718, W-0721).
 *
 * atlas_settings        one row for this node: the grid size of the people layer, the smallest
 *                       count a shown cell may hold, and the map background choice.
 * atlas_people_optins   one row per person who chose to be on the map. It holds the coarse cell
 *                       only, computed once from the residence at opt-in. It is never shown.
 * atlas_people_cells    the count of people per coarse cell. The opt-in and the opt-out keep it
 *                       current, so the Atlas reads counts and never reads people.
 * atlas_listed_points   organizations and this node, each listed by its owner.
 * subtree_boot_items    a nullable boost_at column. Opening the page of a place that waits to boot
 *                       stamps it, and the claim takes stamped rows first, oldest stamp first.
 *                       The column has no default, so adding it writes no row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('atlas_settings')) {
            Schema::create('atlas_settings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->decimal('grid_degrees', 8, 4)->nullable();
                $t->integer('k_floor')->nullable();
                $t->string('basemap_mode', 16)->nullable();
                $t->string('basemap_url', 500)->nullable();
                $t->string('basemap_attribution', 300)->nullable();
                $t->uuid('updated_by')->nullable();
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('atlas_people_optins')) {
            Schema::create('atlas_people_optins', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('user_id')->unique();
                $t->string('cell_key', 64);
                $t->decimal('cell_lat', 9, 5);
                $t->decimal('cell_lng', 9, 5);
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('atlas_people_cells')) {
            Schema::create('atlas_people_cells', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('cell_key', 64)->unique();
                $t->decimal('grid_degrees', 8, 4);
                $t->decimal('lat', 9, 5);
                $t->decimal('lng', 9, 5);
                $t->integer('people')->default(0);
                $t->timestampsTz();
            });
        }

        if (! Schema::hasTable('atlas_listed_points')) {
            Schema::create('atlas_listed_points', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('kind', 16);
                $t->string('subject_id', 64);
                $t->string('label', 255)->nullable();
                $t->decimal('lat', 9, 5);
                $t->decimal('lng', 9, 5);
                $t->uuid('listed_by')->nullable();
                $t->timestampsTz();
                $t->unique(['kind', 'subject_id']);
            });
        }

        if (Schema::hasTable('subtree_boot_items') && ! Schema::hasColumn('subtree_boot_items', 'boost_at')) {
            Schema::table('subtree_boot_items', function (Blueprint $t) {
                $t->timestampTz('boost_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('subtree_boot_items') && Schema::hasColumn('subtree_boot_items', 'boost_at')) {
            Schema::table('subtree_boot_items', function (Blueprint $t) {
                $t->dropColumn('boost_at');
            });
        }
        Schema::dropIfExists('atlas_listed_points');
        Schema::dropIfExists('atlas_people_cells');
        Schema::dropIfExists('atlas_people_optins');
        Schema::dropIfExists('atlas_settings');
    }
};
