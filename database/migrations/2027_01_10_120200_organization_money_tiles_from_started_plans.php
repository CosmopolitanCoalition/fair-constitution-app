<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Setup flow S2.7 (W-0780, W-0787): the Finish card of an organization reads its money tiles
 * from organization_money_tiles (App\Services\Economy\OrgMoneyTiles). Before this change the
 * start card kept the tiles of a started organization only in organization_money_plans. This
 * copies the tiles of each started plan to organization_money_tiles.
 *
 * Only an organization with no row there gets one. A choice saved later on the payments page or
 * by a new S2.7 start is kept. The old id 'outside_payments' becomes 'outside' (the id set of
 * OrgMoneyTiles::TILES); an id that is not in the set is left out. The plans are read in bounded
 * chunks by id. A second run finds nothing to copy.
 */
return new class extends Migration
{
    private const TILES = ['dues', 'jobs', 'sell', 'shares', 'outside', 'none'];

    public function up(): void
    {
        if (! Schema::hasTable('organization_money_plans') || ! Schema::hasTable('organization_money_tiles')) {
            return;
        }
        DB::table('organization_money_plans')->select(['id', 'user_id', 'organization_id', 'tiles'])
            ->whereNotNull('organization_id')->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $org = (string) $row->organization_id;
                    if (DB::table('organization_money_tiles')->where('organization_id', $org)->exists()) {
                        continue;
                    }
                    $list = json_decode((string) $row->tiles, true);
                    if (! is_array($list)) {
                        continue;
                    }
                    $list = array_map(fn ($t) => (string) $t === 'outside_payments' ? 'outside' : (string) $t, $list);
                    $list = array_values(array_intersect(self::TILES, $list));
                    if (in_array('none', $list, true)) {
                        $list = ['none'];
                    }
                    DB::table('organization_money_tiles')->insert([
                        'organization_id' => $org, 'tiles' => json_encode($list), 'chosen_by' => $row->user_id,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            });
    }

    public function down(): void
    {
        // The copied rows stay. They hold the choice the person made on the start card.
    }
};
