<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0533 - the kit switches now take effect. The household pages shipped open to everyone while
 * the saved node profile still listed the Household kit as off. This turns Household on once in
 * every saved profile, so no page disappears on the update. The operator can switch it off after.
 * The settings table holds one row per node.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', 'hosted_node_types')) {
            return;
        }

        foreach (DB::table('instance_settings')->whereNotNull('hosted_node_types')->get(['id', 'hosted_node_types']) as $row) {
            $list = json_decode((string) $row->hosted_node_types, true);
            if (! is_array($list) || in_array('household', $list, true)) {
                continue;
            }
            $list[] = 'household';
            $ordered = array_values(array_intersect(['individual', 'household', 'organization', 'community'], $list));
            DB::table('instance_settings')->where('id', $row->id)->update(['hosted_node_types' => json_encode($ordered)]);
        }
    }

    public function down(): void
    {
        // The earlier list is not kept. The operator switches the kit off on the node page.
    }
};
