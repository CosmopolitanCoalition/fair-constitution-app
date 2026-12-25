<?php

namespace App\Services\Social;

use App\Models\MatrixRoom;
use App\Models\SocialMembership;
use App\Models\SocialSpace;
use App\Models\User;
use App\Services\Matrix\MatrixRoomCreationService;
use App\Services\Organizations\Groups\OrgRooms;
use App\Services\Rooms\RoomRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * User-owned PRIVATE ROOMS (groups / DMs) — the "Art. I private half". A player owns a private
 * SocialSpace and invites friends; only members enter. This service owns the room lifecycle +
 * membership; it is OFF the civic plane — no testimony, no public record, no governance, gated by
 * MEMBERSHIP (never residency). The owner self-moderates (SocialMembership role=owner).
 */
class PrivateRoomService
{
    public function __construct(private MatrixRoomCreationService $rooms) {}

    /**
     * Create a private room: a SocialSpace + the owner's membership + a provisioned Matrix room.
     * Work row W-1077: the owner may name one of their households. The room keeps that link, and
     * the transcript service of the room is the choice of that household (ServiceChoices::forRoom).
     */
    public function create(User $owner, string $name, ?string $householdId = null): SocialSpace
    {
        $title = trim($name) !== '' ? mb_substr(trim($name), 0, 200) : __('Private room');
        if ($householdId !== null && ! in_array($householdId, array_column($this->householdsOf($owner), 'id'), true)) {
            throw new \RuntimeException(__('Name one of your own households for this room.'));
        }

        return DB::transaction(function () use ($owner, $title, $householdId) {
            $space = SocialSpace::query()->create([
                'jurisdiction_id' => $this->anchorJurisdiction($owner),
                'space_type'      => SocialSpace::TYPE_GROUP,
                'title'           => $title,
                'status'          => SocialSpace::STATUS_OPEN,
                'is_private'      => true,
                'owner_user_id'   => (string) $owner->getKey(),
            ] + ($householdId !== null ? ['household_id' => $householdId] : []));

            SocialMembership::query()->create([
                'space_id' => (string) $space->id,
                'user_id'  => (string) $owner->getKey(),
                'role'     => SocialMembership::ROLE_OWNER,
            ]);

            // Provision the live Matrix room (text + voice live here). Best-effort: if the homeserver is
            // down the room still exists on Plane A; comms light up when Matrix returns because every
            // open of the room passes through ensureRoom(), which re-provisions a missing channel.
            try {
                $this->rooms->createPrivateRoom($space->fresh(), $title);
            } catch (Throwable $e) {
                report($e);
            }

            return $space->fresh();
        });
    }

    /**
     * The households a person may name for a room: the ones where the person is an active head or
     * adult. Bounded: a person is in a few households.
     *
     * @return list<array{id: string, name: string}>
     */
    public function householdsOf(User $person): array
    {
        return rescue(fn () => DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')
            ->where('m.user_id', (string) $person->getKey())->where('m.status', 'active')->whereIn('m.role', ['head', 'adult'])
            ->whereNull('h.deleted_at')->orderBy('m.joined_at')->orderBy('h.id')->limit(50)->get(['h.id', 'h.name'])
            ->map(fn ($h) => ['id' => (string) $h->id, 'name' => (string) $h->name])->all(), [], false);
    }

    /** Idempotently admit a user to a private room as a member — the invite-redeem hook. */
    public function admit(SocialSpace $space, User $user): SocialMembership
    {
        $existing = SocialMembership::query()
            ->where('space_id', (string) $space->id)
            ->where('user_id', (string) $user->getKey())
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return SocialMembership::query()->create([
            'space_id' => (string) $space->id,
            'user_id'  => (string) $user->getKey(),
            'role'     => SocialMembership::ROLE_MEMBER,
        ]);
    }

    public function isMember(SocialSpace $space, User $user): bool
    {
        return SocialMembership::query()
            ->where('space_id', (string) $space->id)
            ->where('user_id', (string) $user->getKey())
            ->exists();
    }

