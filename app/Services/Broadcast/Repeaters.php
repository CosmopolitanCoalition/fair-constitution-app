<?php

namespace App\Services\Broadcast;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Integrations\Integrations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Work row W-0544: the repeater. One box takes one stream from a permitted box and sends it on to
 * several services, so a box on a slow line sends its picture out one time.
 *
 * The permission. The owner of the repeater gives it to one box they know, with the most places of
 * a stream and the most streams at the same time. The owner can withdraw it at any moment: the
 * streams of that box end at once, and a new one is refused.
 *
 * One stream. A person on the permitted box chooses the repeater one time. From then on every
 * broadcast of that person with outside places goes through it. The sending box asks the repeater to
 * start, with the addresses of the places sealed to the key of the repeater, and gets a one-time
 * stream key back. The repeater keeps the addresses sealed for as long as the stream runs, and
 * removes them at its end. It copies the picture and does not encode it again.
 *
 * The lease. The sending box says each minute that the stream still runs. A stream with no news for
 * LEASE_SECONDS ends on the repeater, so a box that lost its line leaves nothing behind.
 *
 * Every message is signed on the peer channel. The peer is the box the signature names.
 */
class Repeaters
{
    public const WIRE_PATH = '/api/federation/repeater';

    public const LEASE_SECONDS = 240;

    public const MAX_PLACES = 8;

    public const MAX_STREAMS = 4;

    public function __construct(private readonly FederationClient $client) {}

    public static function ready(): bool
    {
        return Schema::hasColumn('room_broadcasts', 'lease_until');
    }

    // ── The owner of the repeater ────────────────────────────────────────────────────────────

    /** Lets one known box send streams through this one, or changes what it may do. Null, or one plain sentence. */
    public function permit(User $by, string $peerId, int $places, int $streams): ?string
    {
        if (! ($by->is_operator ?? false)) {
            return __('Only the owner of this box can let another box send streams through it.');
        }
        if (! self::ready() || ! Broadcasts::ready()) {
            return __('Broadcasting is not set up on this box.');
        }
        $peer = Str::isUuid($peerId) ? FederationPeer::query()->find($peerId) : null;
        if ($peer === null || ! $peer->isTrusted()) {
            return __('Choose a box that is connected to this one.');
        }
        if ($places < 1 || $places > self::MAX_PLACES || $streams < 1 || $streams > self::MAX_STREAMS) {
            return trans_choice('{1} Choose 1 to :max_places place and 1 to :max_streams streams.|[2,*] Choose 1 to :max_places places and 1 to :max_streams streams.', self::MAX_PLACES, ['max_places' => self::MAX_PLACES, 'max_streams' => self::MAX_STREAMS]);
        }
        $this->write('given', $peer, ['max_places' => $places, 'max_streams' => $streams, 'granted_by_user_id' => (string) $by->id,
            'status' => 'active', 'told_at' => null, 'withdrawn_at' => null]);
        $this->tell($this->row('given', (string) $peer->server_id));

        return null;
    }

    /** Takes the permission back. The streams of that box end now. */
    public function withdraw(User $by, string $id): ?string
    {
        if (! ($by->is_operator ?? false)) {
            return __('Only the owner of this box can take this permission back.');
        }
        $row = self::ready() && Str::isUuid($id) ? DB::table('stream_repeaters')->where('id', $id)->where('direction', 'given')->first() : null;
        if ($row === null || $row->status !== 'active') {
            return __('This permission has already ended.');
        }
        DB::table('stream_repeaters')->where('id', $row->id)->update(['status' => 'withdrawn', 'told_at' => null, 'withdrawn_at' => now(), 'updated_at' => now()]);
        foreach ($this->repeated((string) $row->peer_server_id)->pluck('id') as $broadcast) {
            app(Broadcasts::class)->end((string) $broadcast, 'operator');
        }
        $this->tell(DB::table('stream_repeaters')->find($row->id));

        return null;
    }

    // ── The person on the sending box ────────────────────────────────────────────────────────

