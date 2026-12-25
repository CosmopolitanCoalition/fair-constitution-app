<?php

namespace App\Services\Broadcast;

use App\Models\MatrixRoom;
use App\Models\User;
use App\Services\Integrations\Integrations;
use App\Services\Matrix\MatrixPostingGateService;
use App\Support\HostCapacity;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Room broadcasts. A person in a room starts one, chooses where it goes, and stops it. The browser
 * sends the room's picture and sound to this node in small pieces; the node's stream server encodes
 * it once and sends it to every chosen place. Another tool or node can send RTMP in place of the browser.
 */
class Broadcasts
{
    /** A broadcast with no piece and no relay for this long has stopped. */
    public const STALE_SECONDS = 90;

    public function __construct(private readonly StreamTargets $targets, private readonly MatrixPostingGateService $gate) {}

    public static function ready(): bool
    {
        return (string) config('room_broadcast.secret') !== '';
    }

    /** Width, height, video bit rate (kbit/s). Derived from the host unless set. */
    public static function picture(string $framing): array
    {
        $q = (string) config('room_broadcast.quality', 'auto');
        if (! in_array($q, ['480', '720', '1080'], true)) {
            $cores = HostCapacity::cpuCores();
            $q = $cores <= 2 ? '480' : ($cores <= 6 ? '720' : '1080');
        }
        [$w, $h, $kb] = ['480' => [854, 480, 1200], '720' => [1280, 720, 2500], '1080' => [1920, 1080, 4500]][$q];

        return $framing === 'portrait' ? [$h, $w, $kb] : [$w, $h, $kb];
    }