    /** The live Matrix room backing a private space (null if not provisioned yet / tombstoned). */
    public function roomFor(SocialSpace $space): ?MatrixRoom
    {
        return MatrixRoom::query()
            ->where('entity_type', MatrixRoom::ENTITY_SOCIAL_SPACE)
            ->where('entity_id', (string) $space->id)
            ->whereNull('tombstoned_at')
            ->whereNotNull('matrix_room_id')
            ->first();
    }

    /**
     * The live Matrix room for a private space, PROVISIONING it when missing. create() provisions
     * best-effort, so a homeserver outage at that moment left the space with no channel and nothing
     * ever retried (WoS 2026-09-08: two orphaned rooms). Every open of the room passes through here,
     * so the channel is backfilled the first time Matrix is reachable again. createPrivateRoom is
     * idempotent (it returns the existing live room first). Still best-effort: a Matrix failure never
     * blocks the Plane A page.
     */
    public function ensureRoom(SocialSpace $space): ?MatrixRoom
    {
        $room = $this->roomFor($space);
        if ($room !== null) {
            return $room;
        }
        try {
            $this->rooms->createPrivateRoom($space, (string) $space->title);
        } catch (Throwable $e) {
            report($e);
        }

        return $this->roomFor($space);
    }

    // ── The rules of the room (W-0504) ───────────────────────────────────────────────────────

    /** The rule store. One for this service, so its "tables are here" answer is asked once. */
    private function roomRules(): RoomRules
    {
        return $this->roomRules ??= app(RoomRules::class);
    }

    private ?RoomRules $roomRules = null;

    /**
     * The time, in milliseconds, from which this member reads the messages of the room. Null when
     * the member reads every message. With the rule "from joining" it is the time the member
     * joined. A person who is not a member reads nothing.
     */
    public function sinceMs(SocialSpace $space, User $user): ?int
    {
        $rule = $this->roomRules()->of(RoomRules::PRIVATE_ROOM, (string) $space->id, RoomRules::ALL, $this->ownerId($space));
        if ($rule['history'] !== RoomRules::JOINED) {
            return null;
        }
        $at = SocialMembership::query()->where('space_id', (string) $space->id)->where('user_id', (string) $user->getKey())
            ->orderByDesc('created_at')->value('created_at');

        return $at === null ? PHP_INT_MAX : Carbon::parse($at)->getTimestampMs();
    }

    /**
     * Keeps the messages a member may read. Each message holds `at`, the time the chat server
     * gave it, in milliseconds. A message with no time is not shown under "from joining".
     *
     * @param  list<array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    public static function since(array $messages, ?int $sinceMs): array
    {
        return $sinceMs === null ? $messages
            : array_values(array_filter($messages, fn ($m) => isset($m['at']) && (int) $m['at'] >= $sinceMs));
    }

    /**
     * What the room page shows about the rules: the history rule, the admin set, the members by
     * their membership id, and whether this person may change the rules. Null for a non-member.
     *
     * @return array<string, mixed>|null
     */
    public function rules(SocialSpace $space, User $user): ?array
    {
        $members = $this->memberRows($space);
        $uid = (string) $user->getKey();
        if (! isset($members[$uid])) {
            return null;
        }
        $store = $this->roomRules();
        $rule = $store->of(RoomRules::PRIVATE_ROOM, (string) $space->id, RoomRules::ALL, $this->ownerId($space));
        // W-1114: a room of an organization has no owner. Its officers are the admins.
        $org = OrgRooms::organizationOf($space);
        $admins = $org !== null ? ['admins' => RoomRules::FEW, 'admin_ids' => OrgRooms::hostsAmong($org, array_map('strval', array_keys($members)))]
            : $store->admins($rule, array_keys($members), $this->ownerId($space));

        return [
            'history' => $rule['history'],
            'admins' => $admins['admins'],
            'admin_members' => array_values(array_map(fn ($id) => $members[$id], $admins['admin_ids'])),
            'can_set' => $store->ready() && in_array($uid, $admins['admin_ids'], true),
            'url' => '/civic/rooms/'.$space->id.'/rules',
        ];
    }

