<?php

namespace App\Services\Rooms;

use App\Models\Board;
use App\Models\BoardSeat;
use App\Models\Committee;
use App\Models\CommitteeMeeting;
use App\Models\CommitteeSeat;
use App\Models\CourtCase;
use App\Models\GuestCallSeat;
use App\Models\Invite;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\MatrixRoom;
use App\Models\PanelJudge;
use App\Models\SocialSpace;
use App\Models\User;
use App\Services\Organizations\Groups\OrgRooms;
use App\Services\Invites\InviteService;
use App\Services\Matrix\LiveKitTokenService;
use App\Services\Matrix\MatrixClientService;
use App\Services\Node\BoxAddress;
use App\Services\Social\PrivateRoomService;
use App\Support\GuestCallSession;
use App\Support\HostCapacity;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/**
 * Setup flow 17 (W-0782): guest calls. A person with a link joins ONE call with a typed name and
 * no account. Design: docs/architecture/FRESH_NODE_SETUP_FLOW.md, stage G.
 *
 * The rooms that take a guest: a legislative chamber, a court room, a board room, a committee
 * hearing and a private group room. An encrypted room never takes a guest. A guest seat gives a
 * call pass for its one room, a raised hand on that room's floor and chat in that room's informal
 * discussion, sent by the box with 'Name (guest)' in the text. It gives no vote, no ballot, no
 * testimony, no form, no direct message and no other page.
 *
 * Who may make a link (G1): any signed-in person who may join a public room; a member of a
 * private group room; a seated member of a board. In a private room 'I admit each guest' is on
 * and locked.
 *
 * Who decides (G3, G6): the presider of a public body room, the owner of a private group room,
 * the chair of a board, a committee chair or alternate, or the person who made the link. The person
 * who made a link decides only for the guests of their own links: 'Remove all' removes those
 * guests, and 'Stop new guests' stays with the room host. Remove,
 * Remove all, Stop and Cancel are never refused by the state they clear (the escape-hatch law):
 * they record the change first and then ask the call server, and a call server error never undoes
 * the record.
 */
class GuestCalls
{
    public const KINDS = ['legislature', 'court', 'board', 'committee', 'private'];

    /** The kinds of a public meeting, where a walk-in guest (G11) may come when the owner allows it. */
    public const PUBLIC_KINDS = ['legislature', 'court', 'committee'];

    public const LIVES = ['call', '24h', '7d'];

    /** A seat the page has not checked for this long has left (the guest page checks every few seconds). */
    public const STALE_MINUTES = 10;

    public const NAME_MAX = 40;

    public const MESSAGE_MAX = 2000;

    public const MESSAGES_PER_MINUTE = 10;

    /** The cap per room derived from the host: four guests per core, at least 4, at most 100. */
    public const CAP_PER_CORE = 4;

    public const CAP_FLOOR = 4;

    public const CAP_CEILING = 100;

    public function __construct(
        private readonly LiveKitTokenService $tokens,
        private readonly LiveFloorService $floor,
    ) {}

    /** When a guest link of this life stops working. 'call' lasts the day of the call (12 hours). */
    public static function expiryFor(string $life): Carbon
    {
        return match ($life) {
            '7d' => Carbon::now()->addDays(7),
            '24h' => Carbon::now()->addDay(),
            default => Carbon::now()->addHours(12),
        };
    }

    public static function available(): bool
    {
        try {
            return Schema::hasTable('guest_call_seats');
        } catch (Throwable) {
            return false;
        }
    }

    // =========================================================================
    // Rooms
    // =========================================================================

