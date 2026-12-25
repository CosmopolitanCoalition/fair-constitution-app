<?php

namespace App\Services\Organizations\Discord;

use App\Jobs\Organizations\SyncDiscordRoles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1106 - the one call that every change of a membership makes. It reads two small tables and
 * queues the job that speaks to Discord. It names no code that reaches the network, so the
 * practice scan of a form that changes a membership (RehearsalScan) reads only this class.
 */
final class DiscordRoleSignal
{
    public const READY_KEY = 'org.discord_roles.ready';

    /** True when this box has the tables and columns of the row. Only a true answer is kept. */
    public static function ready(): bool
    {
        $app = app();
        if ($app->bound(self::READY_KEY)) {
            return true;
        }
        $ok = Schema::hasTable('org_discord_members') && Schema::hasTable('org_discord_grants')
            && Schema::hasTable('org_member_levels') && Schema::hasColumn('org_member_levels', 'discord_role_id');
        if ($ok) {
            $app->instance(self::READY_KEY, true);
        }

        return $ok;
    }

    /**
     * A membership of this person in this organization changed. A person with no Discord ID and
     * no given role costs two small reads and no job.
     */
    public static function changed(string $organizationId, string $userId): void
    {
        \App\Services\Organizations\Groups\OrgRoomSignal::changed($organizationId, $userId); // W-1114: the rooms and groups of the person
        if (! self::ready() || ! Str::isUuid($organizationId) || ! Str::isUuid($userId)) {
            return;
        }
        $known = DB::table('org_discord_members')->where('organization_id', $organizationId)->where('user_id', $userId)->exists()
            || DB::table('org_discord_grants')->where('organization_id', $organizationId)->where('user_id', $userId)->exists();
        if ($known) {
            SyncDiscordRoles::dispatch($organizationId, $userId)->afterCommit();
        }
    }
}