    /** The person's streams go through this repeater from now on. Null or an empty id: straight from this box. */
    public function choose(string $userId, ?string $id): ?string
    {
        if (! self::ready()) {
            return __('Broadcasting is not set up on this box.');
        }
        if ($id === null || $id === '') {
            DB::table('stream_repeater_choices')->where('user_id', $userId)->delete();

            return null;
        }
        $row = Str::isUuid($id) ? DB::table('stream_repeaters')->where('id', $id)->where('direction', 'held')->where('status', 'active')->first() : null;
        if ($row === null) {
            return __('That box does not let this box send streams through it.');
        }
        DB::table('stream_repeater_choices')->updateOrInsert(['user_id' => $userId], ['repeater_id' => $row->id, 'updated_at' => now(), 'created_at' => now()]);

        return null;
    }

    /** The repeater the person chose, or null. A withdrawn one still counts: a start then says so, and does not take another way. */
    public function chosen(string $userId): ?object
    {
        return ! self::ready() ? null : DB::table('stream_repeater_choices as c')->join('stream_repeaters as r', 'r.id', '=', 'c.repeater_id')
            ->where('c.user_id', $userId)->select('r.*')->first();
    }

    /**
     * Asks the repeater to take one stream. Gives the one address this box sends to, or a sentence.
     *
     * @param  list<array{key: string, name: string}>  $places
     * @param  list<string>  $addresses
     * @return array{address: string}|array{error: string}
     */
    public function open(object $repeater, string $broadcastId, string $title, string $framing, array $places, array $addresses): array
    {
        $name = (string) $repeater->peer_name;
        $no = fn (string $why) => ['error' => __(':name did not take the stream. :why You can also choose to send straight from this box.', ['name' => $name, 'why' => $why])];
        if ($repeater->status !== 'active') {
            return $no(__('Its owner took the permission back.'));
        }
        if (count($addresses) > (int) $repeater->max_places) {
            return $no(trans_choice('{1} It sends to at most :max_places place.|[2,*] It sends to at most :max_places places.', (int) $repeater->max_places, ['max_places' => (int) $repeater->max_places]));
        }
        $peer = $this->peer((string) $repeater->peer_server_id);
        if ($peer === null || (string) $peer->public_key === '') {
            return $no(__('It is no longer connected to this box.'));
        }
        $answer = $this->post($peer, [
            'op' => 'start', 'broadcast' => $broadcastId, 'title' => mb_substr($title, 0, 160), 'framing' => $framing,
            // The kind of each place for the list on the repeater. The names a person gave their accounts stay here.
            'services' => array_map(fn ($p) => StreamTargets::serviceOf($p), $places),
            'sealed' => InstanceIdentityService::sealTo((string) $peer->public_key, (string) json_encode(array_values($addresses))),
        ]);
        if ($answer === null) {
            return $no(__('It did not answer.'));
        }
        $id = (string) ($answer['id'] ?? '');
        $token = (string) ($answer['token'] ?? '');
        if (($answer['state'] ?? '') !== 'started' || ! Str::isUuid($id) || preg_match('/^[A-Za-z0-9]{20,80}$/', $token) !== 1) {
            return $no(match ($answer['state'] ?? '') {
                'no_grant' => __('Its owner took the permission back.'),
                'busy' => __('It already carries as many streams as its owner allows.'),
                'bad_place' => __('It cannot send to one of the chosen places.'),
                default => __('Broadcasting is not set up there.'),
            });
        }
        // The repeater names its public stream address when its owner set one. Else its stream port on the address this box reaches it at.
        $base = is_string($answer['rtmp'] ?? null) && StreamTargets::valid($answer['rtmp'].'/live') ? rtrim($answer['rtmp'], '/')
            : 'rtmp://'.parse_url((string) $peer->url, PHP_URL_HOST).':'.max(1, min(65535, (int) ($answer['port'] ?? 1935)));
        $address = $base.'/live/'.$id.'?token='.$token;

        return StreamTargets::valid($address) ? ['address' => $address] : $no(__('Its stream address is not usable.'));
    }

    /** Tells the repeater that this broadcast ended. When it does not hear it, its lease runs out. */
    public function close(object $broadcast): void
    {
        $row = DB::table('stream_repeaters')->where('id', $broadcast->repeater_id)->first();
        $peer = $row ? $this->peer((string) $row->peer_server_id) : null;
        if ($peer !== null) {
            $this->post($peer, ['op' => 'stop', 'broadcast' => (string) $broadcast->id]);
        }
    }

