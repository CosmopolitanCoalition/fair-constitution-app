<?php

namespace App\Services\Broadcast;

use App\Models\FederationPeer;
use App\Models\MatrixRoom;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Integrations\Integrations;
use App\Services\Matrix\MatrixPostingGateService;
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
 * refuses. A public room has no host: the answer there is yes at once, the same as for a person of
 * that box. The answer goes back to the asking box, and again each minute until that box took it.
 *
 * Live. A broadcast starts on the asking box only after the box of the room said yes to this start.
 * The box of the room then lists the person with everyone who is live from the room.
 *
 * The end, from both sides. The person stops: the asking box tells the box of the room. The host
 * ends it: the box of the room tells the asking box, which stops the broadcast, and the person
 * cannot start again until the host allows it. The owner of the box of the room can end it too.
 *
 * The lease. The asking box says each minute that the broadcast still runs. With no news for
 * LEASE_SECONDS the person leaves the live list, so a box that lost its line leaves nothing behind.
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
     * Asks the host of a room on another box. Gives the state of the request, or one plain sentence.
     *
     * @return array{state: string}|array{error: string}
     */
    public function ask(User $user, string $room): array
    {
        $peer = $this->away($room);
        if ($peer === null) {
            return ['error' => __('This room is on this box. You do not need to ask here.')];
        }
        $uid = (string) $user->getKey();
        $row = $this->mine($uid, $room);
        $ref = $row->ref ?? (string) Str::uuid();
        $name = mb_substr((string) ($user->display_name ?: $user->name), 0, 160);
        $answer = $this->post($peer, ['op' => 'ask', 'ref' => $ref, 'room' => $room, 'person' => $this->gate->matrixUserId($user), 'name' => $name]);
        $state = (string) ($answer['state'] ?? '');
        if (! in_array($state, ['asked', 'allowed', 'refused'], true)) {
            return ['error' => match ($state) {
                'no_room' => __(':name does not hold this room.', ['name' => self::nameOf($peer)]),
                'busy' => __('Too many people have asked for this room. Try again later.'),
                '' => __(':name did not answer. Try again in a moment.', ['name' => self::nameOf($peer)]),
                default => __(':name cannot take this question yet.', ['name' => self::nameOf($peer)]),
            }];
        }
        $values = ['peer_server_id' => (string) $peer->server_id, 'peer_name' => self::nameOf($peer), 'person_name' => $name, 'status' => $state, 'updated_at' => now()];
        $row !== null
            ? DB::table('room_cohosts')->where('id', $row->id)->update($values)
            : DB::table('room_cohosts')->insert($values + ['id' => (string) Str::uuid(), 'direction' => 'out', 'ref' => $ref, 'room' => $room, 'user_id' => $uid, 'created_at' => now()]);
        Cache::forget(self::freshKey($ref));

        return ['state' => $state];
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
        $state = in_array($said['state'] ?? null, ['asked', 'allowed', 'refused'], true) ? $said['state'] : $row->status;
        if ($state !== $row->status) {
            $this->took($row, $state);
        }
        $live = [];
        foreach (array_slice(is_array($said['live'] ?? null) ? $said['live'] : [], 0, 50) as $i => $b) {
            if (is_array($b) && is_string($b['by'] ?? null)) {
                $live[] = ['id' => 'away-'.$i, 'away' => true, 'mine' => false, 'room' => $room, 'status' => 'live', 'can_end' => false, 'on_node' => false, 'watch_url' => null,
                    'by' => mb_substr($b['by'], 0, 160), 'box' => mb_substr(is_string($b['box'] ?? null) ? $b['box'] : self::nameOf($peer), 0, 160),
                    'places' => array_values(array_map(fn ($p) => mb_substr((string) $p, 0, 80), array_slice(array_filter((array) ($b['places'] ?? []), 'is_string'), 0, 10)))];
            }
        }

        return ['id' => (string) $row->id, 'box' => self::nameOf($peer), 'state' => $state, 'live' => $live];
    }

    // ── The host, on the box of the room ─────────────────────────────────────────────────────

    /** The id of the person who hosts this room: the owner of a private room. Null for a public room. */
    public static function hostOf(string $room): ?string
    {
        $space = $room !== '' ? DB::table('matrix_rooms')->where('matrix_room_id', $room)->where('entity_type', MatrixRoom::ENTITY_SOCIAL_SPACE)->value('entity_id') : null;
        $owner = $space ? DB::table('social_spaces')->where('id', $space)->value('owner_user_id') : null;

        return $owner !== null ? (string) $owner : null;
    }

    /** The host allows or refuses the request of a person of another box. False when this person is not the host of that room. */
    public function decide(User $host, string $id, bool $allow): bool
    {
        $row = $this->incoming($id);
        if ($row === null || self::hostOf((string) $row->room) !== (string) $host->getKey() || $row->status === 'withdrawn') {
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

    /** @return list<array{id: string, name: string, box: string, state: string}> for the host only: who asks, and whom the host refused */
    public function asks(User $host, string $room): array
    {
        if (! self::ready() || $room === '' || self::hostOf($room) !== (string) $host->getKey()) {
            return [];
        }

        return DB::table('room_cohosts')->where('direction', 'in')->where('room', $room)->whereIn('status', ['asked', 'refused'])->orderBy('created_at')->limit(self::MAX_REQUESTS)->get()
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
                continue; // It did not answer. The broadcast may still run; the next minute asks again.
            }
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
        $room = $d['room'] ?? null;
        $person = $d['person'] ?? null;
        $name = is_string($d['name'] ?? null) ? trim($d['name']) : '';
        if (! is_string($room) || $room === '' || strlen($room) > 255 || ! is_string($person) || ! str_starts_with($person, '@') || strlen($person) > 255 || $name === '') {
            return [422, ['state' => 'invalid']];
        }
        if (! DB::table('matrix_rooms')->where('matrix_room_id', $room)->whereNull('deleted_at')->exists()) {
            return [404, ['state' => 'no_room']];
        }
        $base = DB::table('room_cohosts')->where('direction', 'in')->where('peer_server_id', (string) $peer->server_id);
        // The same person asks again with a new ref: the row of that person stands, so a refusal holds.
        $row = (clone $base)->where('room', $room)->where('person', $person)->first() ?? (clone $base)->where('ref', $d['ref'])->first();
        if ($row !== null && ($row->room !== $room || $row->person !== $person)) {
            return [422, ['state' => 'invalid']];
        }
        $fresh = self::hostOf($room) === null ? 'allowed' : 'asked';
        $values = ['ref' => $d['ref'], 'peer_name' => self::nameOf($peer), 'person_name' => mb_substr($name, 0, 160), 'updated_at' => now()];
        if ($row === null) {
            if (DB::table('room_cohosts')->where('direction', 'in')->where('room', $room)->count() >= self::MAX_REQUESTS) {
                return [409, ['state' => 'busy']];
            }
            DB::table('room_cohosts')->insert($values + ['id' => (string) Str::uuid(), 'direction' => 'in', 'peer_server_id' => (string) $peer->server_id, 'room' => $room,
                'person' => $person, 'status' => $fresh, 'told_at' => now(), 'created_at' => now()]);

            return [200, ['state' => $fresh]];
        }
        $state = $row->status === 'withdrawn' ? $fresh : (string) $row->status;
        DB::table('room_cohosts')->where('id', $row->id)->update($values + ['status' => $state] + ($row->status === 'withdrawn' ? ['decided_by_user_id' => null, 'decided_at' => null] : []));

        return [200, ['state' => $state]];
    }

    private function withdrawn(FederationPeer $peer, array $d): array
    {
        $row = $this->from($peer, $d['ref']);
        if ($row !== null) {
            // A refusal of the host stays when the person takes the question back.
            DB::table('room_cohosts')->where('id', $row->id)->update(self::notLive() + ['updated_at' => now()] + ($row->status === 'refused' ? [] : ['status' => 'withdrawn']));
        }

        return [200, ['state' => 'ok']];
    }

    /** The other box is about to start the broadcast. It starts only on the answer "live". */
    private function live(FederationPeer $peer, array $d): array
    {
        $row = $this->from($peer, $d['ref']);
        if ($row === null) {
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
        if ($row === null || $row->status === 'withdrawn') {
            return [404, ['state' => 'withdrawn']];
        }
        $live = [];
        if ($row->status === 'allowed') {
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

        return [200, ['state' => (string) $row->status, 'live' => $live]];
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
            $this->took($row, $state, (bool) ($d['end'] ?? false));
        }

        return [200, ['state' => 'ok']];
    }

    // ── Small parts ──────────────────────────────────────────────────────────────────────────

    /** On the asking box: writes the state the box of the room named. A refusal ends the broadcast that runs. */
    private function took(object $row, string $state, bool $end = false): void
    {
        DB::table('room_cohosts')->where('id', $row->id)->update(['status' => $state, 'decided_at' => now(), 'updated_at' => now()]);
        if ($state === 'refused' || $end) {
            $this->endUnder($row, $state === 'refused' ? 'host' : 'operator');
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
        $this->tell(DB::table('room_cohosts')->find($row->id), false);
    }

    /** Tells the asking box the decision. told_at stays empty until it answered; the next minute tries again. */
    private function tell(?object $row, bool $end): void
    {
        $peer = $row ? $this->peer((string) $row->peer_server_id) : null;
        $said = $peer ? $this->post($peer, ['op' => 'answer', 'ref' => $row->ref, 'state' => $row->status, 'end' => $end]) : null;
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
