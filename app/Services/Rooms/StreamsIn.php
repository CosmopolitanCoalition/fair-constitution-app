<?php

namespace App\Services\Rooms;

use App\Http\Presenters\CandidacyPanel;
use App\Models\User;
use App\Services\Broadcast\Broadcasts;
use App\Services\Transcripts\MeetingTranscripts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Work row W-1119, lane 5: a stream of another tool in a call. OBS, a camera that sends RTMP or another box sends to an
 * address of this box, and the stream is a tile in the call.
 *
 * THE WAY OF A STREAM
 *   1. A signed-in person who may enter the room makes a send address: a server name and a stream key (offer).
 *      The key is shown one time. This box keeps its hash only.
 *   2. The tool sends to the stream server of this box (docker/mediamtx, path in/<id>). That server asks here whether
 *      the key is good (mayPublish), and says every few seconds that the stream still arrives (beat).
 *   3. The host lets it in (admit). Before that nobody in the call gets one picture or one sound of it: the stream
 *      stands at the door, on the stream server. An address the host made is let in already.
 *   4. The call server brings it into the room (LiveKitIngress). The program that does the work reads the stream with a
 *      password of its own, made new for each entry.
 *   5. The host mutes it, or takes it out (end). The person who made the address can take it out too. A stream that is
 *      taken out is cut off at the stream server, and its key works no more.
 *
 * THE RULES
 *   Who offers    a signed-in person who may enter the room (the rule of a transcript: MeetingTranscripts::mayRead)
 *   The host      the presiding person or the owner of the room (MeetingTranscripts::mayTurn). Nobody else lets a stream in
 *   Leaving       a person who may not enter the room any more sends nothing into it: the stream ends too (beat)
 *   Not here      an encrypted room, a closed meeting, and a room with no host (a public square)
 *
 * A tool that loses its connection and comes back is in the call again by itself: the host let it in.
 * A muted stream that comes back is muted again.
 *
 * Taking out writes the end first and asks the call server after it, so a call server that is down never keeps a
 * stream in: the stream server cuts it off. A refused act throws RuntimeException with one plain sentence.
 */
class StreamsIn
{
    public const OPEN = 'open';

    public const ENDED = 'ended';

    /** What a person sees. address: nothing was sent. waiting: at the door. entering: let in, not in the call yet. in. quiet: let in, and nothing arrives now. */
    public const STATES = ['address', 'waiting', 'entering', 'in', 'quiet'];

    /** The stream server gives a sign of life every 4 seconds (docker/mediamtx/arrive.sh). A stream with none for this long is not sending. */
    public const LIVE_SECONDS = 15;

    /** The time between two tries to make the tile, and the time the call server gets to start one. */
    private const RETRY_SECONDS = 15;

    /** One person has at most this many open addresses in one room: a few cameras. */
    public const OPEN_EACH = 4;

    /** An address that is not used ends after this time, like the address of a broadcast. */
    public const HOURS = 24;

    public const NAME_MAX = 80;

    private bool $table = false;

    public function __construct(private readonly MeetingTranscripts $rooms, private readonly LiveKitIngress $ingress, private readonly LiveKitRoomAdmin $server) {}

    // =========================================================================
    // May it be
    // =========================================================================

    /** True when this box has the table. Only a yes is kept. */
    public function built(): bool
    {
        return $this->table || ($this->table = Schema::hasTable('room_streams_in'));
    }

    /** The operator started the stream server and the program that brings a stream into a call. */
    public static function ready(): bool
    {
        return Broadcasts::ready() && (bool) config('room_broadcast.streams_in') && (string) config('matrix.livekit.api_secret') !== '';
    }

    public function isHost(?User $user, array $ref): bool
    {
        return $this->rooms->mayTurn($user, $ref);
    }

    /** The sentence that says why no stream may enter this room now, or null. */
    public function closed(array $ref): ?string
    {
        return match (true) {
            (bool) $ref['encrypted'] => __('An encrypted room takes no stream in. The box cannot open the room.'),
            ! $ref['open'] || $ref['matrix_room_id'] === null => __('This meeting is closed.'),
            ! self::ready() => __('This box does not run the program that brings a stream into a call. Its operator can start it.'),
            default => null,
        };
    }

    public function mayOffer(?User $user, array $ref): bool
    {
        return $user !== null && $this->rooms->mayRead($user, $ref);
    }

    // =========================================================================
    // What a person sees
    // =========================================================================

    /** @return Collection<int, object> the open addresses of the room, oldest first */
    private function open(array $ref): Collection
    {
        return $this->built()
            ? DB::table('room_streams_in')->where('room_kind', $ref['kind'])->where('room_id', $ref['id'])->where('status', self::OPEN)->orderBy('created_at')->orderBy('id')->limit(50)->get()
            : collect();
    }

