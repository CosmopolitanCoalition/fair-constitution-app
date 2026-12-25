<?php

namespace App\Services\Broadcast;

use App\Models\FederationPeer;
use App\Models\MatrixRoom;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Integrations\Integrations;
use App\Services\Matrix\LiveKitTokenService;
use App\Services\Matrix\MatrixPostingGateService;
use App\Services\Rooms\LiveKitRoomAdmin;
use App\Support\ShortLinks;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Work row W-0545, between two boxes: a co-host broadcasts a room of another box from the own box.
 *
 * The room is on the box of the host. A person of another box is in that room and wants to send it
 * to the own accounts. The picture and the sound go from the browser of that person to the own box,
 * and the own box sends them to the own accounts. No stream key and no account name leaves that box.
 *
 * The question. The box of the person asks the box of the room. The host of the room allows or
 * refuses. The public square and halls of a place have no host: the answer there is yes at once, the
 * same as for a person of that box. Every other room (of an institution, an organization or a case)
 * takes no question, the same as for a person of that box. The answer goes back to the asking box,
 * and again each minute until that box took it.
 *
 * The call. A person who was allowed gets a short pass for the call of that one room from the box of
 * the room, so the own browser has the picture to send. A refusal takes the person out of the call.
 *
 * Live. A broadcast starts on the asking box only after the box of the room said yes to this start.
 * The box of the room then lists the person with everyone who is live from the room.
 *
 * The end, from both sides. The person stops: the asking box tells the box of the room. The host
 * ends it: the box of the room tells the asking box, which stops the broadcast, and the person
 * cannot start again until the host allows it. The owner of the box of the room can end it too.
 *
 * The lease. The asking box says each minute that the broadcast still runs. With no news for
 * LEASE_SECONDS the person leaves the live list, and the asking box ends the broadcast: a room is
 * never sent out when its people cannot see that it is.
 *
 * Every message is signed on the peer channel. The peer is the box the signature names.
 */
class Cohosts
{
    public const WIRE_PATH = '/api/federation/cohost';

    public const LEASE_SECONDS = 240;

    /** The most requests one room keeps from other boxes. */
    public const MAX_REQUESTS = 50;

    /** The seconds the asking box keeps the answer of the box of the room before it asks again. */
    public const FRESH_SECONDS = 10;

    /** The seconds a pass for the call is good for joining. The page asks for a new one at each join. */
    public const PASS_SECONDS = 120;

    public function __construct(private readonly FederationClient $client, private readonly MatrixPostingGateService $gate) {}

    public static function ready(): bool
    {
        return Schema::hasTable('room_cohosts');
    }

    // ── The person on the asking box ─────────────────────────────────────────────────────────

    /** The box that holds this room, when it is another box that is connected to this one. Null for a room of this box. */
    public function away(string $room): ?FederationPeer
    {
        if (! self::ready() || preg_match('/^![^:\s]+:([^\s]+)$/', $room, $m) !== 1) {
            return null;
        }
        $server = strtolower($m[1]);
        if ($server === strtolower((string) config('matrix.server_name')) || DB::table('matrix_rooms')->where('matrix_room_id', $room)->exists()) {
            return null;
        }

        return FederationPeer::query()->orderBy('id')->limit(500)->get()
            ->first(fn (FederationPeer $p) => $p->isTrusted() && trim((string) $p->url) !== '' && $p->matrixServerName() === $server);
    }

    /** The request of this person for this room, or null. */
    public function mine(string $userId, string $room): ?object
    {
        return ! self::ready() ? null : DB::table('room_cohosts')->where('direction', 'out')->where('user_id', $userId)->where('room', $room)->first();
    }