    // ── Each minute ──────────────────────────────────────────────────────────────────────────

    /** Renews the lease of running streams, and tells boxes the news they missed. Nothing running means two short reads. */
    public function tick(): int
    {
        if (! self::ready()) {
            return 0;
        }
        foreach (DB::table('stream_repeaters')->where('direction', 'given')->whereNull('told_at')->orderBy('updated_at')->limit(20)->get() as $row) {
            $this->tell($row);
        }
        $running = DB::table('room_broadcasts')->whereNotNull('repeater_id')->where('status', '!=', 'ended')->limit(100)->get(['id', 'repeater_id']);
        foreach ($running->groupBy('repeater_id') as $repeater => $rows) {
            $row = DB::table('stream_repeaters')->find($repeater);
            $peer = $row ? $this->peer((string) $row->peer_server_id) : null;
            $answer = $peer ? $this->post($peer, ['op' => 'keep', 'broadcasts' => $rows->pluck('id')->values()->all()]) : null;
            if (! is_array($answer['running'] ?? null)) {
                continue; // It did not answer. The stream may still run; the next minute asks again.
            }
            foreach ($rows as $b) {
                if (! in_array($b->id, $answer['running'], true)) {
                    app(Broadcasts::class)->end((string) $b->id, 'repeater');
                } elseif (is_array($states = $answer['places'][$b->id] ?? null) && array_is_list($states) && ($row = DB::table('room_broadcasts')->find($b->id)) && property_exists($row, 'place_states')) {
                    // Work row W-0543: the repeater names the state of each place, in the order this box sent them.
                    app(Broadcasts::class)->keepStates((string) $b->id, Broadcasts::statesOf($row), array_map(fn ($s) => in_array($s, [Broadcasts::ACCEPTED, Broadcasts::REFUSED_STREAM], true) ? $s : Broadcasts::WAITING, $states));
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

        return match ($d['op'] ?? null) {
            'granted', 'withdrawn' => $this->heard($peer, $d),
            'start' => $this->start($peer, $d),
            'keep' => $this->keep($peer, $d),
            'stop' => $this->stop($peer, $d),
            default => [422, ['state' => 'invalid']],
        };
    }

    /** The other box gave this box a permission, or took it back. */
    private function heard(FederationPeer $peer, array $d): array
    {
        if ($d['op'] === 'granted') {
            $places = filter_var($d['places'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_PLACES]]);
            $streams = filter_var($d['streams'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_STREAMS]]);
            if ($places === false || $streams === false) {
                return [422, ['state' => 'invalid']];
            }
            $this->write('held', $peer, ['max_places' => $places, 'max_streams' => $streams, 'status' => 'active', 'withdrawn_at' => null]);

            return [200, ['state' => 'ok']];
        }
        $row = $this->row('held', (string) $peer->server_id);
        if ($row !== null && $row->status === 'active') {
            DB::table('stream_repeaters')->where('id', $row->id)->update(['status' => 'withdrawn', 'withdrawn_at' => now(), 'updated_at' => now()]);
            foreach (DB::table('room_broadcasts')->where('repeater_id', $row->id)->where('status', '!=', 'ended')->limit(100)->pluck('id') as $id) {
                app(Broadcasts::class)->end((string) $id, 'repeater');
            }
        }

        return [200, ['state' => 'ok']];
    }

    /** A permitted box starts one stream. The same broadcast asked twice replaces its first start. */
    private function start(FederationPeer $peer, array $d): array
    {
        $grant = $this->row('given', (string) $peer->server_id);
        if ($grant === null || $grant->status !== 'active') {
            return [403, ['state' => 'no_grant']];
        }
        $origin = $d['broadcast'] ?? null;
        $services = $d['services'] ?? null;
        if (! is_string($origin) || ! Str::isUuid($origin) || ! is_string($d['sealed'] ?? null) || strlen($d['sealed']) > 20000 || ! is_array($services)) {
            return [422, ['state' => 'invalid']];
        }
        if (! Broadcasts::ready() || $grant->granted_by_user_id === null) {
            return [503, ['state' => 'not_ready']];
        }
        try {
            $addresses = json_decode(app(InstanceIdentityService::class)->openSealed($d['sealed']), true);
        } catch (\Throwable) {
            return [422, ['state' => 'invalid']];
        }
        if (! is_array($addresses) || $addresses === [] || count($addresses) > (int) $grant->max_places) {
            return [422, ['state' => 'bad_place']];
        }
        foreach ($addresses as $a) {
            if (! is_string($a) || ! StreamTargets::valid($a) || ! self::outside($a)) {
                return [422, ['state' => 'bad_place']];
            }
        }
        $running = $this->repeated((string) $peer->server_id);
        foreach ($running->where('origin_broadcast_id', $origin)->pluck('id') as $old) {
            app(Broadcasts::class)->end((string) $old, 'call');
        }
        if ($running->where('origin_broadcast_id', '!=', $origin)->count() >= (int) $grant->max_streams) {
            return [409, ['state' => 'busy']];
        }
        $places = [];
        foreach (array_slice(array_values($services), 0, count($addresses)) as $s) {
            $tpl = is_string($s) ? Integrations::provider($s) : null;
            $places[] = ['key' => $tpl['id'] ?? 'rtmp', 'name' => (string) ($tpl['name'] ?? __('Streaming service'))];
        }
        $token = Str::random(40);
        $id = (string) Str::uuid();
        DB::table('room_broadcasts')->insert([
            'id' => $id, 'user_id' => $grant->granted_by_user_id, 'room' => null,
            'title' => mb_substr(is_string($d['title'] ?? null) && trim($d['title']) !== '' ? trim($d['title']) : __('Live stream'), 0, 160),
            'source' => 'repeat', 'framing' => ($d['framing'] ?? '') === 'portrait' ? 'portrait' : 'landscape', 'status' => 'starting', 'on_node' => false,
            'targets' => json_encode($places), 'sealed_addresses' => Crypt::encryptString((string) json_encode(array_values($addresses))),
            'push_token_hash' => hash('sha256', $token), 'origin_server_id' => $peer->server_id, 'origin_name' => $grant->peer_name,
            'origin_broadcast_id' => $origin, 'lease_until' => now()->addSeconds(self::LEASE_SECONDS),
            'started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $public = trim((string) config('room_broadcast.rtmp_public'));

        return [200, ['state' => 'started', 'id' => $id, 'token' => $token, 'rtmp' => $public !== '' ? rtrim($public, '/') : null, 'port' => (int) config('room_broadcast.rtmp_port', 1935)]];
    }

    private function keep(FederationPeer $peer, array $d): array
    {
        $asked = array_slice(array_filter((array) ($d['broadcasts'] ?? []), fn ($v) => is_string($v) && Str::isUuid($v)), 0, 100);
        $running = $this->repeated((string) $peer->server_id)->whereIn('origin_broadcast_id', $asked);
        if ($running->isNotEmpty()) {
            DB::table('room_broadcasts')->whereIn('id', $running->pluck('id'))->where('status', '!=', 'ended')->update(['lease_until' => now()->addSeconds(self::LEASE_SECONDS)]);
        }

        return [200, ['state' => 'ok', 'running' => $running->pluck('origin_broadcast_id')->values()->all(),
            'places' => (object) $running->mapWithKeys(fn ($b) => [$b->origin_broadcast_id => Broadcasts::statesOf($b)])->all()]];
    }

    private function stop(FederationPeer $peer, array $d): array
    {
        foreach ($this->repeated((string) $peer->server_id)->where('origin_broadcast_id', $d['broadcast'] ?? '')->pluck('id') as $id) {
            app(Broadcasts::class)->end((string) $id, 'owner');
        }

        return [200, ['state' => 'ok']];
    }

    // ── What the page shows ──────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function view(User $user): array
    {
        $owner = (bool) ($user->is_operator ?? false);
        if (! self::ready()) {
            return ['ready' => false, 'owner' => $owner, 'chosen' => null, 'held' => [], 'given' => [], 'boxes' => [], 'max_places' => self::MAX_PLACES, 'max_streams' => self::MAX_STREAMS];
        }
        $chosen = $this->chosen((string) $user->id);
        $held = DB::table('stream_repeaters')->where('direction', 'held')->where(fn ($q) => $q->where('status', 'active')->when($chosen, fn ($w) => $w->orWhere('id', $chosen->id)))
            ->orderBy('peer_name')->limit(50)->get();
        $given = $owner ? DB::table('stream_repeaters')->where('direction', 'given')->where('status', 'active')->orderBy('peer_name')->limit(100)->get() : collect();

        return [
            'ready' => true, 'owner' => $owner, 'chosen' => $chosen?->id, 'max_places' => self::MAX_PLACES, 'max_streams' => self::MAX_STREAMS,
            'held' => $held->map(fn ($r) => ['id' => $r->id, 'name' => $r->peer_name, 'places' => (int) $r->max_places, 'active' => $r->status === 'active'])->all(),
            'given' => $given->map(fn ($r) => ['id' => $r->id, 'name' => $r->peer_name, 'places' => (int) $r->max_places, 'streams' => (int) $r->max_streams, 'told' => $r->told_at !== null])->all(),
            'boxes' => ! $owner ? [] : FederationPeer::query()->whereNotIn('server_id', $given->pluck('peer_server_id'))->orderBy('name')->limit(100)->get()
                ->filter(fn ($p) => $p->isTrusted())->map(fn ($p) => ['id' => (string) $p->id, 'name' => self::nameOf($p)])->values()->all(),
        ];
    }

    // ── Small parts ──────────────────────────────────────────────────────────────────────────

    /** The running streams this box repeats for one other box. */
    private function repeated(string $serverId): \Illuminate\Support\Collection
    {
        return DB::table('room_broadcasts')->where('source', 'repeat')->where('origin_server_id', $serverId)->where('status', '!=', 'ended')->limit(100)->get();
    }

    /** An address another box names must lead outside this box: never to itself, its link-local range or a container beside it. */
    private static function outside(string $address): bool
    {
        $host = strtolower((string) parse_url($address, PHP_URL_HOST));
        if (! str_contains($host, '.') || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal')) {
            return false;
        }
        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return preg_match('/[a-z]/', $host) === 1; // a name that does not resolve now; a short number form is refused
        }

        return ! str_starts_with($ip, '127.') && ! str_starts_with($ip, '169.254.') && ! str_starts_with($ip, '0.');
    }

    /** Tells the other box about its permission. told_at stays empty until it answered; the next minute tries again. */
    private function tell(?object $row): void
    {
        $peer = $row ? $this->peer((string) $row->peer_server_id) : null;
        $said = $peer ? $this->post($peer, $row->status === 'active'
            ? ['op' => 'granted', 'places' => (int) $row->max_places, 'streams' => (int) $row->max_streams] : ['op' => 'withdrawn']) : null;
        if (($said['state'] ?? '') === 'ok') {
            DB::table('stream_repeaters')->where('id', $row->id)->where('status', $row->status)->update(['told_at' => now()]);
        } elseif ($row && $peer === null && $row->status === 'withdrawn') {
            DB::table('stream_repeaters')->where('id', $row->id)->update(['told_at' => now()]); // that box is no longer connected: nobody to tell
        }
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

    private function row(string $direction, string $serverId): ?object
    {
        return DB::table('stream_repeaters')->where('direction', $direction)->where('peer_server_id', $serverId)->first();
    }

    private function write(string $direction, FederationPeer $peer, array $values): void
    {
        $key = ['direction' => $direction, 'peer_server_id' => (string) $peer->server_id];
        $values += ['peer_name' => self::nameOf($peer), 'updated_at' => now()];
        if (DB::table('stream_repeaters')->where($key)->update($values) === 0) {
            DB::table('stream_repeaters')->insertOrIgnore($key + $values + ['id' => (string) Str::uuid(), 'created_at' => now()]);
        }
    }

    private static function nameOf(FederationPeer $peer): string
    {
        return mb_substr((string) ($peer->name ?: $peer->url ?: $peer->server_id), 0, 160);
    }
}