    /**
     * The streams of the room that this person may see: the host sees all, a person sees the own ones, and
     * everybody sees the ones that are in the call.
     *
     * @return list<array{id: string, name: string, state: string, muted: bool, fault: bool, mine: bool, by: ?string, can_admit: bool, can_mute: bool, can_end: bool}>
     */
    public function listing(?User $user, array $ref): array
    {
        $rows = $this->open($ref);
        if ($rows->isEmpty()) {
            return [];
        }
        $host = $this->isHost($user, $ref);
        $uid = (string) $user?->getKey();
        $names = $user === null ? [] : CandidacyPanel::displayNames($rows->pluck('user_id')->map(fn ($id) => (string) $id)->unique()->values()->all());
        $out = [];
        foreach ($rows as $s) {
            $state = self::stateOf($s);
            $mine = $uid !== '' && (string) $s->user_id === $uid;
            if (! $host && ! $mine && $state !== 'in') {
                continue;
            }
            $out[] = [
                'id' => (string) $s->id, 'name' => (string) $s->name, 'state' => $state, 'muted' => (bool) $s->muted,
                'fault' => $state === 'entering' && $s->entry_failed_at !== null, 'mine' => $mine, 'by' => $names[(string) $s->user_id] ?? null,
                'can_admit' => $host && $s->admitted_at === null, 'can_mute' => $host && $s->admitted_at !== null, 'can_end' => $host || $mine,
            ];
        }

        return $out;
    }

    public static function stateOf(object $s): string
    {
        $sends = $s->seen_at !== null && Carbon::parse($s->seen_at)->gt(now()->subSeconds(self::LIVE_SECONDS));

        return match (true) {
            $s->admitted_at === null => $sends ? 'waiting' : 'address',
            ! $sends => $s->seen_at === null ? 'address' : 'quiet',
            default => $s->ingress_id === null ? 'entering' : 'in',
        };
    }

    // =========================================================================
    // The acts of people
    // =========================================================================

    /**
     * Makes a send address. The answer holds the stream key: it is the one time it can be read.
     *
     * @return array{id: string, key: string}
     */
    public function offer(User $by, array $ref, string $name = ''): array
    {
        if (! $this->built()) {
            throw new RuntimeException(__('This box has not finished its update. Try again later.'));
        }
        if (! $this->mayOffer($by, $ref)) {
            throw new RuntimeException(__('You are not in this room.'));
        }
        if (($why = $this->closed($ref)) !== null) {
            throw new RuntimeException($why);
        }
        $uid = (string) $by->getKey();

        return Cache::lock('streams-in:offer:'.$uid, 10)->block(5, function () use ($by, $ref, $name, $uid) {
            if ($this->open($ref)->where('user_id', $uid)->count() >= self::OPEN_EACH) {
                throw new RuntimeException(trans_choice('{1} You have :count send address in this room. Take it out first.|[2,*] You have :count send addresses in this room. Take one out first.', self::OPEN_EACH, ['count' => self::OPEN_EACH]));
            }
            $id = (string) Str::uuid();
            $token = Str::random(40);
            $host = $this->isHost($by, $ref);
            DB::table('room_streams_in')->insert([
                'id' => $id, 'room' => (string) $ref['matrix_room_id'], 'room_kind' => $ref['kind'], 'room_id' => $ref['id'], 'user_id' => $uid,
                'name' => self::name($name), 'status' => self::OPEN, 'token_hash' => hash('sha256', $token),
                // The host decides who enters, and made this address: nothing is left to ask.
                'admitted_by_user_id' => $host ? $uid : null, 'admitted_at' => $host ? now() : null, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return ['id' => $id, 'key' => $id.'?token='.$token];
        });
    }

    private static function name(string $name): string
    {
        // One line with no invisible marks: the name stands under the tile for everybody.
        $name = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $name));

        return mb_substr($name, 0, self::NAME_MAX) ?: __('Stream');
    }

    /** The host lets the stream in. */
    public function admit(User $by, string $id): void
    {
        [$s, $ref] = $this->ofHost($by, $id);
        if (($why = $this->closed($ref)) !== null) {
            throw new RuntimeException($why);
        }
        DB::table('room_streams_in')->where('id', $s->id)->where('status', self::OPEN)->whereNull('admitted_at')
            ->update(['admitted_at' => now(), 'admitted_by_user_id' => (string) $by->getKey(), 'updated_at' => now()]);
        if (self::stateOf($now = $this->row($id)) === 'entering') {
            $this->enter($now);
        }
    }