    /**
     * Asks the host of a room on another box. The room is named by its room id, or by the address of its
     * page on that box. Gives the state of the request, or one plain sentence.
     *
     * @return array{state: string, id: string}|array{error: string}
     */
    public function ask(User $user, string $asked): array
    {
        $asked = trim($asked);
        $room = str_starts_with($asked, '!') ? $asked : '';
        $path = null;
        if ($room !== '') {
            $peer = $this->away($room);
            if ($peer === null) {
                return ['error' => str_ends_with(strtolower($room), ':'.strtolower((string) config('matrix.server_name')))
                    ? __('This room is on this box. You do not need to ask here.')
                    : __('This address is not a room on a box that is connected to this box.')];
            }
        } else {
            [$peer, $path] = $this->byAddress($asked);
            if ($peer === null) {
                return ['error' => __('This address is not a room on a box that is connected to this box.')];
            }
        }
        $uid = (string) $user->getKey();
        $row = $room !== '' ? $this->mine($uid, $room) : null;
        $ref = $row->ref ?? (string) Str::uuid();
        $name = mb_substr((string) ($user->display_name ?: $user->name), 0, 160);
        $answer = $this->post($peer, ['op' => 'ask', 'ref' => $ref] + ($path === null ? ['room' => $room] : ['address' => $path]) + ['person' => $this->gate->matrixUserId($user), 'name' => $name]);
        $state = (string) ($answer['state'] ?? '');
        if (! in_array($state, ['asked', 'allowed', 'refused'], true)) {
            return ['error' => match ($state) {
                'no_room' => __(':name does not hold this room.', ['name' => self::nameOf($peer)]),
                'busy' => __('Too many people have asked for this room. Try again later.'),
                '' => __(':name did not answer. Try again in a moment.', ['name' => self::nameOf($peer)]),
                default => __(':name cannot take this question yet.', ['name' => self::nameOf($peer)]),
            }];
        }
        if ($path !== null) {
            $room = is_string($answer['room'] ?? null) ? $answer['room'] : '';
            // The room id must name the box that answered. A box cannot hand out the room of another box.
            if (strlen($room) > 255 || ! str_starts_with($room, '!') || ! str_ends_with(strtolower($room), ':'.$peer->matrixServerName())) {
                return ['error' => __(':name cannot take this question yet.', ['name' => self::nameOf($peer)])];
            }
        }
        $values = ['peer_server_id' => (string) $peer->server_id, 'peer_name' => self::nameOf($peer), 'person_name' => $name, 'ref' => $ref, 'status' => $state,
            'room_title' => self::titleIn($answer), 'updated_at' => now()];
        $mine = fn () => DB::table('room_cohosts')->where('direction', 'out')->where('user_id', $uid)->where('room', $room);
        if ($mine()->update($values) === 0) {
            DB::table('room_cohosts')->insertOrIgnore($values + ['id' => (string) Str::uuid(), 'direction' => 'out', 'room' => $room, 'user_id' => $uid, 'created_at' => now()]);
        }
        Cache::forget(self::freshKey($ref));

        return ['state' => $state, 'id' => (string) $mine()->value('id')];
    }

    /**
     * The connected box and the path that a pasted page address names.
     *
     * @return array{0: ?FederationPeer, 1: string}
     */
    private function byAddress(string $address): array
    {
        $parts = strlen($address) <= 500 ? parse_url(str_contains($address, '://') ? $address : 'https://'.$address) : false;
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! is_array($parts) || $host === '' || ! self::ready()) {
            return [null, ''];
        }
        $peer = FederationPeer::query()->orderBy('id')->limit(500)->get()
            ->first(fn (FederationPeer $p) => $p->isTrusted() && trim((string) $p->url) !== '' && in_array($host, [strtolower((string) parse_url((string) $p->url, PHP_URL_HOST)), $p->matrixServerName()], true));