    /**
     * An admin changes the rules of the room. `admin_members` holds membership ids.
     *
     * @param  array{history?: ?string, admins?: ?string, admin_members?: list<string>}  $data
     * @return array{ok?: true, problem?: string, status?: int}
     */
    public function setRules(SocialSpace $space, User $user, array $data): array
    {
        $view = $this->rules($space, $user);
        if ($view === null) {
            return ['problem' => __('Not found.'), 'status' => 404];
        }
        if (! $view['can_set']) {
            return ['problem' => __('Only an admin of this room changes its rules.'), 'status' => 403];
        }
        $members = $this->memberRows($space);
        $byMembership = array_flip($members);
        $history = $data['history'] ?? null;
        if ($history !== null && ! in_array($history, RoomRules::HISTORIES, true)) {
            return ['problem' => __('Choose who reads the earlier messages.'), 'status' => 422];
        }
        $mode = $data['admins'] ?? null;
        if ($mode !== null && OrgRooms::organizationOf($space) !== null) {
            return ['problem' => __('The officers of the organization are the admins of this room.'), 'status' => 422];
        }
        $ids = null;
        if ($mode !== null) {
            $ids = [];
            foreach ($data['admin_members'] ?? [] as $membershipId) {
                if (! isset($byMembership[(string) $membershipId])) {
                    return ['problem' => __('An admin must be a person in this room.'), 'status' => 422];
                }
                $ids[] = (string) $byMembership[(string) $membershipId];
            }
            $ids = array_values(array_unique($ids));
            $problem = $this->roomRules()->refuses((string) $mode, $ids, array_map('strval', array_keys($members)));
            if ($problem !== null) {
                return ['problem' => $problem, 'status' => 422];
            }
        }
        $this->roomRules()->save(RoomRules::PRIVATE_ROOM, (string) $space->id, $history, $mode, $ids, (string) $user->getKey());

        return ['ok' => true];
    }

    /**
     * W-1113: the people in the room now, and its admins among them.
     *
     * @return array{members: list<string>, admins: list<string>}
     */
    public function people(SocialSpace $space): array
    {
        $members = array_map('strval', array_keys($this->memberRows($space)));
        $rule = $this->roomRules()->of(RoomRules::PRIVATE_ROOM, (string) $space->id, RoomRules::ALL, $this->ownerId($space));

        return ['members' => $members, 'admins' => $members === [] ? [] : $this->roomRules()->admins($rule, $members, $this->ownerId($space))['admin_ids']];
    }

    /** @return array<string, string> user id => membership id, for the members of the room now */
    private function memberRows(SocialSpace $space): array
    {
        return SocialMembership::query()->where('space_id', (string) $space->id)->orderBy('created_at')->orderBy('id')->limit(500)
            ->pluck('id', 'user_id')->map(fn ($v) => (string) $v)->all();
    }

    private function ownerId(SocialSpace $space): ?string
    {
        return $space->owner_user_id !== null ? (string) $space->owner_user_id : null;
    }

    /** A member leaves. The owner stays (room deletion is a separate, future action). */
    public function leave(SocialSpace $space, User $user): void
    {
        if ((string) $space->owner_user_id === (string) $user->getKey()) {
            return;
        }
        // W-1114: a person who leaves a room of an organization is not put back.
        if (OrgRooms::organizationOf($space) !== null) {
            OrgRooms::left($space, $user);

            return;
        }

        SocialMembership::query()
            ->where('space_id', (string) $space->id)
            ->where('user_id', (string) $user->getKey())
            ->delete();
    }

    /**
     * A private room has no real jurisdiction. Its row is anchored to the owner's deepest active
     * residency, else the first place of the box. A box that holds no place (a new box of one person)
     * gives null: the column may be empty (migration 2027_01_29_090000). The anchor is bookkeeping
     * only; the room's access is membership, never this jurisdiction.
     */
    private function anchorJurisdiction(User $owner): ?string
    {
        $own = DB::table('residency_confirmations as rc')
            ->join('jurisdictions as j', 'j.id', '=', 'rc.jurisdiction_id')
            ->where('rc.user_id', (string) $owner->getKey())
            ->where('rc.is_active', true)
            ->whereNull('j.deleted_at')
            ->orderByDesc('j.adm_level')
            ->value('j.id');

        if ($own !== null) {
            return (string) $own;
        }

        $root = DB::table('jurisdictions')->whereNull('deleted_at')->orderBy('adm_level')->value('id');

        return $root === null ? null : (string) $root;
    }
}