    /**
     * The host mutes the sound of the stream, or gives it back.
     *
     * The call server lets a server mute a sound, and never lets it turn a sound on again, for good reason: that rule
     * protects the microphone of a person. So a stream gets its sound back by entering again, which takes a few seconds.
     */
    public function mute(User $by, string $id, bool $muted): void
    {
        [$s] = $this->ofHost($by, $id);
        if ((bool) $s->muted === $muted) {
            return;
        }
        DB::table('room_streams_in')->where('id', $s->id)->update(['muted' => $muted, 'updated_at' => now()]);
        if ($s->ingress_id === null) {
            return;
        }
        if ($muted) {
            if (! $this->silence($s)) {
                throw new RuntimeException(__('The call server did not mute the stream yet. The box tries again. Take the stream out when it cannot wait.'));
            }

            return;
        }
        $this->leave($s);
        $now = $this->row($id);
        if ($now !== null && self::stateOf($now) === 'entering') {
            $this->enter($now);
        }
    }

    /** The host, or the person who made the address, takes the stream out. Its key works no more. */
    public function end(User $by, string $id): void
    {
        $s = $this->row($id);
        if ($s === null || $s->status !== self::OPEN) {
            return;
        }
        $ref = $this->rooms->room((string) $s->room_kind, (string) $s->room_id);
        $mine = (string) $s->user_id === (string) $by->getKey();
        if (! $mine && ($ref === null || ! $this->isHost($by, $ref))) {
            throw new RuntimeException(__('Only the host of the room and the person who sends the stream take it out.'));
        }
        $this->close($s, $mine ? 'owner' : 'host', (string) $by->getKey());
    }

    /** Takes out every stream of the room that this person may take out. */
    public function endAll(User $by, array $ref): void
    {
        foreach ($this->listing($by, $ref) as $one) {
            if ($one['can_end']) {
                $this->end($by, $one['id']);
            }
        }
    }

    // =========================================================================
    // The stream server (StreamServerController, with the shared secret or a key of its own)
    // =========================================================================

    /** A tool wants to send with this key. */
    public function mayPublish(string $id, string $token): bool
    {
        $s = $this->row($id);

        return $s !== null && $s->status === self::OPEN && $token !== '' && hash_equals((string) $s->token_hash, hash('sha256', $token));
    }

    /** The program of the call wants to read this stream with this password. */
    public function mayPull(string $id, string $password): bool
    {
        $s = $this->row($id);

        return $s !== null && $s->status === self::OPEN && $s->admitted_at !== null && $s->pull_hash !== null && $password !== ''
            && hash_equals((string) $s->pull_hash, hash('sha256', $password));
    }

    /** The stream arrives now. False when it must be cut off. */
    public function beat(string $id): bool
    {
        $s = $this->row($id);
        if ($s === null || $s->status !== self::OPEN) {
            return false;
        }
        $ref = $this->rooms->room((string) $s->room_kind, (string) $s->room_id);
        if ($ref === null || ! $ref['open'] || $ref['encrypted']) {
            $this->close($s, 'closed');

            return false;
        }
        if (! $this->mayOffer(User::query()->find($s->user_id), $ref)) {
            // The person who sends it left the room or was taken out of it. The stream goes too, also when the host let it in.
            $this->close($s, 'left');

            return false;
        }
        DB::table('room_streams_in')->where('id', $s->id)->update(['seen_at' => now()]);
        if ($s->admitted_at !== null) {
            $this->enter($s);
        }

        return true;
    }

    // =========================================================================
    // In and out of the call
    // =========================================================================

    /** Makes the tile, or makes it again when the call server lost it. One worker at a time for one stream. */
    private function enter(object $s): void
    {
        $lock = Cache::lock('streams-in:enter:'.$s->id, 30);
        if (! $lock->get()) {
            return;
        }
        try {
            $s = $this->row((string) $s->id);
            if ($s === null || $s->status !== self::OPEN || $s->admitted_at === null) {
                return;
            }
            if ($s->ingress_id !== null) {
                $age = Carbon::parse($s->entered_at)->diffInSeconds(now(), true);
                $state = $age < self::RETRY_SECONDS ? 'ENDPOINT_BUFFERING' : $this->ingress->state((string) $s->ingress_id);
                if (in_array($state, ['ENDPOINT_BUFFERING', 'ENDPOINT_PUBLISHING'], true)) {
                    if ($s->muted) {
                        $this->silence($s);
                    }

                    return;
                }
                $this->leave($s);
            } elseif ($s->entry_failed_at !== null && Carbon::parse($s->entry_failed_at)->gt(now()->subSeconds(self::RETRY_SECONDS))) {
                return;
            }
            $password = Str::random(32);
            // The password is known to this box before the program asks with it.
            DB::table('room_streams_in')->where('id', $s->id)->update(['pull_hash' => hash('sha256', $password)]);
            try {
                $ingress = $this->ingress->start((string) $s->room, self::identity((string) $s->id), (string) $s->name, self::address((string) $s->id, $password));
            } catch (Throwable) {
                DB::table('room_streams_in')->where('id', $s->id)->update(['entry_failed_at' => now()]);

                return;
            }
            $kept = DB::table('room_streams_in')->where('id', $s->id)->where('status', self::OPEN)
                ->update(['ingress_id' => $ingress, 'entered_at' => now(), 'entry_failed_at' => null, 'updated_at' => now()]);
            if ($kept !== 1) {
                // It was taken out while the call server made the tile.
                rescue(fn () => $this->ingress->stop($ingress), null, false);
            }
        } catch (Throwable) {
            // The call server did not answer. The next sign of life of the stream tries again.
        } finally {
            $lock->release();
        }
    }

