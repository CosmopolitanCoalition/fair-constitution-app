<?php

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Services\Organizations\Groups\OrgGroups;
use App\Services\Organizations\Groups\OrgRooms;
use App\Services\Organizations\Groups\OrgRoomSignal;
use App\Services\Organizations\OrgMemberLevels;
use App\Services\Sites\SiteRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-1114: the groups and the rooms of an organization. A member reads the groups they are in and the
 * rooms that are for them. An officer (the agent or a person with the membership task) makes and changes them.
 */
class OrgGroupsController extends Controller
{
    public function __construct(private readonly OrgGroups $groups, private readonly OrgRooms $rooms, private readonly OrgMemberLevels $levels) {}

    public function show(Request $r, string $organization): JsonResponse
    {
        return response()->json($this->view($r, strtolower($organization)));
    }

    public function create(Request $r, string $organization): JsonResponse
    {
        $d = $r->validate(['name' => 'required|string|max:60', 'about' => 'nullable|string|max:300']);

        return $this->act($r, $organization, fn ($org) => ['id' => $this->groups->create($r->user(), $org, $d['name'], $d['about'] ?? null)]);
    }

    public function change(Request $r, string $organization, string $group): JsonResponse
    {
        $d = $r->validate(['name' => 'required|string|max:60', 'about' => 'nullable|string|max:300']);

        return $this->act($r, $organization, fn ($org) => $this->groups->change($r->user(), $org, $group, $d['name'], $d['about'] ?? null));
    }

    public function remove(Request $r, string $organization, string $group): JsonResponse
    {
        return $this->act($r, $organization, fn ($org) => $this->groups->remove($r->user(), $org, $group));
    }

    public function members(Request $r, string $organization, string $group): JsonResponse
    {
        $d = $r->validate(['q' => 'nullable|string|max:100']);

        return $this->answer(fn () => $this->groups->members($r->user(), strtolower($organization), $group, (string) ($d['q'] ?? '')));
    }

    public function add(Request $r, string $organization, string $group, string $member): JsonResponse
    {
        return $this->act($r, $organization, fn ($org) => $this->groups->add($r->user(), $org, $group, $member));
    }

    public function take(Request $r, string $organization, string $group, string $member): JsonResponse
    {
        return $this->act($r, $organization, fn ($org) => $this->groups->take($r->user(), $org, $group, $member));
    }

    public function createRoom(Request $r, string $organization): JsonResponse
    {
        $d = $r->validate(['name' => 'required|string|max:100', 'section' => 'nullable|string|max:100', 'about' => 'nullable|string|max:300'] + self::audience('required'));

        return $this->act($r, $organization, fn ($org) => ['id' => $this->rooms->create($r->user(), $org, $d['name'], $d['audience'], $d['section'] ?? null, $d['about'] ?? null)]);
    }

    public function changeRoom(Request $r, string $organization, string $room): JsonResponse
    {
        $d = $r->validate(['name' => 'sometimes|required|string|max:100', 'section' => 'sometimes|nullable|string|max:100', 'about' => 'sometimes|nullable|string|max:300'] + self::audience('sometimes'));

        return $this->act($r, $organization, fn ($org) => $this->rooms->change($r->user(), $org, $room, $d));
    }

    public function closeRoom(Request $r, string $organization, string $room): JsonResponse
    {
        return $this->act($r, $organization, fn ($org) => $this->rooms->close($r->user(), $org, $room));
    }

    public function enterRoom(Request $r, string $organization, string $room): JsonResponse
    {
        return $this->act($r, $organization, fn ($org) => $this->rooms->enter($r->user(), $org, $room));
    }

    /** The officer says who a room is for in words: members, officers, or some levels and groups. An empty choice is refused, never guessed. */
    private static function audience(string $when): array
    {
        return ['audience' => $when.'|array', 'audience.members' => 'sometimes|boolean', 'audience.officers' => 'sometimes|boolean',
            'audience.levels' => 'sometimes|array|max:40', 'audience.levels.*' => 'uuid', 'audience.groups' => 'sometimes|array|max:100', 'audience.groups.*' => 'uuid'];
    }

    private function view(Request $r, string $org): array
    {
        $u = $r->user();
        $manage = $this->levels->mayManage($u, $org);

        return ['ready' => OrgRoomSignal::ready(), 'manage' => $manage, 'member' => $this->levels->isMember((string) $u->getKey(), $org),
            'groups' => $this->groups->listed($u, $org), 'rooms' => $this->rooms->listed($u, $org), 'levels' => $manage ? $this->levels->levels($org) : []];
    }

    /** @param  callable(string): ?array  $fn */
    private function act(Request $r, string $organization, callable $fn): JsonResponse
    {
        \App\Support\DisplaySession::refuseGuestWrite($r);
        $org = strtolower($organization);

        return $this->answer(fn () => (array) $fn($org) + $this->view($r, $org));
    }

    private function answer(callable $fn): JsonResponse
    {
        try {
            return response()->json($fn());
        } catch (SiteRefused $e) {
            return response()->json(['message' => $e->getMessage()], in_array($e->getCode(), [403, 404, 409], true) ? $e->getCode() : 422);
        }
    }
}