    /**
     * @param  list<string>  $accountKeys
     * @return array{broadcast: object, push_token: ?string}|array{error: string}
     */
    public function start(User $user, array $d, array $accountKeys): array
    {
        if (! self::ready()) {
            return ['error' => __('Broadcasting is not set up on this box.')];
        }
        $uid = (string) $user->getKey();
        $source = ($d['source'] ?? 'browser') === 'push' ? 'push' : 'browser';
        $room = $source === 'browser' ? (string) ($d['room'] ?? '') : null;
        // Work row W-0545: a room that another box holds. Its host decides there; this box asks that box at the start.
        $cohosts = app(Cohosts::class);
        $away = $source === 'browser' && $cohosts->away($room) !== null;
        $cohost = $away ? $cohosts->mine($uid, $room) : null;
        if ($away && ($cohost === null || $cohost->status !== 'allowed')) {
            return ['error' => match ($cohost->status ?? '') {
                'refused' => __(self::REFUSED),
                'asked' => __('The host of this room has not allowed your broadcast yet.'),
                default => __('Ask the host of this room first. The room is on another box.'),
            }];
        }
        if ($source === 'browser' && ! $away) {
            try {
                empty($d['jurisdiction_id'])
                    ? $this->gate->assertMayAccessPrivateRoom($user, $room)
                    : $this->gate->assertMayAccessCommons($user, (string) $d['jurisdiction_id'], $room);
            } catch (\Throwable) {
                return ['error' => __('You are not in this room.')];
            }
            // Work row W-0545: the host ended this person's broadcast of this room and has not allowed a new one.
            if ($this->refused($uid, $room)) {
                return ['error' => __(self::REFUSED)];
            }
        }
        $shown = [];
        $addresses = [];
        foreach (array_unique($accountKeys) as $key) {
            $account = collect($this->targets->accounts($uid))->firstWhere('key', $key);
            $address = $account ? $this->targets->address($uid, $key) : ['error' => __('This account is not connected.')];
            if (is_array($address)) {
                return ['error' => ($account['name'] ?? $key).': '.$address['error']];
            }
            $shown[] = StreamTargets::kept($account);
            $addresses[] = $address;
        }
        $onNode = (bool) ($d['on_node'] ?? true);
        if (! $onNode && $addresses === []) {
            return ['error' => __('Choose at least one place to broadcast to.')];
        }
        // One broadcast a person and room. A second start ends the first.
        foreach (DB::table('room_broadcasts')->where('user_id', $uid)->where('status', '!=', 'ended')->when($room, fn ($q) => $q->where('room', $room), fn ($q) => $q->whereNull('room'))->pluck('id') as $old) {
            $this->end((string) $old, 'owner');
        }
        $token = $source === 'push' ? Str::random(40) : null;
        $id = (string) Str::uuid();
        $title = mb_substr(trim((string) ($d['title'] ?? '')) ?: __('Live room'), 0, 160);
        $framing = ($d['framing'] ?? '') === 'portrait' ? 'portrait' : 'landscape';
        if ($cohost !== null && ($problem = $cohosts->open($cohost, $id, $shown, $onNode, $onNode ? url('/live/'.$id) : null)) !== null) {
            return ['error' => $problem];
        }
        // Work row W-0544: the person's repeater takes one stream and sends it to the places. This box then sends to the repeater only.
        $repeater = $addresses !== [] ? app(Repeaters::class)->chosen($uid) : null;
        if ($repeater) {
            $way = app(Repeaters::class)->open($repeater, $id, $title, $framing, $shown, $addresses);
            if (isset($way['error'])) {
                // Work row W-0545: the box of the room already lists this start. It did not happen, so that box hears the end.
                if ($cohost !== null) {
                    $cohosts->close((object) ['id' => $id, 'cohost_id' => $cohost->id]);
                }

                return $way;
            }
            $addresses = [$way['address']];
        }
        DB::table('room_broadcasts')->insert([
            'id' => $id, 'user_id' => $uid, 'room' => $room, 'title' => $title,
            'source' => $source, 'framing' => $framing, 'status' => 'starting', 'on_node' => $onNode,
            'targets' => json_encode($shown), 'sealed_addresses' => Crypt::encryptString(json_encode($addresses)),
            'push_token_hash' => $token ? hash('sha256', $token) : null, 'started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ] + ($repeater ? ['repeater_id' => $repeater->id, 'repeater_name' => $repeater->peer_name] : []) + ($cohost ? ['cohost_id' => $cohost->id] : []));
        // Lane qr-short-links (W-0698): the watch page gets its short address code.
        \App\Support\ShortLinks::assign('broadcast', $id);

        return ['broadcast' => DB::table('room_broadcasts')->find($id), 'push_token' => $token];
    }

    public function end(string $id, string $by): void
    {
        $ended = DB::table('room_broadcasts')->where('id', $id)->where('status', '!=', 'ended')
            ->update(['status' => 'ended', 'ended_by' => $by, 'ended_at' => now(), 'sealed_addresses' => null, 'push_token_hash' => null, 'updated_at' => now()]);
        // Work row W-0544: the repeater hears that its stream ended, unless the repeater ended it.
        if ($ended === 1 && $by !== 'repeater' && ($b = DB::table('room_broadcasts')->find($id)) && ($b->repeater_id ?? null) !== null) {
            app(Repeaters::class)->close($b);
        }
        // Work row W-0545: the box of the room hears that this person is no longer live, unless its host ended it.
        if ($ended === 1 && $by !== 'host' && ($b ??= DB::table('room_broadcasts')->find($id)) && ($b->cohost_id ?? null) !== null) {
            app(Cohosts::class)->close($b);
        }
    }

    /** Work row W-0545: the sentence for a person whose broadcast of the room the host ended. */
    public const REFUSED = 'The host of this room ended your broadcast. You can broadcast this room again when the host allows it.';

    /**
     * The broadcaster, the owner of a private room, and an operator may end a broadcast. A host who is
     * also an operator of the box acts as the host in the own room, so the refusal holds.
     */
    public function mayEnd(User $user, object $b): ?string
    {
        return match (true) {
            (string) $b->user_id === (string) $user->getKey() => 'owner',
            $this->hosts($user, (string) $b->room) => 'host',
            (bool) ($user->is_operator ?? false) => 'operator',
            default => null,
        };
    }

    /** True when the person owns this private room, or is an officer of its organization. A public room has no host. */
    public function hosts(User $user, string $room): bool
    {
        $space = $room !== '' ? MatrixRoom::query()->where('matrix_room_id', $room)->where('entity_type', MatrixRoom::ENTITY_SOCIAL_SPACE)->value('entity_id') : null;
        $row = $space ? DB::table('social_spaces')->where('id', $space)->first() : null;
        // W-1114: the officers host a room of their organization.
        if (($row->owner_org_id ?? null) !== null) {
            return \App\Services\Organizations\Groups\OrgRooms::hosts((string) $row->owner_org_id, $user);
        }
        $owner = $row->owner_user_id ?? null;

        return $owner !== null && (string) $owner === (string) $user->getKey();
    }

    // ── Work row W-0545: a refusal by the host that holds ────────────────────────────────────

    /** Ends a broadcast for the person who asked. When the host ends another person's, that person cannot start again until the host allows it. */
    public function stop(User $user, object $b): bool
    {
        $by = $this->mayEnd($user, $b);
        if ($by === null) {
            return false;
        }
        // The refusal stands before the broadcast ends, so a start at the same moment meets it. An ended broadcast refuses nobody.
        if ($by === 'host' && $b->status !== 'ended' && self::refusalsReady()) {
            DB::table('room_broadcast_refusals')->insertOrIgnore(['id' => (string) Str::uuid(), 'room' => $b->room, 'user_id' => $b->user_id,
                'refused_by_user_id' => (string) $user->getKey(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->end((string) $b->id, $by);

        return true;
    }

    /** The host lets a refused person broadcast the room again. False when this person is not the host of that room. */
    public function allow(User $user, string $refusalId): bool
    {
        $row = self::refusalsReady() ? DB::table('room_broadcast_refusals')->find($refusalId) : null;
        if ($row === null || ! $this->hosts($user, (string) $row->room)) {
            return false;
        }
        DB::table('room_broadcast_refusals')->where('id', $row->id)->delete();

        return true;
    }

    public function refused(string $userId, string $room): bool
    {
        return $room !== '' && self::refusalsReady() && DB::table('room_broadcast_refusals')->where('room', $room)->where('user_id', $userId)->exists();
    }

    /** @return list<array{id: string, name: string}> the people who cannot broadcast this room. For its host only. */
    public function refusals(User $host, string $room): array
    {
        if (! self::refusalsReady() || ! $this->hosts($host, $room)) {
            return [];
        }

        return DB::table('room_broadcast_refusals as r')->join('users as u', 'u.id', '=', 'r.user_id')->where('r.room', $room)
            ->orderBy('r.created_at')->limit(50)->get(['r.id', 'u.name', 'u.display_name'])
            ->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) ($r->display_name ?: $r->name)])->all();
    }

    private static function refusalsReady(): bool
    {
        return Schema::hasTable('room_broadcast_refusals');
    }

    /** Ends broadcasts that stopped sending. Called before each listing, so no timer is needed. */
    public function sweep(): void
    {
        $cut = now()->subSeconds(self::STALE_SECONDS);
        app(Cohosts::class)->sweep(); // work row W-0545: a person of another box whose box went silent leaves the live list
        // Work row W-0544: a stream this box repeats ends when the box it comes from gave no news for the length of the lease.
        if (Repeaters::ready()) {
            foreach (DB::table('room_broadcasts')->where('source', 'repeat')->where('status', '!=', 'ended')->where('lease_until', '<', now())->limit(100)->pluck('id') as $id) {
                $this->end((string) $id, 'call');
            }
        }
        $stale = DB::table('room_broadcasts')->where('status', '!=', 'ended')->where('started_at', '<', $cut)
            ->where(fn ($q) => $q->where(fn ($b) => $b->where('source', 'browser')->where(fn ($c) => $c->whereNull('last_chunk_at')->orWhere('last_chunk_at', '<', $cut)))
                ->orWhere(fn ($b) => $b->where('source', 'push')->where('started_at', '<', now()->subHours(24))))
            ->pluck('id');
        foreach ($stale as $id) {
            $this->end((string) $id, 'call');
        }
    }

    /** A person may see who broadcasts a room only when the person may enter that room. */
    public function mayRead(User $user, string $room, ?string $jurisdictionId = null): bool
    {
        if ($room === '') {
            return false;
        }
        try {
            $jurisdictionId === null || $jurisdictionId === ''
                ? $this->gate->assertMayAccessPrivateRoom($user, $room)
                : $this->gate->assertMayAccessCommons($user, $jurisdictionId, $room);
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /**
     * The kinds of place a broadcast goes to: the service names, each one time. This is what other
     * people in the room see. The name a person gave an account stays with that person.
     *
     * @return list<string>
     */
    public function places(object $b): array
    {
        $out = [];
        foreach (json_decode((string) $b->targets, true) ?: [] as $target) {
            $tpl = Integrations::provider(StreamTargets::serviceOf((array) $target));
            $out[] = (string) ($tpl['name'] ?? __('Streaming service'));
        }

        return array_values(array_unique($out));
    }

    /** What a page may know about a broadcast. Never an address or a key. Account names go to the broadcaster only. */
    public function view(object $b, ?string $viewerId = null): array
    {
        [$w, $h] = self::picture($b->framing);
        $mine = $viewerId !== null && (string) $b->user_id === $viewerId;

        return [
            'id' => $b->id, 'title' => $b->title, 'room' => $b->room, 'source' => $b->source, 'framing' => $b->framing, 'status' => $b->status,
            'mine' => $mine,
            'by' => (string) (DB::table('users')->where('id', $b->user_id)->value('display_name') ?: DB::table('users')->where('id', $b->user_id)->value('name')),
            'targets' => $mine ? (json_decode((string) $b->targets, true) ?: []) : [], 'places' => $this->places($b), 'on_node' => (bool) $b->on_node,
            // Work row W-0543: for the broadcaster only, the state of each place, in the order of the targets.
            'place_states' => $mine ? self::statesOf($b) : [],
            'repeater' => $mine ? ($b->repeater_name ?? null) : null, 'origin' => $mine ? ($b->origin_name ?? null) : null,
            'relay_ready' => $b->relay_seen_at !== null && now()->diffInSeconds($b->relay_seen_at, true) < 20,
            'width' => $w, 'height' => $h, 'started_at' => $b->started_at, 'ended_at' => $b->ended_at,
            // Lane qr-short-links (W-0698): the watch address uses the short code when the row has one.
            'watch_url' => $b->on_node ? url(\App\Support\ShortLinks::path('broadcast', (string) $b->id, $b->short_code ?? null)) : null,
            'hls_url' => $b->on_node ? '/broadcast/hls/out/'.$b->id.'/index.m3u8' : null,
            'pull_url' => $b->on_node && config('room_broadcast.rtmp_public') ? rtrim((string) config('room_broadcast.rtmp_public'), '/').'/out/'.$b->id : null,
        ];
    }

    // ── Work row W-0543: did the service take the stream? ────────────────────────────────────

    public const WAITING = 'waiting';

    public const ACCEPTED = 'accepted';

    public const REFUSED_STREAM = 'refused';

    /** @return list<string> one state for each target of the broadcast */
    public static function statesOf(object $b): array
    {
        $states = json_decode((string) ($b->place_states ?? ''), true) ?: [];

        return array_map(fn ($i) => in_array($states[$i] ?? null, [self::ACCEPTED, self::REFUSED_STREAM], true) ? $states[$i] : self::WAITING,
            array_keys(json_decode((string) $b->targets, true) ?: []));
    }

    /**
     * What the stream server saw. An output with a fault did not take the stream. When pictures leave the
     * encoder, every output without a fault took it. A refusal stays until the same output takes the stream.
     *
     * @param  list<string>  $sending  broadcasts whose pictures leave the encoder
     * @param  array<string, list<int>|null>  $failed  broadcast id => numbers of the failed outputs, null for all of them
     */
    public function reported(array $sending, array $failed): void
    {
        $ids = array_slice(array_values(array_unique(array_merge($sending, array_keys($failed)))), 0, 50);
        // Asked at each call: the answer "not there yet" is never kept.
        if ($ids === [] || ! Schema::hasColumn('room_broadcasts', 'place_states')) {
            return;
        }
        foreach (DB::table('room_broadcasts')->whereIn('id', $ids)->where('status', '!=', 'ended')->get() as $b) {
            $before = self::statesOf($b);
            if ($before === []) {
                continue;
            }
            $bad = array_key_exists($b->id, $failed) ? $failed[$b->id] : [];
            $first = $b->on_node ? 1 : 0; // the own stream server of this box is output 0
            $byRepeater = ($b->repeater_id ?? null) !== null;
            $after = [];
            foreach ($before as $i => $was) {
                // With a repeater there is one output for all places. The repeater reports each place (Repeaters::tick).
                $isBad = $bad === null || in_array($first + ($byRepeater ? 0 : $i), $bad, true);
                $after[] = $isBad ? self::REFUSED_STREAM : (! $byRepeater && in_array($b->id, $sending, true) ? self::ACCEPTED : $was);
            }
            $this->keepStates((string) $b->id, $before, $after);
        }
    }

    /** @param  list<string>  $before @param  list<string>  $after */
    public function keepStates(string $id, array $before, array $after): void
    {
        if ($after !== $before && count($after) === count($before)) {
            DB::table('room_broadcasts')->where('id', $id)->where('status', '!=', 'ended')->update(['place_states' => json_encode($after)]);
        }
    }

    /** One line a job for the stream server: id, source, width, height, kbit/s, outputs. A repeated stream has 0 kbit/s: it is copied, not encoded again. */
    public function jobs(): string
    {
        $secret = (string) config('room_broadcast.secret');
        $lines = [];
        foreach (DB::table('room_broadcasts')->where('status', '!=', 'ended')->orderBy('started_at')->limit(50)->get() as $b) {
            [$w, $h, $kb] = self::picture($b->framing);
            $out = $b->on_node ? ['[f=rtsp:rtsp_transport=tcp:onfail=ignore]rtsp://relay:'.$secret.'@127.0.0.1:8554/out/'.$b->id] : [];
            try {
                $addresses = $b->sealed_addresses ? (array) json_decode(Crypt::decryptString($b->sealed_addresses), true) : [];
            } catch (\Throwable) {
                $addresses = [];
            }
            foreach ($addresses as $a) {
                if (is_string($a) && StreamTargets::valid($a)) {
                    $out[] = '[f=flv:onfail=ignore]'.$a;
                }
            }
            if ($out !== []) {
                $lines[] = implode("\t", [$b->id, $b->source, $w, $h, $b->source === 'repeat' ? 0 : $kb, implode('|', $out)]);
            }
        }

        return implode("\n", $lines).($lines ? "\n" : '');
    }

    /** Writes one piece of the browser's stream to the pipe the stream server reads. */
    public function chunk(object $b, string $bytes): bool
    {
        $pipe = rtrim((string) config('room_broadcast.pipes'), '/').'/'.$b->id.'.fifo';
        if (! file_exists($pipe) || ! ($h = @fopen($pipe, 'r+b'))) {
            return false;
        }
        stream_set_blocking($h, false);
        $deadline = microtime(true) + 8;
        $off = 0;
        while ($off < strlen($bytes) && microtime(true) < $deadline) {
            $n = @fwrite($h, substr($bytes, $off, 65536));
            $n ? $off += $n : usleep(20000);
        }
        fclose($h);
        // A piece that was on its way when the broadcast was stopped must not mark the row live again.
        // Seen on a box, 2026-12-20: the row kept the status "live" with its end time set, and the page
        // showed the Live mark until the sweep closed the row.
        DB::table('room_broadcasts')->where('id', $b->id)->where('status', '!=', 'ended')->update(['last_chunk_at' => now(), 'status' => 'live']);

        return $off === strlen($bytes);
    }
}