    /** Takes the tile away. The address stays. */
    private function leave(object $s): void
    {
        if ($s->ingress_id === null) {
            return;
        }
        DB::table('room_streams_in')->where('id', $s->id)->update(['ingress_id' => null, 'pull_hash' => null, 'entered_at' => null, 'updated_at' => now()]);
        rescue(fn () => $this->ingress->stop((string) $s->ingress_id), null, false);
        // The call server ends the tile with the ingress. This takes the tile out also when the program died.
        rescue(fn () => $this->server->removeParticipant((string) $s->room, self::identity((string) $s->id)), null, false);
    }

    private function close(object $s, string $reason, ?string $by = null): void
    {
        DB::table('room_streams_in')->where('id', $s->id)->where('status', self::OPEN)
            ->update(['status' => self::ENDED, 'end_reason' => $reason, 'ended_by_user_id' => $by, 'ended_at' => now(), 'updated_at' => now()]);
        $this->leave($s);
    }

    /** Mutes each sound of the tile. The picture stays. True when no sound is on. */
    private function silence(object $s): bool
    {
        try {
            $identity = self::identity((string) $s->id);
            foreach ($this->server->tracksOf((string) $s->room, $identity) as $track) {
                if ($track['type'] === 'VIDEO') {
                    continue;
                }
                $this->server->mutePublishedTrack((string) $s->room, $identity, $track['sid'], true);
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** Every minute: a tile whose stream stopped leaves the call, and an old address that sends nothing ends. Nothing to do means one short read. */
    public function tick(): int
    {
        if (! $this->built()) {
            return 0;
        }
        $done = 0;
        foreach (DB::table('room_streams_in')->where('status', self::OPEN)->orderBy('created_at')->limit(200)->get() as $s) {
            $quiet = $s->seen_at === null || Carbon::parse($s->seen_at)->lt(now()->subMinute());
            if ($quiet && Carbon::parse($s->created_at)->lt(now()->subHours(self::HOURS))) {
                $this->close($s, 'time');
                $done++;
            } elseif ($quiet && $s->ingress_id !== null) {
                $this->leave($s);
                $done++;
            }
        }

        return $done;
    }

    // =========================================================================
    // Names
    // =========================================================================

    /** The name of the tile on the call server. The browser knows a stream by it (roomPresentation.js, isStreamIdentity). */
    public static function identity(string $id): string
    {
        return '@stream-'.str_replace('-', '', $id).':stream.invalid';
    }

    private static function address(string $id, string $password): string
    {
        return rtrim((string) config('room_broadcast.pull_from'), '/').'?streamid=read:in/'.$id.':call:'.$password;
    }

    /** Where a tool sends to, or null when this box knows no address of its own. */
    public static function sendTo(): ?string
    {
        $public = rtrim((string) config('room_broadcast.rtmp_public'), '/');

        return $public === '' ? null : $public.'/in';
    }

    private function row(string $id): ?object
    {
        return Str::isUuid($id) && $this->built() ? DB::table('room_streams_in')->find($id) : null;
    }

    /** @return array{0: object, 1: array<string, mixed>} an open stream of a room this person hosts */
    private function ofHost(User $by, string $id): array
    {
        $s = $this->row($id);
        $ref = $s === null || $s->status !== self::OPEN ? null : $this->rooms->room((string) $s->room_kind, (string) $s->room_id);
        if ($ref === null) {
            throw new RuntimeException(__('This stream has ended.'));
        }
        if (! $this->isHost($by, $ref)) {
            throw new RuntimeException(__('Only the host of the room does this.'));
        }

        return [$s, $ref];
    }
}
