<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0533 - the kit switches now take effect. Until this update the saved node profile changed no
 * page: the household pages and the community pages were open on every box, whatever the list said.
 * This runs once, so no page disappears on the update. The operator can switch a kit off after.
 *
 * Household is turned on in every saved profile.
 * Community is turned on where no operator save of the profile is on record. Such a list came from
 * the W-0490 fill, which wrote Community as off on every box that had not finished setup. That
 * includes every new install. A list an operator saved keeps its Community choice.
 * The settings table holds one row per node.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', 'hosted_node_types')) {
            return;
        }

        // One indexed look-up (module, event). NodeProfileService::save writes this entry.
        $operatorSaved = Schema::hasTable('audit_log')
            && DB::table('audit_log')->where('module', 'operator')->where('event', 'node_profile.changed')->exists();
        $add = $operatorSaved ? ['household'] : ['household', 'community'];

        foreach (DB::table('instance_settings')->whereNotNull('hosted_node_types')->get(['id', 'hosted_node_types']) as $row) {
            $list = json_decode((string) $row->hosted_node_types, true);
            if (! is_array($list) || array_diff($add, $list) === []) {
                continue;
            }
            $ordered = array_values(array_intersect(['individual', 'household', 'organization', 'community'], array_merge($list, $add)));
            DB::table('instance_settings')->where('id', $row->id)->update(['hosted_node_types' => json_encode($ordered)]);
        }
    }

    public function down(): void
    {
        // The earlier list is not kept. The operator switches the kit off on the node page.
    }
};
