<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lane districts-read (W-0670). Three small side tables for the districts map page.
 *
 * district_page_store        the computed page data of one district map at one scope. The page
 *                            writes a row on its first read and reads it after that. Each row
 *                            carries the stamp it was computed under; a row whose stamp no longer
 *                            matches is computed again. No migration fills it.
 * district_page_generations  one counter per legislature, and one row 'all' for the whole node.
 *                            Every district draw, edit, sweep and map import raises a counter
 *                            (through GeojsonDurableCache), so a stored row made before the
 *                            change no longer matches.
 * jurisdiction_shapes        the browser shape of one jurisdiction at one zoom band, simplified
 *                            once and kept. It never writes back to the jurisdictions table. The
 *                            shape route fills it on first use, one page of ids at a time.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('district_page_store')) {
            Schema::create('district_page_store', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->uuid('legislature_id');
                // The map id, or 'none' when the legislature has no map yet.
                $t->string('map_key', 40);
                $t->uuid('scope_id');
                // 'page' = the districts page data, 'at' = the districts-at data, 'bbox' = the scope's box.
                $t->string('kind', 8);
                $t->string('stamp', 64);
                $t->longText('payload');
                $t->timestampTz('created_at')->nullable();
                $t->unique(['legislature_id', 'map_key', 'scope_id', 'kind'], 'district_page_store_key_unique');
            });
        }

        if (! Schema::hasTable('district_page_generations')) {
            Schema::create('district_page_generations', function (Blueprint $t) {
                // A legislature id, or 'all' for the node-wide counter.
                $t->string('gen_key', 40)->primary();
                $t->unsignedBigInteger('generation')->default(0);
                $t->timestampTz('updated_at')->nullable();
            });
        }

        if (! Schema::hasTable('jurisdiction_shapes')) {
            Schema::create('jurisdiction_shapes', function (Blueprint $t) {
                $t->uuid('jurisdiction_id');
                $t->smallInteger('band');
                $t->uuid('parent_id')->nullable();
                $t->double('tolerance');
                // The simplified shape as GeoJSON text, kept as text and never decoded on a read.
                $t->longText('geojson');
                $t->double('min_x')->nullable();
                $t->double('min_y')->nullable();
                $t->double('max_x')->nullable();
                $t->double('max_y')->nullable();
                $t->double('centroid_lat')->nullable();
                $t->double('centroid_lng')->nullable();
                $t->timestampTz('created_at')->nullable();
                $t->primary(['jurisdiction_id', 'band']);
                $t->index(['parent_id', 'band'], 'jurisdiction_shapes_parent_band_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('jurisdiction_shapes');
        Schema::dropIfExists('district_page_generations');
        Schema::dropIfExists('district_page_store');
    }
};
