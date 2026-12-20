<?php

namespace App\Services\Social;

use App\Models\MatrixRoom;
use App\Models\SocialMembership;
use App\Models\SocialSpace;
use App\Models\User;
use App\Services\Matrix\MatrixRoomCreationService;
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
        $title = trim($name) !== '' ? mb_substr(trim($name), 0, 200) : 'Private room';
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

    /** A member leaves. The owner stays (room deletion is a separate, future action). */
    public function leave(SocialSpace $space, User $user): void
    {
        if ((string) $space->owner_user_id === (string) $user->getKey()) {
            return;
        }

        SocialMembership::query()
            ->where('space_id', (string) $space->id)
            ->where('user_id', (string) $user->getKey())
            ->delete();
    }

    /**
     * social_spaces.jurisdiction_id is NOT NULL — a private room has no real jurisdiction, so anchor it
     * to the owner's deepest active residency, else the world root. The anchor is bookkeeping only; the
     * room's access is membership, never this jurisdiction.
     */
    private function anchorJurisdiction(User $owner): string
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

        return (string) $root;
    }
}