    /**
     * The room of a guest call, or null when it does not exist.
     *
     * @return array{kind:string,id:string,title:string,path:string,private:bool,open:bool,encrypted:bool,matrix_room_id:?string,jurisdiction_id:?string,formal:bool}|null
     */
    public function room(string $kind, string $id): ?array
    {
        if (! in_array($kind, self::KINDS, true) || preg_match('/^[0-9a-f-]{36}$/i', $id) !== 1) {
            return null;
        }
        try {
            return match ($kind) {
                'legislature' => $this->legislatureRoom($id),
                'court' => $this->courtRoom($id),
                'board' => $this->boardRoom($id),
                'committee' => $this->committeeRoom($id),
                'private' => $this->privateRoom($id),
            };
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private function legislatureRoom(string $id): ?array
    {
        $legislature = Legislature::query()->find($id);
        if ($legislature === null) {
            return null;
        }

        $place = $legislature->jurisdiction_id ? \App\Models\Jurisdiction::query()->whereKey($legislature->jurisdiction_id)->value('name') : null;
        $title = $place ? __(':place legislative chamber', ['place' => $place]) : __('Legislative chamber');

        return $this->ref('legislature', $id, $title, '/rooms/chamber/'.$id, false,
            $legislature->status !== Legislature::STATUS_DISSOLVED, $this->matrixRoom(MatrixRoom::ENTITY_LEGISLATURE, $id), $legislature->jurisdiction_id);
    }

    private function courtRoom(string $id): ?array
    {
        $case = CourtCase::query()->find($id);
        if ($case === null) {
            return null;
        }

        return $this->ref('court', $id, (string) ($case->title ?: __('Court room')), '/rooms/court/'.$id, false,
            ! in_array($case->status, CourtCase::TERMINAL_STATUSES, true), $this->matrixRoom(MatrixRoom::ENTITY_CASE, $id), $case->jurisdiction_id);
    }

    private function boardRoom(string $id): ?array
    {
        $board = Board::query()->find($id);
        if ($board === null) {
            return null;
        }
        $public = app(BoardRoomAccess::class)->isPublic($board);

        return $this->ref('board', $id, __('Board meeting'), '/rooms/board/'.$id, ! $public,
            $board->status !== Board::STATUS_DISSOLVED, $this->matrixRoom(MatrixRoom::ENTITY_BOARD, $id), $board->jurisdictionId());
    }

    private function committeeRoom(string $id): ?array
    {
        $meeting = CommitteeMeeting::query()->find($id);
        $committee = $meeting?->committee()->with('legislature:id,status,jurisdiction_id')->first();
        if ($meeting === null || $committee === null) {
            return null;
        }
        $open = in_array($meeting->status, [CommitteeMeeting::STATUS_SCHEDULED, CommitteeMeeting::STATUS_OPEN], true)
            && $committee->status !== Committee::STATUS_DISSOLVED
            && $committee->legislature !== null && $committee->legislature->status !== Legislature::STATUS_DISSOLVED;

        return $this->ref('committee', $id, __(':committee hearing', ['committee' => $committee->name]), '/rooms/committee/'.$id, false,
            $open, $this->matrixRoom(MatrixRoom::ENTITY_COMMITTEE_MEETING, $id), $committee->legislature?->jurisdiction_id);
    }

    private function privateRoom(string $id): ?array
    {
        $space = SocialSpace::query()->whereKey($id)->where('is_private', true)->first();
        if ($space === null) {
            return null;
        }

        // Work row W-1077: the household the owner named for the room, or null.
        return ['household_id' => $space->household_id === null ? null : (string) $space->household_id]
            + $this->ref('private', $id, (string) $space->title, $space->shortPath(), true,
                $space->status === SocialSpace::STATUS_OPEN, app(PrivateRoomService::class)->roomFor($space), null);
    }

    private function matrixRoom(string $type, string $id): ?MatrixRoom
    {
        return MatrixRoom::query()->where('entity_type', $type)->where('entity_id', $id)
            ->whereNull('tombstoned_at')->whereNotNull('matrix_room_id')->first();
    }

    private function ref(string $kind, string $id, string $title, string $path, bool $private, bool $open, ?MatrixRoom $room, ?string $jurisdictionId): array
    {
        return [
            'kind' => $kind, 'id' => $id, 'title' => $title, 'path' => $path, 'private' => $private, 'open' => $open,
            'encrypted' => (bool) ($room?->is_encrypted ?? false),
            'matrix_room_id' => $room?->matrix_room_id,
            'jurisdiction_id' => $jurisdictionId === null ? null : (string) $jurisdictionId,
            // A formal public meeting: its floor queue and presider carry a guest's hand.
            'formal' => ! $private && $kind !== 'private',
        ];
    }

    /** The floor key of a room, or null for a room with no floor (a private group room). */
    public function floorKey(array $ref): ?string
    {
        return match ($ref['kind']) {
            'legislature' => $this->floor->key('legislature', $ref['id']),
            'court' => $this->floor->key('case', $ref['id']),
            'board' => $this->floor->key('board', $ref['id']),
            'committee' => $this->floor->key('committee_meeting', $ref['id']),
            default => null,
        };
    }

    // =========================================================================
    // Who may do what
    // =========================================================================

    /** True when this person may make a guest link to this room (G1). */
    public function mayInvite(User $user, array $ref): bool
    {
        if ($ref['encrypted']) {
            return false;
        }

        return match ($ref['kind']) {
            // W-1114: in a room of an organization only its officers bring a guest.
            'private' => ($space = SocialSpace::query()->find($ref['id'])) !== null && app(PrivateRoomService::class)->isMember($space, $user)
                && (($org = OrgRooms::organizationOf($space)) === null || OrgRooms::hosts($org, $user)),
            'board' => ($board = Board::query()->find($ref['id'])) !== null && app(BoardRoomAccess::class)->allows($user, $board),
            default => true, // a public meeting: any signed-in person may join it, so any signed-in person may invite
        };
    }

    /** True when this person decides for the whole room: the presider, the chair or the owner (G3). */
    public function isHost(?User $user, array $ref): bool
    {
        if ($user === null) {
            return false;
        }
        try {
            return match ($ref['kind']) {
                'private' => $this->hostsPrivateRoom($user, (string) $ref['id']),
                'committee' => $this->isCommitteeChair($user, $ref['id']),
                default => (bool) (app(RoomFloorService::class)->view($ref['kind'], $ref['id'], $user)['canPreside'] ?? false),
            };
        } catch (Throwable) {
            return false;
        }
    }

    /** The owner of a private room, or an officer of the organization the room belongs to (W-1114). */
    private function hostsPrivateRoom(User $user, string $id): bool
    {
        $space = SocialSpace::query()->find($id);
        $org = OrgRooms::organizationOf($space);

        return $org !== null ? OrgRooms::hosts($org, $user) : $space !== null && (string) $space->owner_user_id === (string) $user->getKey();
    }

    private function isCommitteeChair(User $user, string $meetingId): bool
    {
        $committee = CommitteeMeeting::query()->find($meetingId)?->committee()->first();
        if ($committee === null) {
            return false;
        }
        $memberId = CommitteeSeat::query()->where('committee_id', $committee->id)->live()
            ->whereHas('member', fn ($q) => $q->where('user_id', $user->getKey()))->value('member_id');

        return $memberId !== null && in_array((string) $memberId, [(string) $committee->chair_member_id, (string) $committee->alternate_member_id], true);
    }

    /** True when this person decides for this seat: a room host, or the person who made the seat's link. */
    public function mayManageSeat(User $user, GuestCallSeat $seat): bool
    {
        $ref = $this->room($seat->room_kind, (string) $seat->room_entity_id);
        if ($ref !== null && $this->isHost($user, $ref)) {
            return true;
        }

        return $seat->invite_id !== null
            && (string) Invite::withTrashed()->whereKey($seat->invite_id)->value('inviter_user_id') === (string) $user->getKey();
    }

    /**
     * The ids of every guest link this person made to this room, live or not. A link maker decides
     * for the guests of these links only (G3, G6). Cancelled and expired links count, so 'Remove all'
     * still reaches a guest whose link ended (the escape-hatch law).
     *
     * @return list<string>
     */
    private function ownLinkIds(User $user, array $ref): array
    {
        return Invite::withTrashed()->where('kind', Invite::KIND_GUEST_CALL)
            ->where('inviter_user_id', $user->getKey())
            ->where('destination->room_kind', $ref['kind'])
            ->where('destination->room_id', $ref['id'])
            ->limit(500)->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    // =========================================================================
    // Links (G1)
    // =========================================================================

    /**
     * The destination of a guest link, for InviteService::mint. Refuses a person who may not
     * invite to the room, an encrypted room, a closed room and an unknown life.
     *
     * @return array{0:string,1:?string}
     */
    public function destination(User $inviter, array $spec): array
    {
        $ref = $this->room((string) ($spec['room_kind'] ?? ''), (string) ($spec['room_id'] ?? ''));
        if ($ref === null) {
            throw new InvalidArgumentException(__('This room does not exist.'));
        }
        if ($ref['encrypted']) {
            throw new InvalidArgumentException(__('An encrypted room never takes a guest.'));
        }
        if (! $ref['open']) {
            throw new InvalidArgumentException(__('This meeting is closed.'));
        }
        if (! in_array((string) ($spec['life'] ?? 'call'), self::LIVES, true)) {
            throw new InvalidArgumentException(__('Choose how long the link works.'));
        }
        if (! $this->mayInvite($inviter, $ref)) {
            throw new InvalidArgumentException(__('You cannot invite guests to this room.'));
        }

        return [$ref['path'], $ref['title']];
    }

    /**
     * Makes a guest link. In a private room the admit switch is always on.
     *
     * @return array{0:string,1:Invite}
     */
    public function mintLink(User $host, string $kind, string $id, string $life, bool $admitEach): array
    {
        $ref = $this->room($kind, $id);

        return app(InviteService::class)->mint($host, [
            'kind' => Invite::KIND_GUEST_CALL,
            'room_kind' => $kind,
            'room_id' => $id,
            'life' => $life,
            'admit_each' => $ref !== null && $ref['private'] ? true : $admitEach,
            'ttl_days' => null,
        ]);
    }

    /** True when the guest link admits each guest by hand. A private room always does. */
    public function admitsEach(?Invite $invite, array $ref): bool
    {
        if ($ref['private'] || $invite === null) {
            return true; // a walk-in guest is always admitted by the presider
        }

        return (bool) ($invite->destination['admit_each'] ?? false);
    }

    /** The live guest links of a room. */
    private function linksQuery(array $ref)
    {
        return Invite::query()->where('kind', Invite::KIND_GUEST_CALL)
            ->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where('destination->room_kind', $ref['kind'])
            ->where('destination->room_id', $ref['id']);
    }

    /** Cancels a guest link. Its guests leave the call. Never refused by the state it clears. */
    public function cancelLink(User $actor, Invite $invite): void
    {
        abort_unless($invite->kind === Invite::KIND_GUEST_CALL, 404);
        $ref = $this->room((string) ($invite->destination['room_kind'] ?? ''), (string) ($invite->destination['room_id'] ?? ''));
        $own = (string) $invite->inviter_user_id === (string) $actor->getKey();
        abort_unless($own || ($ref !== null && $this->isHost($actor, $ref)), 403, __('Only the host or the person who made the link can cancel it.'));
        if ($invite->revoked_at === null) {
            $invite->forceFill(['revoked_at' => now()])->save();
        }
        $seats = GuestCallSeat::query()->where('invite_id', $invite->getKey())->whereIn('status', GuestCallSeat::LIVE)->limit(self::CAP_CEILING)->get();
        foreach ($seats as $seat) {
            $this->end($seat, GuestCallSeat::STATUS_LEFT, $actor);
        }
    }

    // =========================================================================
    // The guest (G2, G3, G4, G7, G8)
    // =========================================================================

    /** The most guests in one room: derived from the host, lowered by the owner's setting. */
    public function cap(): int
    {
        $derived = max(self::CAP_FLOOR, min(self::CAP_CEILING, HostCapacity::cpuCores() * self::CAP_PER_CORE));
        $owner = self::boxSetting('guest_call_cap');

        return is_numeric($owner) && (int) $owner >= 1 ? min($derived, (int) $owner) : $derived;
    }

    /** G11: true when the owner lets a person with no link join a public meeting as a guest. Off by default. */
    public static function walkInAllowed(): bool
    {
        return (bool) self::boxSetting('guest_walk_in');
    }

    /** A guest-call box setting from the one instance_settings row, or null when the column is absent. */
    public static function boxSetting(string $column): mixed
    {
        try {
            if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', $column)) {
                return null;
            }

            return DB::table('instance_settings')->whereNull('deleted_at')->value($column);
        } catch (Throwable) {
            return null;
        }
    }

    /** Saves the guest-call box settings. The owner only; the controller checks. */
    public static function saveBoxSettings(array $values): void
    {
        $row = DB::table('instance_settings')->whereNull('deleted_at')->first(['id']);
        $update = [];
        foreach (['guest_walk_in', 'guest_call_cap'] as $column) {
            if (array_key_exists($column, $values) && Schema::hasColumn('instance_settings', $column)) {
                $update[$column] = $values[$column];
            }
        }
        if ($row === null || $update === []) {
            return;
        }
        DB::table('instance_settings')->where('id', $row->id)->update($update + ['updated_at' => now()]);
    }

    /** The reason a name is refused, or null. 1 to 40 characters, no link, not a seated officer's name. */
    public function nameRefusal(string $name, array $ref): ?string
    {
        $name = trim($name);
        $length = mb_strlen($name);
        if ($length < 1 || $length > self::NAME_MAX) {
            return __('Type a name of 1 to 40 characters.');
        }
        if (preg_match('/[\p{Cc}\p{Cf}]/u', $name) === 1) {
            return __('Type a plain name.');
        }
        if (preg_match('~(https?:|www\.|://|@|\b[a-z0-9-]+\.(com|org|net|io|app|xyz|info|biz|me|co|ly|gg|tv)\b)~i', $name) === 1) {
            return __('A name cannot hold a link.');
        }
        $lower = mb_strtolower($name);
        foreach ($this->officerNames($ref) as $officer) {
            if ($officer !== '' && mb_strtolower($officer) === $lower) {
                return __('That is the name of an officer of this room. Type another name.');
            }
        }

        return null;
    }

    /** @return list<string> the public names of the seated officers of a room */
    private function officerNames(array $ref): array
    {
        $ids = $this->officers($ref);

        return $ids === [] ? [] : rescue(fn () => array_values(array_map('strval', array_filter(app(PublicRoomNames::class)->forUsers($ids)))), [], false);
    }

    /** @return list<string> the user ids of the seated officers of the body of a room; a private room has none */
    public function officers(array $ref): array
    {
        try {
            $ids = match ($ref['kind']) {
                'legislature' => LegislatureMember::query()->where('legislature_id', $ref['id'])->current()->limit(2000)->pluck('user_id')->all(),
                'board' => BoardSeat::query()->where('board_id', $ref['id'])->seated()->limit(200)->pluck('holder_user_id')->all(),
                'court' => PanelJudge::query()->whereHas('panel', fn ($q) => $q->where('case_id', $ref['id']))->limit(200)->pluck('user_id')->all(),
                'committee' => CommitteeSeat::query()->where('committee_id', CommitteeMeeting::query()->whereKey($ref['id'])->value('committee_id'))
                    ->live()->with('member:id,user_id')->limit(200)->get()->pluck('member.user_id')->all(),
                default => [],
            };

            return array_values(array_filter(array_map('strval', $ids)));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * A guest joins through a link ($invite) or walks in to a public meeting ($invite null). Returns
     * the seat. Refusals abort with the line the guest reads.
     */
    public function join(Request $request, ?Invite $invite, array $ref, string $name): GuestCallSeat
    {
        abort_if($ref['encrypted'], 403, __('This call does not take guests.'));
        abort_unless($ref['open'] && $ref['matrix_room_id'] !== null, 410, __('This call has ended.'));
        if ($invite === null) {
            abort_unless(self::walkInAllowed() && in_array($ref['kind'], self::PUBLIC_KINDS, true), 403, __('This meeting takes guests by link only.'));
        } else {
            abort_unless($invite->isLive() && $invite->kind === Invite::KIND_GUEST_CALL, 410, __('This call has ended.'));
        }
        abort_if($this->stopped($ref), 403, __('The host is not taking new guests.'));

        $browser = GuestCallSession::browserHash($request);
        $existing = GuestCallSeat::query()->where('browser_hash', $browser)
            ->where('room_kind', $ref['kind'])->where('room_entity_id', $ref['id'])
            ->when($invite !== null, fn ($q) => $q->where('invite_id', $invite->getKey()), fn ($q) => $q->whereNull('invite_id'))
            ->orderByDesc('created_at')->first();
        if ($existing !== null) {
            abort_if($existing->status === GuestCallSeat::STATUS_REMOVED, 403, __('The host ended your visit.'));
            abort_if($existing->status === GuestCallSeat::STATUS_REFUSED, 403, __('The host did not admit you.'));
        }

        if (($why = $this->nameRefusal($name, $ref)) !== null) {
            throw \Illuminate\Validation\ValidationException::withMessages(['name' => $why]);
        }
        abort_if($this->liveCount($ref) >= $this->cap() && ($existing === null || ! $existing->isLive()), 429, __('This call has no more guest places.'));

        // One call at a time: a live seat of this browser in another room ends.
        $current = GuestCallSession::seat($request);
        if ($current !== null && ($existing === null || (string) $current->getKey() !== (string) $existing->getKey())) {
            $this->end($current, GuestCallSeat::STATUS_LEFT, null);
        }

        $status = $this->admitsEach($invite, $ref) ? GuestCallSeat::STATUS_WAITING : GuestCallSeat::STATUS_ADMITTED;
        if ($existing !== null && $existing->isLive()) {
            $seat = $existing;
        } elseif ($existing !== null) {
            // A guest who left comes back on the same link: the same seat opens again.
            $existing->forceFill(['status' => $status, 'display_name' => trim($name), 'ended_at' => null, 'last_seen_at' => now(),
                'admitted_at' => $status === GuestCallSeat::STATUS_ADMITTED ? now() : null])->save();
            // The seat keeps its call identity, so an owed removal from the last visit must not reach this one.
            self::forgetPullOut($existing->identity);
            $seat = $existing;
        } else {
            $seat = GuestCallSeat::query()->create([
                'invite_id' => $invite?->getKey(),
                'room_kind' => $ref['kind'],
                'room_entity_id' => $ref['id'],
                'matrix_room_id' => $ref['matrix_room_id'],
                'display_name' => trim($name),
                'status' => $status,
                'identity' => GuestCallSeat::freshIdentity(),
                'browser_hash' => $browser,
                'address_hash' => GuestCallSession::addressHash($request),
                'user_id' => $request->user()?->getKey(),
                'admitted_at' => $status === GuestCallSeat::STATUS_ADMITTED ? now() : null,
                'last_seen_at' => now(),
            ]);
        }
        GuestCallSession::remember($request, $seat);

        return $seat;
    }

    /**
     * W-1118: a person on a telephone joins by the code of a guest link (PhoneRooms). The same rules hold as for a
     * guest in a browser: the link, the room, 'Stop new guests' and the cap. $caller names the one telephone call.
     * Returns the seat, or a sentence the caller hears.
     */
    public function joinByPhone(Invite $invite, string $caller, string $name): GuestCallSeat|string
    {
        $ref = $this->room((string) ($invite->destination['room_kind'] ?? ''), (string) ($invite->destination['room_id'] ?? ''));
        if (! $invite->isLive() || $invite->kind !== Invite::KIND_GUEST_CALL || $ref === null || $ref['encrypted'] || ! $ref['open'] || $ref['matrix_room_id'] === null) {
            return __('This call has ended.');
        }
        if ($this->stopped($ref)) {
            return __('The host is not taking new guests.');
        }
        if ($this->liveCount($ref) >= $this->cap()) {
            return __('This call has no more guest places.');
        }
        $status = $this->admitsEach($invite, $ref) ? GuestCallSeat::STATUS_WAITING : GuestCallSeat::STATUS_ADMITTED;

        return GuestCallSeat::query()->create([
            'invite_id' => $invite->getKey(), 'room_kind' => $ref['kind'], 'room_entity_id' => $ref['id'], 'matrix_room_id' => $ref['matrix_room_id'],
            'display_name' => mb_substr($name, 0, self::NAME_MAX), 'status' => $status, 'identity' => GuestCallSeat::freshIdentity(),
            // There is no browser. No session can have this value, so no page opens this seat.
            'browser_hash' => hash('sha256', 'telephone:'.$caller), 'address_hash' => null,
            'admitted_at' => $status === GuestCallSeat::STATUS_ADMITTED ? now() : null, 'last_seen_at' => now(),
        ]);
    }

    /** The seats in a room that still hold a guest place. */
    public function liveCount(array $ref): int
    {
        return GuestCallSeat::query()->where('room_kind', $ref['kind'])->where('room_entity_id', $ref['id'])
            ->whereIn('status', GuestCallSeat::LIVE)
            ->where('last_seen_at', '>=', now()->subMinutes(self::STALE_MINUTES))->count();
    }

    /**
     * The state the guest page reads every few seconds. A seat whose link was cancelled or ran
     * out, or whose meeting closed, ends here with 'This call has ended.'
     *
     * @return array<string, mixed>
     */
    public function state(GuestCallSeat $seat): array
    {
        $ref = $this->room($seat->room_kind, (string) $seat->room_entity_id);
        if ($seat->isLive()) {
            $invite = $seat->invite_id !== null ? Invite::withTrashed()->find($seat->invite_id) : null;
            $linkDead = $seat->invite_id !== null && ($invite === null || ! $invite->isLive());
            if ($ref === null || ! $ref['open'] || $ref['encrypted'] || $linkDead) {
                $this->end($seat, GuestCallSeat::STATUS_LEFT, null);
            } else {
                $seat->forceFill(['last_seen_at' => now()])->save();
            }
        }
        $key = $ref !== null ? $this->floorKey($ref) : null;
        $floor = $key !== null ? $this->floor->state($key) : ['queue' => [], 'floorHolder' => null];

        return [
            'id' => (string) $seat->getKey(),
            'status' => $seat->status,
            'name' => $seat->display_name,
            'identity' => $seat->identity,
            'has_account' => $seat->user_id !== null,
            'room' => $ref === null ? null : ['kind' => $ref['kind'], 'title' => $ref['title'], 'private' => $ref['private'], 'has_floor' => $key !== null],
            'hand_raised' => in_array($seat->identity, array_column($floor['queue'], 'handle'), true),
            'holds_floor' => $floor['floorHolder'] === $seat->identity,
            'ended' => ! $seat->isLive(),
        ];
    }

    /** The guest pass for the seat's one room (G4). 15 minutes; the page asks again. */
    public function pass(GuestCallSeat $seat): array
    {
        abort_unless($seat->isAdmitted(), 403, $seat->status === GuestCallSeat::STATUS_WAITING ? __('The host will let you in.') : $this->endLine($seat));
        $state = $this->state($seat);
        abort_if($state['ended'], 410, __('This call has ended.'));
        $ref = $this->room($seat->room_kind, (string) $seat->room_entity_id);
        abort_if($ref === null || $ref['matrix_room_id'] === null, 410, __('This call has ended.'));
        // The pass is for the room recorded on the seat when it was made, never another one.
        abort_if($seat->matrix_room_id !== null && $seat->matrix_room_id !== $ref['matrix_room_id'], 410, __('This call has ended.'));

        $minted = $this->tokens->mintGuestPass($seat->identity, $seat->publicName(), (string) $ref['matrix_room_id'], true);

        return $minted + ['sfu_url' => $minted['url']];
    }

    /** The guest raises or lowers a hand on the room's floor. */
    public function hand(GuestCallSeat $seat, bool $raise): void
    {
        abort_unless($seat->isAdmitted(), 403, $this->endLine($seat));
        $ref = $this->room($seat->room_kind, (string) $seat->room_entity_id);
        abort_unless($ref !== null && $ref['open'], 410, __('This call has ended.'));
        $key = $this->floorKey($ref);
        abort_if($key === null, 422, __('This room has no speaking queue.'));
        $raise ? $this->floor->raiseHand($key, $seat->identity, null) : $this->floor->lowerHand($key, $seat->identity);
    }

    /** A guest chat line in the room's informal discussion, sent by the box as 'Name (guest): text'. */
    public function message(GuestCallSeat $seat, string $body): void
    {
        abort_unless($seat->isAdmitted(), 403, $this->endLine($seat));
        $body = trim($body);
        abort_if($body === '' || mb_strlen($body) > self::MESSAGE_MAX, 422, __('A message holds 1 to 2,000 characters.'));
        $key = 'guest-call-message:'.$seat->getKey();
        abort_if(RateLimiter::tooManyAttempts($key, self::MESSAGES_PER_MINUTE), 429, __('Too many tries. Wait a few minutes.'));
        RateLimiter::hit($key, 60);
        abort_if($seat->matrix_room_id === null, 410, __('This call has ended.'));
        try {
            app(MatrixClientService::class)->sendGuestMessage((string) $seat->matrix_room_id, $seat->publicName(), $body, $seat->identity);
        } catch (Throwable $e) {
            report($e);
            abort(503, __('The message could not be sent. Try again.'));
        }
    }

    /** The most chat lines the guest page reads at once. */
    public const READ_LINES = 30;

    /**
     * The most chat reads one seat makes in a minute. The page reads every 5 seconds and once after
     * each line it sends, so 12 + MESSAGES_PER_MINUTE fit with room to spare. The limit is on the seat,
     * so guests who share one home or office address do not use up each other's reads.
     */
    public const READS_PER_MINUTE = 40;

    /** The cache key that holds back a second report of a failed chat read for five minutes. */
    private const READ_REPORT_KEY = 'guest-calls:chat-read-reported';

    /**
     * The recent chat lines of the seat's one room, oldest first (W-0784). The same seat check as
     * message(): an admitted seat only, and only the room recorded on the seat. Each line holds a
     * public name, the text, the time and whether this seat sent it. It never holds a call identity
     * or an account handle. A guest reads only the lines sent at or after the seat was admitted: the
     * talk of the room before the guest came stays with the members.
     *
     * @return list<array{id:string,name:?string,body:string,at:?int,guest:bool,mine:bool}>
     */
    public function messages(GuestCallSeat $seat): array
    {
        abort_unless($seat->isAdmitted(), 403, $this->endLine($seat));
        abort_if($seat->matrix_room_id === null, 410, __('This call has ended.'));
        $key = 'guest-call-chat-read:'.$seat->getKey();
        abort_if(RateLimiter::tooManyAttempts($key, self::READS_PER_MINUTE), 429, __('Too many tries. Wait a few minutes.'));
        RateLimiter::hit($key, 60);
        try {
            $events = (array) (app(MatrixClientService::class)->getMessages((string) $seat->matrix_room_id, 'b', null, self::READ_LINES)['chunk'] ?? []);
        } catch (Throwable $e) {
            // One report each five minutes: every guest page reads each 5 seconds while the chat server is down.
            if (rescue(fn () => Cache::add(self::READ_REPORT_KEY, 1, now()->addMinutes(5)), true, false)) {
                report($e);
            }
            abort(503, __('The chat cannot be read now. Try again soon.'));
        }

        // The chat server stamps each line in milliseconds. A line with no stamp is not shown.
        $since = $seat->admitted_at !== null ? $seat->admitted_at->getTimestampMs() : PHP_INT_MAX;
        $lines = [];
        foreach (array_reverse(array_slice($events, 0, self::READ_LINES)) as $event) {
            $content = is_array($event['content'] ?? null) ? $event['content'] : [];
            if (($event['type'] ?? '') !== 'm.room.message' || ! in_array($content['msgtype'] ?? '', ['m.text', 'm.notice', 'm.emote'], true)) {
                continue;
            }
            if (! isset($event['origin_server_ts']) || (int) $event['origin_server_ts'] < $since) {
                continue;
            }
            $body = (string) ($content['body'] ?? '');
            $guest = is_array($content['org.statecraft.guest'] ?? null) ? $content['org.statecraft.guest'] : null;
            $name = null;
            if ($guest !== null) {
                $name = (string) ($guest['name'] ?? '');
                // A guest line is sent as 'Name (guest): text'. The page shows the name and the text apart.
                if ($name !== '' && str_starts_with($body, $name.': ')) {
                    $body = mb_substr($body, mb_strlen($name) + 2);
                }
            }
            $lines[] = [
                'id' => (string) ($event['event_id'] ?? ''),
                'sender' => (string) ($event['sender'] ?? ''),
                'name' => $name === '' ? null : $name,
                'body' => $body,
                'at' => isset($event['origin_server_ts']) ? (int) $event['origin_server_ts'] : null,
                'guest' => $guest !== null,
                'mine' => $guest !== null && isset($guest['identity']) && (string) $guest['identity'] === $seat->identity,
            ];
        }

        // Members show their public names only. A line with no known name shows no name.
        $memberHandles = array_values(array_unique(array_column(array_filter($lines, fn ($l) => ! $l['guest']), 'sender')));
        $names = $memberHandles === [] ? [] : (array) rescue(fn () => app(PublicRoomNames::class)->forHandles($memberHandles), [], false);

        return array_map(function (array $line) use ($names) {
            if (! $line['guest']) {
                $line['name'] = isset($names[$line['sender']]) ? (string) $names[$line['sender']] : null;
            }
            unset($line['sender']);

            return $line;
        }, $lines);
    }

    /** The guest leaves. */
    public function leave(GuestCallSeat $seat): void
    {
        if ($seat->isLive()) {
            $this->end($seat, GuestCallSeat::STATUS_LEFT, null);
        }
    }

    /** The line a guest reads when the seat is not admitted. */
    public function endLine(GuestCallSeat $seat): string
    {
        return match ($seat->status) {
            GuestCallSeat::STATUS_REMOVED => __('The host ended your visit.'),
            GuestCallSeat::STATUS_REFUSED => __('The host did not admit you.'),
            GuestCallSeat::STATUS_WAITING => __('The host will let you in.'),
            default => __('This call has ended.'),
        };
    }

    // =========================================================================
    // The host (G3, G6)
    // =========================================================================

    public function admit(User $host, GuestCallSeat $seat): void
    {
        abort_unless($this->mayManageSeat($host, $seat), 403, __('Only the host admits guests.'));
        abort_unless($seat->status === GuestCallSeat::STATUS_WAITING, 409, __('This guest is not waiting.'));
        $seat->forceFill(['status' => GuestCallSeat::STATUS_ADMITTED, 'admitted_at' => now(), 'decided_by_user_id' => $host->getKey()])->save();
    }

    public function refuse(User $host, GuestCallSeat $seat): void
    {
        abort_unless($this->mayManageSeat($host, $seat), 403, __('Only the host admits guests.'));
        if ($seat->status === GuestCallSeat::STATUS_WAITING) {
            $seat->forceFill(['status' => GuestCallSeat::STATUS_REFUSED, 'ended_at' => now(), 'decided_by_user_id' => $host->getKey()])->save();
        }
    }

    /** Remove: the seat ends first, then the call server takes the guest out. Never refused by the seat's state. */
    public function remove(User $host, GuestCallSeat $seat): void
    {
        abort_unless($this->mayManageSeat($host, $seat), 403, __('Only the host removes guests.'));
        $this->end($seat, GuestCallSeat::STATUS_REMOVED, $host);
    }

    /** Mutes the published tracks of one guest on the call server. */
    public function mute(User $host, GuestCallSeat $seat): int
    {
        abort_unless($this->mayManageSeat($host, $seat), 403, __('Only the host mutes guests.'));
        abort_if($seat->matrix_room_id === null, 410, __('This call has ended.'));
        try {
            return app(LiveKitRoomAdmin::class)->muteAll((string) $seat->matrix_room_id, $seat->identity);
        } catch (Throwable $e) {
            report($e);
            abort(503, __('The call server did not answer. Try again.'));
        }
    }

    /**
     * 'Remove all guests'. The room host removes every guest of the room. A person who made a link
     * removes the guests of their own links only (G3, G6).
     */
    public function removeAll(User $host, array $ref): int
    {
        $isHost = $this->isHost($host, $ref);
        $own = $isHost ? [] : $this->ownLinkIds($host, $ref);
        abort_unless($isHost || $own !== [], 403, __('Only the host removes guests.'));
        $seats = GuestCallSeat::query()->where('room_kind', $ref['kind'])->where('room_entity_id', $ref['id'])
            ->whereIn('status', GuestCallSeat::LIVE)
            ->when(! $isHost, fn ($q) => $q->whereIn('invite_id', $own))
            ->limit(500)->get();
        foreach ($seats as $seat) {
            $this->end($seat, GuestCallSeat::STATUS_REMOVED, $host);
        }

        return $seats->count();
    }

    /** 'Stop new guests' on or off for a room. The room host only: it holds for every link to the room (G6). */
    public function stop(User $host, array $ref, bool $stopped): void
    {
        abort_unless($this->isHost($host, $ref), 403, __('Only the host stops new guests.'));
        $row = DB::table('guest_call_rooms')->where('room_kind', $ref['kind'])->where('room_entity_id', $ref['id'])->first();
        $values = ['stopped_at' => $stopped ? now() : null, 'stopped_by_user_id' => $stopped ? $host->getKey() : null, 'updated_at' => now()];
        if ($row === null) {
            DB::table('guest_call_rooms')->insert($values + ['id' => (string) \Illuminate\Support\Str::uuid(), 'room_kind' => $ref['kind'], 'room_entity_id' => $ref['id'], 'created_at' => now()]);
        } else {
            DB::table('guest_call_rooms')->where('id', $row->id)->update($values);
        }
    }

    public function stopped(array $ref): bool
    {
        return DB::table('guest_call_rooms')->where('room_kind', $ref['kind'])->where('room_entity_id', $ref['id'])->whereNotNull('stopped_at')->exists();
    }

    /**
     * The host panel of a room for this person: whether they may invite and decide, the switch
     * states, their live links (with the stable box address) and the guests.
     *
     * @return array<string, mixed>
     */
    public function panel(User $user, array $ref, Request $request): array
    {
        $host = $this->isHost($user, $ref);
        // A link maker manages the guests of every link they made here, live or not (the escape-hatch law).
        $own = $host ? [] : $this->ownLinkIds($user, $ref);
        $manage = $host || $own !== [];
        // A private room or a closed board shows its panel only to a person who may enter it, its
        // host and a person who made a link to it. Anyone else reads 'This room does not exist.',
        // the same answer as an unknown id, so the panel never tells the room's name (W-0782).
        $entitled = $this->mayInvite($user, ['encrypted' => false] + $ref);
        abort_if($ref['private'] && ! $host && ! $manage && ! $entitled, 404, __('This room does not exist.'));
        $mayInvite = $ref['open'] && ! $ref['encrypted'] && $entitled;
        $links = $this->linksQuery($ref)->when(! $host, fn ($q) => $q->where('inviter_user_id', $user->getKey()))
            ->orderByDesc('created_at')->limit(20)->get();
        $seats = ! $manage ? collect() : GuestCallSeat::query()->where('room_kind', $ref['kind'])->where('room_entity_id', $ref['id'])
            ->whereIn('status', GuestCallSeat::LIVE)
            ->where('last_seen_at', '>=', now()->subMinutes(self::STALE_MINUTES))
            ->when(! $host, fn ($q) => $q->whereIn('invite_id', $own))
            ->orderBy('created_at')->limit(self::CAP_CEILING)->get();

        return [
            'room' => ['kind' => $ref['kind'], 'id' => $ref['id'], 'title' => $ref['title'], 'private' => $ref['private']],
            'can_invite' => $mayInvite,
            'can_manage' => $manage,
            'is_host' => $host,
            // 'Stop new guests' holds for the whole room, so only the room host sees it (G6).
            'can_stop' => $host,
            'admit_locked' => $ref['private'],
            'encrypted' => $ref['encrypted'],
            'stopped' => $this->stopped($ref),
            'cap' => $this->cap(),
            'secure' => $request->isSecure(),
            'links' => $links->map(fn (Invite $invite) => [
                'id' => (string) $invite->getKey(),
                'url' => BoxAddress::link('/i/'.$invite->handle, $request),
                'note' => BoxAddress::note($request),
                'life' => (string) ($invite->destination['life'] ?? 'call'),
                'admit_each' => $this->admitsEach($invite, $ref),
                'expires_at' => $invite->expires_at?->toIso8601String(),
                // W-1118: the number and the code of a caller, for a link this person made.
                'phone' => (string) $invite->inviter_user_id === (string) $user->getKey() ? app(PhoneRooms::class)->line($user, $invite) : null,
            ])->values()->all(),
            'waiting' => $seats->where('status', GuestCallSeat::STATUS_WAITING)->map(fn ($s) => $this->seatRow($s))->values()->all(),
            'guests' => $seats->where('status', GuestCallSeat::STATUS_ADMITTED)->map(fn ($s) => $this->seatRow($s))->values()->all(),
        ];
    }

    /** The most seats the owner's list shows at once. */
    public const OWNER_LIST_MAX = 200;

    /**
     * G8: the live guest seats of the whole box, for the owner's node page. Newest first, bounded.
     * The controller checks that the person is the owner.
     *
     * @return array{seats: list<array<string, mixed>>, more: bool, walk_in: bool, cap: int}
     */
    public function ownerList(): array
    {
        $rows = GuestCallSeat::query()->whereIn('status', GuestCallSeat::LIVE)
            ->where('last_seen_at', '>=', now()->subMinutes(self::STALE_MINUTES))
            ->orderByDesc('created_at')->limit(self::OWNER_LIST_MAX + 1)->get();
        $more = $rows->count() > self::OWNER_LIST_MAX;
        $rooms = [];
        $seats = $rows->take(self::OWNER_LIST_MAX)->map(function (GuestCallSeat $seat) use (&$rooms) {
            $key = $seat->room_kind.':'.$seat->room_entity_id;
            if (! array_key_exists($key, $rooms)) {
                $rooms[$key] = $this->room($seat->room_kind, (string) $seat->room_entity_id);
            }
            $ref = $rooms[$key];

            return $this->seatRow($seat) + [
                'room' => ['kind' => $seat->room_kind, 'title' => $ref['title'] ?? null, 'path' => $ref['path'] ?? null],
                'by_link' => $seat->invite_id !== null,
                'since' => $seat->created_at?->toIso8601String(),
            ];
        })->values()->all();

        return ['seats' => $seats, 'more' => $more, 'walk_in' => self::walkInAllowed(), 'cap' => $this->cap()];
    }

    /** The owner ends a guest seat from the node page. The controller checks that the person is the owner. */
    public function removeAsOwner(User $owner, GuestCallSeat $seat): void
    {
        $this->end($seat, GuestCallSeat::STATUS_REMOVED, $owner);
    }

    private function seatRow(GuestCallSeat $seat): array
    {
        return ['id' => (string) $seat->getKey(), 'name' => $seat->display_name, 'identity' => $seat->identity, 'status' => $seat->status, 'has_account' => $seat->user_id !== null];
    }

    // =========================================================================
    // Ends, the sweep and registration
    // =========================================================================

    /** Ends a seat: the record first, then the floor and the call server. A call server error never undoes the record. */
    public function end(GuestCallSeat $seat, string $status, ?User $by): void
    {
        $wasLive = $seat->isLive();
        $seat->forceFill(['status' => $status, 'ended_at' => $seat->ended_at ?? now(), 'decided_by_user_id' => $by?->getKey() ?? $seat->decided_by_user_id])->save();
        if (! $wasLive && $status !== GuestCallSeat::STATUS_REMOVED) {
            return;
        }
        $this->release($seat);
    }

    /**
     * Lowers the seat's hand and takes the guest out of the call server. A call server error is
     * reported, never thrown: the seat goes on the retry list for the next sweep, and false comes back.
     * With $ask false the call server is known to be down: the seat goes on the retry list at once,
     * with no call to the server, and false comes back.
     */
    private function release(GuestCallSeat $seat, bool $ask = true): bool
    {
        $ref = $this->room($seat->room_kind, (string) $seat->room_entity_id);
        $key = $ref !== null ? $this->floorKey($ref) : null;
        if ($key !== null) {
            rescue(fn () => $this->floor->lowerHand($key, $seat->identity), null, false);
        }
        // A box with no call server set up has nobody in a call to take out.
        if ($seat->matrix_room_id === null || ! self::callServerSetUp()) {
            return true;
        }
        if (! $ask) {
            self::owePullOut((string) $seat->matrix_room_id, $seat->identity);

            return false;
        }
        try {
            app(LiveKitRoomAdmin::class)->removeParticipant((string) $seat->matrix_room_id, $seat->identity);

            return true;
        } catch (Throwable $e) {
            report($e);
            self::owePullOut((string) $seat->matrix_room_id, $seat->identity);

            return false;
        }
    }

    /** True when the box holds the call server key and secret (the same test as LiveKitRoomAdmin). */
    private static function callServerSetUp(): bool
    {
        return (string) config('matrix.livekit.api_key') !== '' && (string) config('matrix.livekit.api_secret') !== '';
    }

    /** The cache key of the seats whose guest the call server has not yet taken out. */
    public const PULL_OUT_KEY = 'guest-calls:owed-pull-outs';

    /** The most entries on the retry list. The oldest entry goes first when the list is full. */
    public const PULL_OUT_MAX = 500;

    /** How long the retry list lives after its last write, in days. Each write and each failed retry renews it. */
    public const PULL_OUT_DAYS = 7;

    /**
     * Changes the retry list under a short cache lock, so a host removal and the sweep never write
     * over each other. A cache store with no lock, or a lock wait that runs out, still makes the
     * change: a lost entry costs less than a lost removal record.
     *
     * @param  callable(array<string, string>): (array<string, string>|null)  $change  null means no write
     */
    private static function changeOwed(callable $change): void
    {
        rescue(function () use ($change) {
            $apply = function () use ($change) {
                $owed = (array) Cache::get(self::PULL_OUT_KEY, []);
                $next = $change($owed);
                if ($next !== null) {
                    Cache::put(self::PULL_OUT_KEY, $next, now()->addDays(self::PULL_OUT_DAYS));
                }
            };
            if (! Cache::getStore() instanceof \Illuminate\Contracts\Cache\LockProvider) {
                $apply();

                return;
            }
            try {
                Cache::lock(self::PULL_OUT_KEY.':lock', 5)->block(3, $apply);
            } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
                $apply();
            }
        }, null, false);
    }

    /** Puts one guest on the retry list: the call server did not answer when the seat ended. */
    private static function owePullOut(string $room, string $identity): void
    {
        self::changeOwed(function (array $owed) use ($room, $identity) {
            unset($owed[$identity]); // a new entry goes to the end, so the oldest entry goes first
            $owed[$identity] = $room;

            return count($owed) > self::PULL_OUT_MAX ? array_slice($owed, -self::PULL_OUT_MAX, null, true) : $owed;
        });
    }

    /** @return array<string, string> identity => call room, the guests the call server still owes a removal */
    public static function owedPullOuts(): array
    {
        return (array) rescue(fn () => Cache::get(self::PULL_OUT_KEY, []), [], false);
    }

    /**
     * Asks the call server again for each owed removal, oldest first. Stops at the first error: the
     * call server is still down, so the rest wait for the next run. Returns false when it stopped.
     */
    private function payOwedPullOuts(float $deadline): bool
    {
        $owed = self::owedPullOuts();
        if ($owed === []) {
            return true;
        }
        // A guest who came back on the same seat is in the call again: that removal is no longer owed.
        $back = GuestCallSeat::query()->whereIn('identity', array_map('strval', array_keys($owed)))
            ->whereIn('status', GuestCallSeat::LIVE)->pluck('identity')->map(fn ($i) => (string) $i)->all();
        foreach ($back as $identity) {
            self::forgetPullOut($identity);
            unset($owed[$identity]);
        }
        foreach ($owed as $identity => $room) {
            if (microtime(true) >= $deadline) {
                return false;
            }
            try {
                app(LiveKitRoomAdmin::class)->removeParticipant((string) $room, (string) $identity);
            } catch (Throwable $e) {
                report($e);
                // Renew the list's life: a call server that stays down never loses the owed removals.
                self::changeOwed(fn (array $now) => $now === [] ? null : $now);

                return false;
            }
            self::forgetPullOut((string) $identity);
        }

        return true;
    }

    /** Takes one guest off the retry list. Read again before the write: an end that failed meanwhile stays on it. */
    private static function forgetPullOut(string $identity): void
    {
        self::changeOwed(function (array $owed) use ($identity) {
            if (! array_key_exists($identity, $owed)) {
                return null;
            }
            unset($owed[$identity]);

            return $owed;
        });
    }

    /** The longest one sweep run works, in seconds, before it stops and leaves the rest to the next run. */
    public const SWEEP_SECONDS = 60;

    /**
     * The scheduled sweep (G7): live seats whose page stopped checking, or whose link was cancelled
     * or ran out, become 'left'. Bounded: batches of $batch rows, at most $maxBatches per run, at
     * most $seconds of work per run, each seat its own guarded update. A pass is checked only when a
     * guest connects, so a guest who is still connected stays in the call until the call server
     * removes them: each seat that ends here then has its hand lowered and is taken out of the call
     * server, the same as Remove. The record comes first; a call server error never undoes it.
     *
     * When the call server does not answer, the run asks it nothing more. It still ends every stale
     * seat in the record, and each of those guests goes on the retry list. So a down call server
     * costs one wait per run, not one wait per seat, and no stale seat stays live. Each run first asks
     * again for the owed removals of earlier runs.
     */
    public function sweep(int $batch = 500, int $maxBatches = 20, int $seconds = self::SWEEP_SECONDS): int
    {
        if (! self::available()) {
            return 0;
        }
        $deadline = microtime(true) + max(1, $seconds);
        // False when the call server did not answer or the time ran out: ask it nothing more this run.
        $ask = $this->payOwedPullOuts($deadline);
        $total = 0;
        for ($i = 0; $i < $maxBatches; $i++) {
            $stale = GuestCallSeat::query()->whereIn('status', GuestCallSeat::LIVE)
                ->where(function ($q) {
                    $q->where('last_seen_at', '<', now()->subMinutes(self::STALE_MINUTES))
                        ->orWhereNull('last_seen_at')
                        ->orWhereIn('invite_id', Invite::withTrashed()->select('id')->where('kind', Invite::KIND_GUEST_CALL)
                            ->where(fn ($d) => $d->whereNotNull('revoked_at')->orWhere('expires_at', '<', now())->orWhereNotNull('deleted_at')));
                })
                ->orderBy('id')->limit($batch)->get();
            if ($stale->isEmpty()) {
                break;
            }
            foreach ($stale as $seat) {
                if ($ask && microtime(true) >= $deadline) {
                    return $total;
                }
                // Guarded on the live status: a seat a host ended in the meantime keeps that end.
                $changed = GuestCallSeat::query()->whereKey($seat->getKey())->whereIn('status', GuestCallSeat::LIVE)
                    ->update(['status' => GuestCallSeat::STATUS_LEFT, 'ended_at' => now(), 'updated_at' => now()]);
                if ($changed === 0) {
                    continue;
                }
                $total++;
                if (! $this->release($seat, $ask)) {
                    $ask = false; // the call server did not answer: the rest go on the retry list
                }
            }
            if ($stale->count() < $batch) {
                break;
            }
        }

        return $total;
    }

    /**
     * G10: a guest made an account (or signed in) during the call. The seat keeps its place and its
     * call identity, so the media never drops; user_id is written. Only a NEW account gets the link
     * recorded on it (attribution, through InviteService::consume, G10). An existing account that
     * signs in keeps the seat, and its inviter, the link's use count and the audit chain stay as
     * they are.
     */
    public function linkToUser(GuestCallSeat $seat, User $user, bool $newAccount): void
    {
        if ($seat->user_id !== null) {
            return;
        }
        $seat->forceFill(['user_id' => $user->getKey()])->save();
        if ($newAccount && $seat->invite_id !== null && ($invite = Invite::query()->find($seat->invite_id)) !== null) {
            rescue(fn () => app(InviteService::class)->consume($invite, $user), null, false);
        }
    }
}