        return [$peer, (string) ($parts['path'] ?? '').(isset($parts['query']) ? '?'.$parts['query'] : '')];
    }

    /** @return list<array{id: string, room: string, title: ?string, box: string, state: string}> the person's own requests, for the page that lists them */
    public function requests(User $user): array
    {
        if (! self::ready()) {
            return [];
        }

        return DB::table('room_cohosts')->where('direction', 'out')->where('user_id', $user->getKey())->where('status', '!=', 'withdrawn')->orderByDesc('updated_at')->limit(self::MAX_REQUESTS)->get()
            ->map(fn ($r) => ['id' => (string) $r->id, 'room' => (string) $r->room, 'title' => $r->status === 'allowed' ? $r->room_title : null, 'box' => (string) $r->peer_name, 'state' => (string) $r->status])->all();
    }

    /**
     * A pass for the call of the room on the other box, for a person the host allowed.
     *
     * @return array{token: string, sfu_url: string, room: string, identity: string}|array{error: string}
     */
    public function pass(User $user, string $id): array
    {
        $row = self::ready() && Str::isUuid($id) ? DB::table('room_cohosts')->where('id', $id)->where('direction', 'out')->where('user_id', $user->getKey())->first() : null;
        if ($row === null || $row->status !== 'allowed') {
            return ['error' => 'refused'];
        }
        $peer = $this->peer((string) $row->peer_server_id);
        $said = $peer ? $this->post($peer, ['op' => 'join', 'ref' => $row->ref]) : null;
        $state = $said['state'] ?? null;
        if (in_array($state, ['asked', 'refused', 'withdrawn'], true)) {
            $this->took($row, $state);

            return ['error' => 'refused'];
        }
        if ($state !== 'pass' || ! is_string($said['token'] ?? null) || ! is_string($said['url'] ?? null) || ! in_array(strtolower((string) parse_url($said['url'], PHP_URL_SCHEME)), ['ws', 'wss', 'http', 'https'], true)) {
            return ['error' => 'unavailable'];
        }

        return ['token' => $said['token'], 'sfu_url' => $said['url'], 'room' => (string) $row->room, 'identity' => $this->gate->matrixUserId($user)];
    }

    /** The person takes the question back. A broadcast under it ends. */
    public function withdraw(User $user, string $id): bool
    {
        $row = self::ready() && Str::isUuid($id) ? DB::table('room_cohosts')->where('id', $id)->where('direction', 'out')->where('user_id', $user->getKey())->first() : null;
        if ($row === null) {
            return false;
        }
        $this->endUnder($row, 'owner');
        // A refusal of the host stays. Taking the question back does not remove it.
        if ($row->status !== 'refused') {
            DB::table('room_cohosts')->where('id', $row->id)->update(['status' => 'withdrawn', 'updated_at' => now()]);
        }
        if (($peer = $this->peer((string) $row->peer_server_id)) !== null) {
            $this->post($peer, ['op' => 'withdraw', 'ref' => $row->ref]);
        }
        Cache::forget(self::freshKey((string) $row->ref));

        return true;
    }

    /**
     * Before a broadcast of a room on another box starts: the box of the room must say yes to this start.
     * Null when it did, or one plain sentence.
     *
     * @param  list<array<string, mixed>>  $places  the kept targets of the broadcast
     */
    public function open(object $row, string $broadcastId, array $places, bool $onNode, ?string $watchUrl): ?string
    {
        $name = (string) $row->peer_name;
        if ($row->status === 'refused') {
            return __(Broadcasts::REFUSED);
        }
        if ($row->status !== 'allowed') {
            return __('The host of this room has not allowed your broadcast yet.');
        }
        $peer = $this->peer((string) $row->peer_server_id);
        $answer = $peer ? $this->post($peer, [
            'op' => 'live', 'ref' => $row->ref, 'broadcast' => $broadcastId,
            // The kind of each place only. The names a person gave their accounts stay here.
            'services' => array_map(fn ($p) => StreamTargets::serviceOf((array) $p), $places),
            'on_box' => $onNode, 'watch' => $onNode ? $watchUrl : null,
        ]) : null;
        $state = (string) ($answer['state'] ?? '');
        if ($state === 'live') {
            Cache::forget(self::freshKey((string) $row->ref));
            DB::table('room_cohosts')->where('id', $row->id)->update(['lease_until' => now()->addSeconds(self::LEASE_SECONDS)]);

            return null;
        }
        if (in_array($state, ['asked', 'refused', 'withdrawn'], true)) {
            DB::table('room_cohosts')->where('id', $row->id)->update(['status' => $state, 'updated_at' => now()]);
        }

        return match ($state) {
            'refused' => __(Broadcasts::REFUSED),
            'asked', 'withdrawn' => __('The host of this room has not allowed your broadcast yet.'),
            default => __(':name did not answer. Your broadcast did not start.', ['name' => $name]),
        };
    }

    /** Tells the box of the room that this broadcast ended. When it does not hear it, its lease runs out. */
    public function close(object $broadcast): void
    {
        $row = self::ready() ? DB::table('room_cohosts')->where('id', $broadcast->cohost_id)->where('direction', 'out')->first() : null;
        $peer = $row ? $this->peer((string) $row->peer_server_id) : null;
        if ($peer !== null) {
            $this->post($peer, ['op' => 'ended', 'ref' => $row->ref, 'broadcast' => (string) $broadcast->id]);
        }
        if ($row !== null) {
            Cache::forget(self::freshKey((string) $row->ref));
        }
    }

    /**
     * What the room page of the asking box shows for a room on another box: the box, the state of the
     * request and who is live there. Null for a room of this box.
     *
     * @return array{id: ?string, box: string, state: string, live: list<array<string, mixed>>}|null
     */
    public function awayView(User $user, string $room): ?array
    {
        $peer = $this->away($room);
        if ($peer === null) {
            return null;
        }
        $row = $this->mine((string) $user->getKey(), $room);
        if ($row === null || $row->status === 'withdrawn') {
            return ['id' => null, 'box' => self::nameOf($peer), 'state' => 'none', 'live' => []];
        }
        $said = Cache::remember(self::freshKey((string) $row->ref), self::FRESH_SECONDS, fn () => $this->post($peer, ['op' => 'state', 'ref' => $row->ref]) ?? []);
        $state = in_array($said['state'] ?? null, ['asked', 'allowed', 'refused', 'withdrawn'], true) ? $said['state'] : $row->status;
        if ($state !== $row->status) {
            $this->took($row, $state);
        }
        if ($state === 'withdrawn') { // the box of the room holds no request any more: the person can ask again
            return ['id' => null, 'box' => self::nameOf($peer), 'state' => 'none', 'live' => []];
        }
        $live = [];
        foreach (array_slice(is_array($said['live'] ?? null) ? $said['live'] : [], 0, 50) as $i => $b) {
            if (is_array($b) && is_string($b['by'] ?? null)) {
                $live[] = ['id' => 'away-'.$i, 'away' => true, 'mine' => false, 'room' => $room, 'status' => 'live', 'can_end' => false, 'on_node' => false, 'watch_url' => null,
                    'by' => mb_substr($b['by'], 0, 160), 'box' => mb_substr(is_string($b['box'] ?? null) ? $b['box'] : self::nameOf($peer), 0, 160),
                    'places' => array_values(array_map(fn ($p) => mb_substr((string) $p, 0, 80), array_slice(array_filter((array) ($b['places'] ?? []), 'is_string'), 0, 10)))];
            }
        }

        // Work row W-1119: a person of this box is told that the room is recorded on its own box.
        return ['id' => (string) $row->id, 'box' => self::nameOf($peer), 'state' => $state, 'live' => $live, 'recorded' => $state === 'allowed' && ($said['recorded'] ?? false) === true];
    }

    // ── The host, on the box of the room ─────────────────────────────────────────────────────

    /**
     * Who answers a question about this room of this box: 'open' for the public square and halls of a place,
     * 'host' for a private room with an owner. Null for every other room: it takes no question. This is the
     * same line the room gate draws for a person of this box (MatrixPostingGateService).
     */
    private static function kindOf(string $room): ?string
    {
        $row = MatrixRoom::query()->where('matrix_room_id', $room)->whereNull('tombstoned_at')->first();

        return match (true) {
            $row === null => null,
            (bool) $row->is_public && $row->room_type === MatrixRoom::ROOM_COMMONS && $row->entity_type === MatrixRoom::ENTITY_JURISDICTION
                && in_array($row->space_type, [MatrixRoom::SPACE_PUBLIC_SQUARE, MatrixRoom::SPACE_HALLS], true) => 'open',
            ! $row->is_public && $row->room_type === MatrixRoom::ROOM_USER_PRIVATE && self::hostOf($room) !== null => 'host',
            default => null,
        };
    }

    /** The room a page address of this box names, or null. */
    private static function roomAt(string $address): ?string
    {
        $path = (string) parse_url('https://box'.$address, PHP_URL_PATH);
        $parts = explode('/', trim($path, '/'));
        if (count($parts) === 3 && [$parts[0], $parts[1]] === ['civic', 'rooms']) {
            $space = ShortLinks::isUuid($parts[2]) ? $parts[2] : ShortLinks::idFor('room', $parts[2]);

            return $space === null ? null : MatrixRoom::query()->where('entity_type', MatrixRoom::ENTITY_SOCIAL_SPACE)->where('entity_id', $space)->whereNull('tombstoned_at')->value('matrix_room_id');
        }
        if (count($parts) === 3 && [$parts[0], $parts[1]] === ['civic', 'commons'] && in_array($parts[2], ['square', 'halls'], true)) {
            parse_str((string) parse_url('https://box'.$address, PHP_URL_QUERY), $query);
            $place = is_string($query['jurisdiction'] ?? null) ? $query['jurisdiction'] : '';
            $id = Str::isUuid($place) ? $place : ($place !== '' ? DB::table('jurisdictions')->where('slug', $place)->value('id') : null);

            return $id === null ? null : MatrixRoom::query()->where('entity_type', MatrixRoom::ENTITY_JURISDICTION)->where('entity_id', $id)
                ->where('space_type', $parts[2] === 'square' ? MatrixRoom::SPACE_PUBLIC_SQUARE : MatrixRoom::SPACE_HALLS)->whereNull('tombstoned_at')->value('matrix_room_id');
        }

        return null;
    }

    /** The name of the room, for a person who may enter it. */
    private static function titleOf(string $room): ?string
    {
        $row = DB::table('matrix_rooms')->where('matrix_room_id', $room)->first(['entity_type', 'entity_id']);
        $title = match ($row->entity_type ?? '') {
            MatrixRoom::ENTITY_SOCIAL_SPACE => DB::table('social_spaces')->where('id', $row->entity_id)->value('title'),
            MatrixRoom::ENTITY_JURISDICTION => DB::table('jurisdictions')->where('id', $row->entity_id)->value('name'),
            default => null,
        };

        return is_string($title) && $title !== '' ? mb_substr($title, 0, 160) : null;
    }

    /** The id of the person who hosts this room: the owner of a private room. Null for a public room. */
    public static function hostOf(string $room): ?string
    {
        $space = $room !== '' ? DB::table('matrix_rooms')->where('matrix_room_id', $room)->where('entity_type', MatrixRoom::ENTITY_SOCIAL_SPACE)->value('entity_id') : null;
        $row = $space ? DB::table('social_spaces')->where('id', $space)->first() : null;
        // W-1114: the agent of the organization answers for a room of the organization.
        $owner = ($row->owner_org_id ?? null) !== null ? DB::table('organizations')->where('id', $row->owner_org_id)->value('agent_user_id') : ($row->owner_user_id ?? null);

        return $owner !== null ? (string) $owner : null;
    }

    /** The host allows or refuses the request of a person of another box. False when this person is not the host of that room. */
    public function decide(User $host, string $id, bool $allow): bool
    {
        $row = $this->incoming($id);
        if ($row === null || self::hostOf((string) $row->room) !== (string) $host->getKey()) {
            return false;
        }
        $this->settle($row, $allow ? 'allowed' : 'refused', (string) $host->getKey());

        return true;
    }

    /**
     * Ends the broadcast of a person of another box. The host ends it and the refusal holds, the same as for a
     * person of this box. The owner of the box ends it and the person may start again.
     */
    public function end(User $user, string $id): bool
    {
        $row = $this->incoming($id);
        if ($row === null || $row->live_since === null) {
            return false;
        }
        if (self::hostOf((string) $row->room) === (string) $user->getKey()) {
            $this->settle($row, 'refused', (string) $user->getKey());

            return true;
        }
        if (! ($user->is_operator ?? false)) {
            return false;
        }
        DB::table('room_cohosts')->where('id', $row->id)->update(self::notLive() + ['told_at' => null, 'updated_at' => now()]);
        $this->tell(DB::table('room_cohosts')->find($row->id), true);

        return true;
    }

    /** @return list<array{id: string, name: string, box: string, state: string}> for the host only: who asks, whom the host allowed and whom the host refused */
    public function asks(User $host, string $room): array
    {
        if (! self::ready() || $room === '' || self::hostOf($room) !== (string) $host->getKey()) {
            return [];
        }

        return DB::table('room_cohosts')->where('direction', 'in')->where('room', $room)->whereIn('status', ['asked', 'allowed', 'refused'])->orderBy('created_at')->limit(self::MAX_REQUESTS)->get()
            ->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) $r->person_name, 'box' => (string) $r->peer_name, 'state' => (string) $r->status])->all();
    }

    /**
     * The people of other boxes who are live from this room now, in the shape of the live list of the room page.
     *
     * @return list<array<string, mixed>>
     */
    public function liveIn(string $room, ?User $viewer = null): array
    {
        if (! self::ready() || $room === '') {
            return [];
        }
        $this->sweep();
        $mayEnd = $viewer !== null && (self::hostOf($room) === (string) $viewer->getKey() || (bool) ($viewer->is_operator ?? false));

        return DB::table('room_cohosts')->where('direction', 'in')->where('room', $room)->where('status', 'allowed')->whereNotNull('live_since')->orderBy('live_since')->limit(self::MAX_REQUESTS)->get()
            ->map(fn ($r) => ['id' => (string) $r->id, 'away' => true, 'mine' => false, 'room' => $room, 'status' => 'live', 'by' => (string) $r->person_name, 'box' => (string) $r->peer_name,
                'places' => self::placeNames($r), 'on_node' => false, 'watch_url' => $r->watch_url, 'started_at' => $r->live_since, 'can_end' => $mayEnd])->all();
    }

    /** A person whose box gave no news for the length of the lease is no longer live. */
    public function sweep(): void
    {
        if (self::ready()) {
            DB::table('room_cohosts')->where('direction', 'in')->whereNotNull('live_since')->where('lease_until', '<', now())->update(self::notLive() + ['updated_at' => now()]);
        }
    }

    // ── Each minute ──────────────────────────────────────────────────────────────────────────

    /** Sends the answers a box did not take yet, and renews the lease of the broadcasts that run. Nothing to do means two short reads. */
    public function tick(): int
    {
        if (! self::ready()) {
            return 0;
        }
        foreach (DB::table('room_cohosts')->where('direction', 'in')->whereNull('told_at')->whereIn('status', ['allowed', 'refused'])->orderBy('updated_at')->limit(20)->get() as $row) {
            $this->tell($row, false);
        }
        $this->sweep();
        if (! Schema::hasColumn('room_broadcasts', 'cohost_id')) {
            return 0;
        }
        $running = DB::table('room_broadcasts')->whereNotNull('cohost_id')->where('status', '!=', 'ended')->limit(100)->get(['id', 'cohost_id']);
        $rows = DB::table('room_cohosts')->whereIn('id', $running->pluck('cohost_id'))->get()->keyBy('id');
        foreach ($rows->groupBy('peer_server_id') as $server => $group) {
            $peer = $this->peer((string) $server);
            $answer = $peer ? $this->post($peer, ['op' => 'keep', 'refs' => $group->pluck('ref')->values()->all()]) : null;
            if (! is_array($answer['running'] ?? null)) {
                // It did not answer. The next minute asks again, until the lease ends: then the room no longer
                // shows this broadcast, so this box stops it.
                foreach ($group as $row) {
                    if ($row->lease_until === null || now()->greaterThan($row->lease_until)) {
                        $this->endUnder($row, 'call');
                    }
                }

                continue;
            }
            DB::table('room_cohosts')->whereIn('id', $group->pluck('id'))->update(['lease_until' => now()->addSeconds(self::LEASE_SECONDS)]);
            foreach ($group as $row) {
                $state = $answer['states'][$row->ref] ?? null;
                if (in_array($state, ['asked', 'allowed', 'refused'], true) && $state !== $row->status) {
                    $this->took($row, $state);
                } elseif (! in_array($row->ref, $answer['running'], true)) {
                    $this->endUnder($row, 'call');
                }
            }
        }

        return $running->count();
    }

    // ── The other box speaks ─────────────────────────────────────────────────────────────────

    /**
     * One signed message of another box.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function receive(FederationPeer $peer, array $d): array
    {
        if (! self::ready() || ! $peer->isTrusted()) {
            return [503, ['state' => 'not_ready']];
        }
        if (($d['op'] ?? null) === 'keep') {
            return $this->keep($peer, $d);
        }
        if (! is_string($d['ref'] ?? null) || ! Str::isUuid($d['ref'])) {
            return [422, ['state' => 'invalid']];
        }

        return match ($d['op'] ?? null) {
            'ask' => $this->asked($peer, $d),
            'withdraw' => $this->withdrawn($peer, $d),
            'join' => $this->joins($peer, $d),
            'live' => $this->live($peer, $d),
            'ended' => $this->ended($peer, $d),
            'state' => $this->state($peer, $d),
            'answer' => $this->answered($peer, $d),
            default => [422, ['state' => 'invalid']],
        };
    }

    /** A person of the other box asks to broadcast a room of this box. */
    private function asked(FederationPeer $peer, array $d): array
    {
        $address = $d['address'] ?? null;
        $room = is_string($address) && strlen($address) <= 500 ? (self::roomAt($address) ?? '') : ($d['room'] ?? null);
        if ($address !== null && $room === '') {
            return [404, ['state' => 'no_room']];
        }
        $person = $d['person'] ?? null;
        $name = is_string($d['name'] ?? null) ? trim($d['name']) : '';
        if (! is_string($room) || $room === '' || strlen($room) > 255 || ! is_string($person) || ! str_starts_with($person, '@') || strlen($person) > 255 || $name === '') {
            return [422, ['state' => 'invalid']];
        }
        // A box speaks for its own people only. Else it could enter a call under the name of a person of this box.
        if (! str_ends_with(strtolower($person), ':'.$peer->matrixServerName())) {
            return [422, ['state' => 'invalid']];
        }
        $kind = self::kindOf($room);
        if ($kind === null) {
            return [404, ['state' => 'no_room']];
        }
        $base = DB::table('room_cohosts')->where('direction', 'in')->where('peer_server_id', (string) $peer->server_id);
        // The same person asks again with a new ref: the row of that person stands, so a refusal holds.
        $row = (clone $base)->where('room', $room)->where('person', $person)->first() ?? (clone $base)->where('ref', $d['ref'])->first();
        if ($row !== null && ($row->room !== $room || $row->person !== $person)) {
            return [422, ['state' => 'invalid']];
        }
        $fresh = $kind === 'open' ? 'allowed' : 'asked';
        $answer = fn (string $state) => [200, ['state' => $state, 'room' => $room] + ($state === 'allowed' ? ['title' => self::titleOf($room)] : [])];
        $values = ['ref' => $d['ref'], 'peer_name' => self::nameOf($peer), 'person_name' => mb_substr($name, 0, 160), 'updated_at' => now()];
        if ($row === null) {
            $held = fn () => DB::table('room_cohosts')->where('direction', 'in')->where('room', $room);
            if ($held()->count() >= self::MAX_REQUESTS) {
                // A yes that no host gave, with no broadcast under it, makes room. That person can ask again.
                $held()->where('status', 'allowed')->whereNull('decided_by_user_id')->whereNull('live_since')->delete();
                if ($held()->count() >= self::MAX_REQUESTS) {
                    return [409, ['state' => 'busy']];
                }
            }
            $made = DB::table('room_cohosts')->insertOrIgnore($values + ['id' => (string) Str::uuid(), 'direction' => 'in', 'peer_server_id' => (string) $peer->server_id, 'room' => $room,
                'person' => $person, 'status' => $fresh, 'told_at' => now(), 'created_at' => now()]);

            // Two questions at the same moment: the first one stands, and its state is the answer.
            return $answer($made > 0 ? $fresh : (string) ((clone $base)->where('room', $room)->where('person', $person)->value('status') ?? $fresh));
        }
        DB::table('room_cohosts')->where('id', $row->id)->update($values);

        return $answer((string) $row->status);
    }

    /** A person the host allowed asks for the call of the room: a short pass for this one room, under the name the own box gave. */
    private function joins(FederationPeer $peer, array $d): array
    {
        $row = $this->from($peer, $d['ref']);
        if ($row === null || self::kindOf((string) $row->room) === null) {
            return [404, ['state' => 'withdrawn']];
        }
        if ($row->status !== 'allowed') {
            return [403, ['state' => (string) $row->status]];
        }
        if ((string) config('matrix.livekit.api_key') === '' || (string) config('matrix.livekit.api_secret') === '') {
            return [503, ['state' => 'no_calls']];
        }
        $pass = app(LiveKitTokenService::class)->mintAccessToken((string) $row->person, (string) $row->room, self::PASS_SECONDS);

        return [200, ['state' => 'pass', 'token' => $pass['token'], 'url' => $pass['url']]];
    }

    private function withdrawn(FederationPeer $peer, array $d): array
    {
        $row = $this->from($peer, $d['ref']);
        if ($row !== null) {
            // A refusal of the host stays when the person takes the question back. Any other row goes, so old questions never fill a room.
            $row->status === 'refused'
                ? DB::table('room_cohosts')->where('id', $row->id)->update(self::notLive() + ['updated_at' => now()])
                : DB::table('room_cohosts')->where('id', $row->id)->delete();
        }

        return [200, ['state' => 'ok']];
    }

    /** The other box is about to start the broadcast. It starts only on the answer "live". */
    private function live(FederationPeer $peer, array $d): array
    {
        $row = $this->from($peer, $d['ref']);
        if ($row === null || self::kindOf((string) $row->room) === null) {
            return [404, ['state' => 'withdrawn']];
        }
        if ($row->status !== 'allowed') {
            return [403, ['state' => (string) $row->status]];
        }
        if (! is_string($d['broadcast'] ?? null) || ! Str::isUuid($d['broadcast']) || ! is_array($d['services'] ?? null)) {
            return [422, ['state' => 'invalid']];
        }
        $services = array_values(array_filter(array_slice($d['services'], 0, 8), fn ($s) => is_string($s) && preg_match('/^[a-z0-9_.-]{1,60}$/', $s) === 1));
        // The watch page must be on the box that speaks. Any other address is not shown.
        $watch = is_string($d['watch'] ?? null) && strlen($d['watch']) <= 500 && in_array(strtolower((string) parse_url($d['watch'], PHP_URL_SCHEME)), ['http', 'https'], true)
            && strtolower((string) parse_url($d['watch'], PHP_URL_HOST)) === strtolower((string) parse_url((string) $peer->url, PHP_URL_HOST)) ? $d['watch'] : null;
        DB::table('room_cohosts')->where('id', $row->id)->update([
            'broadcast_id' => $d['broadcast'], 'places' => json_encode(['services' => $services, 'on_box' => (bool) ($d['on_box'] ?? false)]), 'watch_url' => $watch,
            'live_since' => now(), 'lease_until' => now()->addSeconds(self::LEASE_SECONDS), 'updated_at' => now(),
        ]);

        return [200, ['state' => 'live']];
    }

    private function ended(FederationPeer $peer, array $d): array
    {
        $row = $this->from($peer, $d['ref']);
        // An end of an older broadcast does not take a newer one off the list.
        if ($row !== null && (! is_string($d['broadcast'] ?? null) || $row->broadcast_id === null || $d['broadcast'] === $row->broadcast_id)) {
            DB::table('room_cohosts')->where('id', $row->id)->update(self::notLive() + ['updated_at' => now()]);
        }

        return [200, ['state' => 'ok']];
    }

    private function keep(FederationPeer $peer, array $d): array
    {
        $asked = array_slice(array_values(array_filter((array) ($d['refs'] ?? []), fn ($v) => is_string($v) && Str::isUuid($v))), 0, 100);
        $rows = $asked === [] ? collect() : DB::table('room_cohosts')->where('direction', 'in')->where('peer_server_id', (string) $peer->server_id)->whereIn('ref', $asked)->get();
        $running = $rows->filter(fn ($r) => $r->status === 'allowed' && $r->live_since !== null);
        if ($running->isNotEmpty()) {
            DB::table('room_cohosts')->whereIn('id', $running->pluck('id'))->whereNotNull('live_since')->update(['lease_until' => now()->addSeconds(self::LEASE_SECONDS)]);
        }

        return [200, ['state' => 'ok', 'running' => $running->pluck('ref')->values()->all(), 'states' => (object) $rows->pluck('status', 'ref')->all()]];
    }

    /** The state of one request, and who is live from its room. Only a box with a request for the room reads this. */
    private function state(FederationPeer $peer, array $d): array
    {
        $row = $this->from($peer, $d['ref']);
        if ($row === null) {
            return [404, ['state' => 'withdrawn']];
        }
        $live = [];
        $recorded = false;
        if ($row->status === 'allowed') {
            $recorded = rescue(fn () => app(\App\Services\Rooms\MeetingState::class)->recorded((string) $row->room), false, false);
            $here = (string) (DB::table('instance_settings')->value('instance_name') ?: config('app.name'));
            $broadcasts = app(Broadcasts::class);
            foreach (DB::table('room_broadcasts')->where('room', $row->room)->where('status', '!=', 'ended')->orderBy('started_at')->limit(50)->get() as $b) {
                $live[] = ['by' => (string) (DB::table('users')->where('id', $b->user_id)->value('display_name') ?: DB::table('users')->where('id', $b->user_id)->value('name')),
                    'box' => $here, 'places' => $broadcasts->places($b)];
            }
            foreach ($this->liveIn((string) $row->room) as $b) {
                if ($b['id'] !== (string) $row->id) {
                    $live[] = ['by' => $b['by'], 'box' => $b['box'], 'places' => $b['places']];
                }
            }
        }

        return [200, ['state' => (string) $row->status, 'live' => $live, 'recorded' => $recorded]];
    }

    /** On the asking box: the host decided, or the broadcast was ended on the box of the room. */
    private function answered(FederationPeer $peer, array $d): array
    {
        $row = DB::table('room_cohosts')->where('direction', 'out')->where('peer_server_id', (string) $peer->server_id)->where('ref', $d['ref'])->first();
        $state = $d['state'] ?? null;
        if ($row === null || ! in_array($state, ['allowed', 'refused'], true)) {
            return [200, ['state' => 'ok']]; // nothing here to change; the other box stops telling
        }
        if ($row->status !== 'withdrawn') {
            if ($state === 'allowed' && self::titleIn($d) !== null) {
                DB::table('room_cohosts')->where('id', $row->id)->update(['room_title' => self::titleIn($d)]);
            }
            $this->took($row, $state, (bool) ($d['end'] ?? false));
        }

        return [200, ['state' => 'ok']];
    }

    // ── Small parts ──────────────────────────────────────────────────────────────────────────

    /** On the asking box: writes the state the box of the room named. Every state but a yes ends the broadcast that runs. */
    private function took(object $row, string $state, bool $end = false): void
    {
        DB::table('room_cohosts')->where('id', $row->id)->update(['status' => $state, 'decided_at' => now(), 'updated_at' => now()]);
        if ($state !== 'allowed' || $end) {
            $this->endUnder($row, $state === 'refused' ? 'host' : ($end ? 'operator' : 'call'));
        }
        Cache::forget(self::freshKey((string) $row->ref));
    }

    /** Ends the broadcasts of this box that run under one request. */
    private function endUnder(object $row, string $by): void
    {
        if (! Schema::hasColumn('room_broadcasts', 'cohost_id')) {
            return;
        }
        foreach (DB::table('room_broadcasts')->where('cohost_id', $row->id)->where('status', '!=', 'ended')->limit(20)->pluck('id') as $id) {
            app(Broadcasts::class)->end((string) $id, $by);
        }
    }

    /** On the box of the room: writes the decision and tells the other box. */
    private function settle(object $row, string $state, string $by): void
    {
        DB::table('room_cohosts')->where('id', $row->id)->update(['status' => $state, 'decided_by_user_id' => $by, 'decided_at' => now(), 'told_at' => null, 'updated_at' => now()]
            + ($state === 'refused' ? self::notLive() : []));
        // A refusal also takes the person out of the call of the room. A call server that is off never stops the refusal.
        if ($state === 'refused' && $row->status === 'allowed') {
            rescue(fn () => app(LiveKitRoomAdmin::class)->removeParticipant((string) $row->room, (string) $row->person), null, false);
        }
        $this->tell(DB::table('room_cohosts')->find($row->id), false);
    }

    /** Tells the asking box the decision. told_at stays empty until it answered; the next minute tries again. */
    private function tell(?object $row, bool $end): void
    {
        $peer = $row ? $this->peer((string) $row->peer_server_id) : null;
        $said = $peer ? $this->post($peer, ['op' => 'answer', 'ref' => $row->ref, 'state' => $row->status, 'end' => $end]
            + ($row->status === 'allowed' ? ['title' => self::titleOf((string) $row->room)] : [])) : null;
        if (($said['state'] ?? '') === 'ok') {
            DB::table('room_cohosts')->where('id', $row->id)->where('status', $row->status)->update(['told_at' => now()]);
        }
    }

    /** @return array<string, mixed> the columns of a request with no broadcast */
    private static function notLive(): array
    {
        return ['broadcast_id' => null, 'places' => null, 'watch_url' => null, 'live_since' => null, 'lease_until' => null];
    }

    /** @return list<string> the kinds of place, each one time, and the box of the person when people can watch there */
    private static function placeNames(object $row): array
    {
        $kept = json_decode((string) $row->places, true) ?: [];
        $out = [];
        foreach ((array) ($kept['services'] ?? []) as $service) {
            $tpl = is_string($service) ? Integrations::provider($service) : null;
            $out[] = (string) ($tpl['name'] ?? __('Streaming service'));
        }
        if ($kept['on_box'] ?? false) {
            $out[] = (string) $row->peer_name;
        }

        return array_values(array_unique($out));
    }

    private static function titleIn(array $said): ?string
    {
        return is_string($said['title'] ?? null) && trim($said['title']) !== '' ? mb_substr(trim($said['title']), 0, 160) : null;
    }

    private function incoming(string $id): ?object
    {
        return self::ready() && Str::isUuid($id) ? DB::table('room_cohosts')->where('id', $id)->where('direction', 'in')->first() : null;
    }

    private function from(FederationPeer $peer, string $ref): ?object
    {
        return DB::table('room_cohosts')->where('direction', 'in')->where('peer_server_id', (string) $peer->server_id)->where('ref', $ref)->first();
    }

    private static function freshKey(string $ref): string
    {
        return 'cohost:state:'.$ref;
    }

    private function peer(string $serverId): ?FederationPeer
    {
        $peer = FederationPeer::query()->where('server_id', $serverId)->first();

        return $peer !== null && $peer->isTrusted() && trim((string) $peer->url) !== '' ? $peer : null;
    }

    private function post(FederationPeer $peer, array $body): ?array
    {
        try {
            $json = $this->client->post((string) $peer->url, self::WIRE_PATH, $body, 6)->json();
        } catch (\Throwable) {
            return null;
        }

        return is_array($json) ? $json : null;
    }

    private static function nameOf(FederationPeer $peer): string
    {
        return mb_substr((string) ($peer->name ?: $peer->url ?: $peer->server_id), 0, 160);
    }
}
