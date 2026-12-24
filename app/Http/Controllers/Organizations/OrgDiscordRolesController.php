<?php

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Services\Organizations\Discord\OrgDiscordRoles;
use App\Services\Sites\SiteRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-1106: the Discord role of a membership level. A member writes their own Discord user ID. An
 * officer (the agent or a person with the membership task) links a level to a role of a server and
 * reads one plain line for each change Discord refused.
 */
class OrgDiscordRolesController extends Controller
{
    /** The most people one press of "Check now" checks. */
    private const CHECK_NOW = 50;

    public function __construct(private readonly OrgDiscordRoles $roles) {}

    public function show(Request $r, string $organization): JsonResponse
    {
        return response()->json($this->roles->view($r->user(), $organization));
    }

    public function mine(Request $r, string $organization): JsonResponse
    {
        $d = $r->validate(['discord_user_id' => 'present|nullable|string|max:24']);

        return $this->act($r, $organization, fn () => $this->roles->setMine($r->user(), $organization, $d['discord_user_id']));
    }

    public function level(Request $r, string $organization, string $level): JsonResponse
    {
        $d = $r->validate(['guild_id' => 'present|nullable|string|max:24', 'role_id' => 'present|nullable|string|max:24', 'account_id' => 'present|nullable|string|max:40']);

        return $this->act($r, $organization, fn () => $this->roles->linkLevel($r->user(), $organization, $level, $d['guild_id'], $d['role_id'], $d['account_id']));
    }

    /** The servers of a bot account, or the roles of one server, by name. */
    public function choices(Request $r, string $organization): JsonResponse
    {
        $d = $r->validate(['account_id' => 'required|string|max:40', 'guild_id' => 'nullable|string|max:24']);
        try {
            return response()->json($this->roles->choices($r->user(), $organization, $d['account_id'], $d['guild_id'] ?? null));
        } catch (SiteRefused $e) {
            return response()->json(['message' => $e->getMessage()], str_starts_with($e->getMessage(), 'You do not manage') ? 403 : 422);
        }
    }

    /** An officer asks for a check now: a bounded number of members, the oldest check first. */
    public function check(Request $r, string $organization): JsonResponse
    {
        $view = $this->roles->view($r->user(), $organization);
        if (! ($view['manage'] ?? false)) {
            return response()->json(['message' => __('You do not manage the members of that organization.')], 403);
        }
        $out = $this->roles->sweep(self::CHECK_NOW, strtolower($organization));

        return response()->json(['checked' => $out] + $this->roles->view($r->user(), $organization));
    }

    private function act(Request $r, string $organization, callable $fn): JsonResponse
    {
        try {
            $fn();
        } catch (SiteRefused $e) {
            return response()->json(['message' => $e->getMessage()], str_starts_with($e->getMessage(), 'You do not manage') ? 403 : 422);
        }

        return response()->json($this->roles->view($r->user(), $organization));
    }
}
