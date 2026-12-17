<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Setup flow S2.7 (W-0780, W-0787): one id set for the money tiles of an organization.
 *
 * The start card saved the tile 'outside_payments'. The one id set is
 * App\Services\Economy\OrgMoneyTiles::TILES, where the same tile is 'outside'. Saved plans
 * (organization_money_plans.tiles, a JSON list) get the new id. The table holds a few rows per
 * person; the rows are read in bounded chunks by id. A second run finds nothing to change.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organization_money_plans')) {
            return;
        }
        DB::table('organization_money_plans')->select(['id', 'tiles'])->where('tiles', 'like', '%outside_payments%')
            ->orderBy('id')->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $list = json_decode((string) $row->tiles, true);
                    if (! is_array($list)) {
                        continue;
                    }
                    $list = array_values(array_unique(array_map(fn ($t) => $t === 'outside_payments' ? 'outside' : $t, $list)));
                    DB::table('organization_money_plans')->where('id', $row->id)->update(['tiles' => json_encode($list)]);
                }
            });
    }

    public function down(): void
    {
        // The old id is not restored. 'outside' is the one id.
    }
};
