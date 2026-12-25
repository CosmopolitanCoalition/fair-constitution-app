<?php

namespace App\Services\Organizations\Groups;

use App\Jobs\Organizations\SyncOrgRooms;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1114. A membership of an organization changed: the person may gain or lose rooms and groups.
 *
 * DiscordRoleSignal::changed is called at every place that changes a membership, and it calls this
 * class. It reads one small table and queues the job. It names no code with an outside effect, so the
 * practice scan of a form (RehearsalScan) reads only this class.
 */
final class OrgRoomSignal
{
    public const READY_KEY = 'org.rooms.ready';

    /** True when this box has the tables of groups and rooms. Only a true answer is kept. */
    public static function ready(): bool
    {
        $app = app();
        if ($app->bound(self::READY_KEY)) {
            return true;
        }
        $ok = Schema::hasTable('org_rooms') && Schema::hasTable('org_groups') && Schema::hasTable('org_group_members')
            && Schema::hasTable('org_room_audiences') && Schema::hasTable('org_room_leaves');
        if ($ok) {
            $app->instance(self::READY_KEY, true);
        }

        return $ok;
    }

    public static function changed(string $organizationId, string $userId): void
    {
        if (! self::ready() || ! Str::isUuid($organizationId) || ! Str::isUuid($userId)) {
            return;
        }
        if (DB::table('org_rooms')->where('organization_id', $organizationId)->exists() || DB::table('org_groups')->where('organization_id', $organizationId)->exists()) {
            SyncOrgRooms::dispatch($organizationId, null, $userId)->afterCommit();
        }
    }
}
