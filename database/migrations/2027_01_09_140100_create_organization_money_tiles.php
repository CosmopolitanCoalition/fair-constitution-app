<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Setup flow S8.4a and S2.7 (W-0787): what an organization will do with money.
 *
 *   organization_money_tiles   one row per organization: the money tiles its officer picked
 *                              (App\Services\Economy\OrgMoneyTiles::TILES), as a JSON list.
 *                              The Finish card of the organization reads them.
 *
 * One small row per organization. Guarded, so a second run does nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organization_money_tiles')) {
            Schema::create('organization_money_tiles', function (Blueprint $t) {
                $t->uuid('organization_id')->primary();
                $t->text('tiles');
                $t->uuid('chosen_by')->nullable();
                $t->timestampsTz();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_money_tiles');
    }
};
