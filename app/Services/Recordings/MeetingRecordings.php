<?php

namespace App\Services\Recordings;

use App\Http\Presenters\CandidacyPanel;
use App\Jobs\Recordings\FinishMeetingRecording;
use App\Models\User;
use App\Services\PublicRecordService;
use App\Services\Rooms\LiveKitRoomAdmin;
use App\Services\Transcripts\MeetingTranscripts;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Work row W-1119, lane 3: the one owner of the recording of a call or a meeting, and of its rules.
 * The files are in RecordingFiles. The control bar of a call reads the state through MeetingState.
 *
 *   Who starts it     the presiding person of the body, or the owner of the room (MeetingTranscripts::mayTurn).
 *                     The picture is made in the browser of that person (lib/callRecording.js) and
 *                     sent in short pieces.
 *   Who ends it       the person who started it, and the present host of the room. It also ends when the
 *                     meeting closes, when the room becomes encrypted, when the device is silent for a
 *                     time (RecordingSizing), and before the disk is full. What arrived is kept.
 *   Everyone is told  MeetingState shows a sign to every person, and to a person who has not joined yet.
 *   Encrypted room    never recorded.
 *   Public body       anyone may watch. The recording is published by itself when it ends; the person who
 *                     starts it may choose to publish it by hand instead (operator ruling on question
 *                     idea-meeting-ui-1). Until then only the host and the person who recorded see it.
 *                     A published recording stays: it is part of the public record.
 *   Private room      only its members watch, with the same rule about earlier calls as its transcript.
 *                     It is never published. The owner of the room may delete it.
 *
 * A refused act throws RecordingRefused with one plain sentence.
 */
class MeetingRecordings
{
    public const TABLE = 'meeting_recordings';

    public const ON = 'on';

    public const SAVING = 'saving';

    public const READY = 'ready';

    public const AUTO = 'auto';

    public const MANUAL = 'manual';

    public const NEVER = 'never';

    /** Why a recording ended. */
    public const BY_PERSON = 'person';

    public const BY_MEETING = 'meeting';

    public const BY_DEVICE = 'device';

    public const BY_DISK = 'disk';

    /** The types a browser records, and the file name end of each. */
    public const TYPES = ['video/webm' => 'webm', 'video/mp4' => 'mp4'];

    /** The parts of one recording. Each return after a reload adds one. */
    public const PARTS_MAX = 100;

    public const PAGE_ROWS = 24;

    /** A recording whose device sent nothing for this long waits for that device: its browser may go on. */
    public const WAIT_SECONDS = 10;

    /** The public record subject of each kind of public room, as for a transcript. */
    private const SUBJECTS = ['legislature' => 'legislatures', 'court' => 'cases', 'board' => 'boards', 'committee' => 'committee_meetings'];

    private ?bool $ready = null;

    public function __construct(private readonly MeetingTranscripts $rooms, private readonly RecordingFiles $files, private readonly RecordingSizing $sizing) {}

    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable(self::TABLE);
    }

    // ── Who ──────────────────────────────────────────────────────────────────────────────────

    public function find(string $id): ?object
    {
        return Str::isUuid($id) && $this->ready() ? DB::table(self::TABLE)->where('id', $id)->first() : null;
    }

    /** The presiding person of the body, or the owner of the room. */
    public function mayTurn(?User $user, array $ref): bool
    {
        return $this->rooms->mayTurn($user, $ref);
    }

    /** The host of the room now, and the person who recorded. */
    public function manages(?User $user, object $r): bool
    {
        if ($user === null) {
            return false;
        }
        if ((string) $r->started_by_user_id === (string) $user->getKey()) {
            return ! $r->is_private || $this->isReader($user, $r);
        }
        $ref = $this->rooms->room((string) $r->room_kind, (string) $r->room_id);

        return $ref !== null && $this->rooms->mayTurn($user, $ref);
    }

    /** A person who may watch: anyone for a published one, the members for a private one. Nobody while it runs. */
    public function mayWatch(?User $user, object $r): bool
    {
        if ($r->status === self::ON) {
            return false;
        }

        return $r->is_private ? $this->isReader($user, $r) : ($r->published_at !== null || $this->manages($user, $r));
    }

    /** The rule of the transcript of the same room decides who belongs to a private room. */
    private function isReader(?User $user, object $r): bool
    {
        return $this->rooms->mayReadTranscript($user, (object) ['room_kind' => $r->room_kind, 'room_id' => $r->room_id,
            'is_private' => (bool) $r->is_private, 'started_by_user_id' => $r->started_by_user_id, 'closed_at' => $r->ended_at]);
    }

    public function mayPublish(?User $user, object $r): bool
    {
        return ! $r->is_private && $r->status !== self::ON && $r->published_at === null && $this->manages($user, $r);
    }

    /** The owner of its private room; when the room is gone, the person who recorded. */
    public function mayDelete(?User $user, object $r): bool
    {
        if ($user === null || ! $r->is_private || $r->status === self::ON) {
            return false;
        }
        $ref = $this->rooms->room((string) $r->room_kind, (string) $r->room_id);

        return $ref !== null ? $this->rooms->mayTurn($user, $ref) : (string) $r->started_by_user_id === (string) $user->getKey();
    }

    // ── The room now ─────────────────────────────────────────────────────────────────────────

    /** The recording that runs in this room, or null. A silent one ends here too, so the sign is true with no scheduler. */
    public function active(array $ref): ?object
    {
        if (! $this->ready()) {
            return null;
        }
        $r = DB::table(self::TABLE)->where('room_kind', $ref['kind'])->where('room_id', $ref['id'])->where('status', self::ON)->orderByDesc('started_at')->first();
        if ($r !== null && $this->silent($r)) {
            $this->close($r, self::BY_DEVICE);

            return null;
        }

        return $r;
    }

    private function silent(object $r): bool
    {
        return Carbon::parse($r->last_piece_at ?? $r->started_at)->lt(now()->subSeconds($this->sizing->silentSeconds()));
    }

    /** True when the device of the person who records sent nothing for some seconds. */
    public function waits(object $r): bool
    {
        return Carbon::parse($r->last_piece_at ?? $r->started_at)->lt(now()->subSeconds(self::WAIT_SECONDS));
    }

    /** Why nobody may start a recording in this room now, or null. */
    public function closed(array $ref): ?string
    {
        return match (true) {
            (bool) $ref['encrypted'] => __('An encrypted room is never recorded.'),
            ! $ref['open'] => __('This meeting is closed.'),
            ! $this->sizing->mayStart($this->files->root()) => __('The disk of this box has no room for a recording.'),
            default => null,
        };
    }

    /** Does this room have a recording that this person may watch? */
    public function hasPast(?User $user, array $ref): bool
    {
        foreach ($this->ofRoom($ref)->limit(5)->get() as $r) {
            if ($this->mayWatch($user, $r)) {
                return true;
            }
        }

        return false;
    }

    private function ofRoom(array $ref): Builder
    {
        return DB::table(self::TABLE)->where('room_kind', $ref['kind'])->where('room_id', $ref['id'])->where('status', '!=', self::ON)->orderByDesc('started_at');
    }

    // ── Start, pieces, end ───────────────────────────────────────────────────────────────────

    /** The host starts the recording of the room. The browser then sends the pieces of part 1. */
    public function start(User $by, array $ref, string $type, string $publish = self::AUTO): object
    {
        if (! $this->ready()) {
            throw new RecordingRefused(__('This box needs a database update before that can be saved.'), 503);
        }
        if (! $this->mayTurn($by, $ref)) {
            throw new RecordingRefused(__('Only the presiding person or the owner of this room starts a recording.'), 403);
        }
        if (($why = $this->closed($ref)) !== null) {
            throw new RecordingRefused($why);
        }

        return Cache::lock('meeting-recordings:start:'.$ref['kind'].':'.$ref['id'], 10)->block(5, function () use ($by, $ref, $type, $publish) {
            if ($this->active($ref) !== null) {
                throw new RecordingRefused(__('This room is recorded already.'), 409);
            }
            $id = (string) Str::uuid();
            $now = now();
            DB::table(self::TABLE)->insert([
                'id' => $id, 'room_kind' => $ref['kind'], 'room_id' => $ref['id'], 'title' => mb_substr((string) $ref['title'], 0, 255),
                'is_private' => (bool) $ref['private'], 'jurisdiction_id' => $ref['jurisdiction_id'], 'status' => self::ON,
                'parts' => json_encode([self::newPart(1, $type)]), 'started_by_user_id' => (string) $by->getKey(), 'started_at' => $now, 'last_piece_at' => null,
                // A private recording is never published. A public one is, by itself, unless the person chose to do it by hand.
                'publish' => $ref['private'] ? self::NEVER : ($publish === self::MANUAL ? self::MANUAL : self::AUTO),
                'created_at' => $now, 'updated_at' => $now,
            ]);

            $this->tell($ref, true);

            return $this->find($id);
        });
    }

    /**
     * The call server gives the sign to every person in the call, also to a person of another box. The state of the room
     * (MeetingState) gives it too, so a call server that does not answer hides nothing on this box.
     */
    private function tell(?array $ref, bool $on): void
    {
        $room = (string) ($ref['matrix_room_id'] ?? '');
        if ($room !== '') {
            rescue(fn () => app(LiveKitRoomAdmin::class)->tellRoom($room, $on ? ['recording' => true] : []), null, false);
        }
    }

    /** The person who records came back after a reload or a lost connection: a new part begins. Returns its number. */
    public function resume(User $by, object $r, string $type): int
    {
        $this->own($by, $r);
        $ref = $this->rooms->room((string) $r->room_kind, (string) $r->room_id);
        if ($r->status !== self::ON || $ref === null || ! $this->mayTurn($by, $ref) || ($why = $this->closed($ref)) !== null) {
            throw new RecordingRefused($why ?? __('This recording has ended.'), 410);
        }

        $this->tell($ref, true);

        return DB::transaction(function () use ($r, $type) {
            $parts = self::parts(DB::table(self::TABLE)->where('id', $r->id)->lockForUpdate()->first());
            if (count($parts) >= self::PARTS_MAX) {
                throw new RecordingRefused(__('This recording has ended.'), 410);
            }
            $n = 1 + (int) max(array_column($parts, 'n') ?: [0]);
            $parts[] = self::newPart($n, $type);
            DB::table(self::TABLE)->where('id', $r->id)->update(['parts' => json_encode($parts), 'last_piece_at' => now(), 'updated_at' => now()]);

            return $n;
        });
    }

    /**
     * Writes one piece of one part. $at is the byte where the piece starts. A piece that arrived already is counted as
     * arrived, so a browser that lost the answer sends it again with no harm.
     *
     * @return int the bytes of this part the box has now
     */
    public function piece(User $by, object $r, int $n, int $at, string $bytes): int
    {
        $this->own($by, $r);
        if ($r->status !== self::ON) {
            throw new RecordingRefused(__('This recording has ended.'), 410);
        }
        if ($bytes === '' || strlen($bytes) > $this->sizing->pieceBytes()) {
            throw new RecordingRefused(__('This piece of the recording cannot be used.'));
        }
        $room = $this->sizing->room($this->files->root());
        if ($room !== null && $room < strlen($bytes)) {
            $this->close($r, self::BY_DISK);
            throw new RecordingRefused(__('The disk of this box is almost full, so the recording ended. What was recorded until now is kept.'), 507);
        }

        return $this->files->append($r, $n, $at, $bytes);
    }

    /** The person who records or the host of the room ends it. */
    public function stop(User $by, object $r): void
    {
        $ref = $this->rooms->room((string) $r->room_kind, (string) $r->room_id);
        if ((string) $r->started_by_user_id !== (string) $by->getKey() && ! ($ref !== null && $this->mayTurn($by, $ref))) {
            throw new RecordingRefused(__('Only the person who records and the host of the room end the recording.'), 403);
        }
        $this->close($r, self::BY_PERSON, $by);
    }

    /** Ends a recording once. The first caller publishes it and queues the work on its files. */
    private function close(object $r, string $reason, ?User $by = null): void
    {
        $won = DB::table(self::TABLE)->where('id', $r->id)->where('status', self::ON)->update([
            'status' => self::SAVING, 'end_reason' => $reason, 'ended_by_user_id' => $by === null ? null : (string) $by->getKey(), 'ended_at' => now(), 'updated_at' => now(),
        ]);
        if ($won !== 1) {
            return;
        }
        $this->tell($this->rooms->room((string) $r->room_kind, (string) $r->room_id), false);
        $r = $this->find((string) $r->id);
        if ((int) $r->bytes === 0) {
            // Nothing arrived, so there is nothing to keep.
            DB::table(self::TABLE)->where('id', $r->id)->delete();
            $this->files->drop((string) $r->id);

            return;
        }
        if ($r->publish === self::AUTO && ! $r->is_private) {
            $this->makePublic($r, null);
        }
        FinishMeetingRecording::dispatch((string) $r->id);
    }

    // ── After the end ────────────────────────────────────────────────────────────────────────

    /** The host or the person who recorded publishes a recording that waits for it. */
    public function publish(User $by, object $r): void
    {
        if (! $this->mayPublish($by, $r)) {
            throw new RecordingRefused($r->is_private ? __('The recording of a private room is never published.') : __('Only the person who recorded and the host of the room publish it.'), 403);
        }
        $this->makePublic($r, $by);
    }

    private function makePublic(object $r, ?User $by): void
    {
        DB::transaction(function () use ($r, $by) {
            $won = DB::table(self::TABLE)->where('id', $r->id)->whereNull('published_at')->where('is_private', false)
                ->update(['published_at' => now(), 'published_by_user_id' => $by === null ? null : (string) $by->getKey(), 'updated_at' => now()]);
            if ($won !== 1 || ! isset(self::SUBJECTS[$r->room_kind])) {
                return;
            }
            // The public record entry of the body gives the address of the recording.
            $record = app(PublicRecordService::class)->publish(
                kind: 'minutes',
                title: PublicRecordService::fitTitle('Recording: '.$r->title),
                body: 'The recording of this meeting, with sound and picture. Watch it at /recordings/'.$r->id,
                attrs: [
                    'actor_user_id' => $by === null ? $r->started_by_user_id : (string) $by->getKey(),
                    'jurisdiction_id' => $r->jurisdiction_id,
                    'subject_type' => self::SUBJECTS[$r->room_kind],
                    'subject_id' => (string) $r->room_id,
                ],
            );
            DB::table(self::TABLE)->where('id', $r->id)->update(['public_record_id' => $record->id === null ? null : (string) $record->id]);
        });
    }

    /** The owner of a private room deletes its recording. A copy in a content project belongs to the owner of that project and stays. */
    public function delete(User $by, object $r): void
    {
        if (! $this->mayDelete($by, $r)) {
            throw new RecordingRefused($r->is_private ? __('Only the owner of the room deletes its recording.') : __('The recording of a public body is part of its public record. It is not deleted.'), 403);
        }
        DB::table(self::TABLE)->where('id', $r->id)->delete();
        $this->files->drop((string) $r->id);
    }

    // ── Lists and pages ──────────────────────────────────────────────────────────────────────

    /**
     * The recordings this person may watch, newest first: the published ones, the own ones and those of the private rooms
     * of the person; or those of one room. A page reads a bounded count of rows.
     *
     * @return array{rows: list<array<string, mixed>>, next: ?string}
     */
    public function listing(?User $user, ?array $ref = null, ?string $before = null): array
    {
        if (! $this->ready()) {
            return ['rows' => [], 'next' => null];
        }
        $q = $ref !== null ? $this->ofRoom($ref) : $this->forPerson($user);
        if ($before !== null) {
            $q->where('started_at', '<', $before);
        }
        $found = $q->limit(self::PAGE_ROWS + 1)->get();
        $more = $found->count() > self::PAGE_ROWS;
        $found = $found->take(self::PAGE_ROWS);

        return [
            'rows' => $found->filter(fn ($r) => $this->mayWatch($user, $r))->map(fn ($r) => $this->row($r))->values()->all(),
            'next' => $more ? MeetingTranscripts::iso($found->last()->started_at) : null,
        ];
    }

    private function forPerson(?User $user): Builder
    {
        $q = DB::table(self::TABLE)->where('status', '!=', self::ON)->orderByDesc('started_at');
        if ($user === null) {
            return $q->whereNotNull('published_at');
        }
        $uid = (string) $user->getKey();

        return $q->where(fn ($w) => $w->whereNotNull('published_at')->orWhere('started_by_user_id', $uid)
            ->orWhere(fn ($p) => $p->where('is_private', true)->where('room_kind', 'private')
                ->whereIn('room_id', DB::table('social_memberships')->where('user_id', $uid)->whereNull('deleted_at')->select('space_id')))
            ->orWhere(fn ($p) => $p->where('is_private', true)->where('room_kind', 'board')
                ->whereIn('room_id', DB::table('board_seats')->where('holder_user_id', $uid)->whereNull('deleted_at')->select('board_id'))));
    }

    /** @return array<string, mixed> */
    public function row(object $r): array
    {
        return ['id' => (string) $r->id, 'title' => (string) $r->title, 'started_at' => MeetingTranscripts::iso($r->started_at), 'seconds' => (int) $r->seconds,
            'bytes' => (int) $r->bytes, 'private' => (bool) $r->is_private, 'published' => $r->published_at !== null, 'saving' => $r->status === self::SAVING,
            'page' => '/recordings/'.$r->id];
    }

    /** What the page of one recording shows. @return array<string, mixed> */
    public function view(?User $user, object $r): array
    {
        $ref = $this->rooms->room((string) $r->room_kind, (string) $r->room_id);
        $by = (string) $r->started_by_user_id;

        return $this->row($r) + [
            'by' => $by === '' ? null : (CandidacyPanel::displayNames([$by])[$by] ?? null),
            'end_reason' => $r->end_reason,
            'room' => $ref['path'] ?? null,
            'in_public_record' => $r->public_record_id !== null,
            'files' => array_map(fn (array $p) => ['n' => $p['n'], 'type' => $p['type'], 'seconds' => (int) round(self::length($p)), 'url' => '/recordings/'.$r->id.'/file/'.$p['n'],
                'captions' => '/recordings/'.$r->id.'/captions/'.$p['n']], self::filled($r)),
            'transcripts' => $this->files->transcriptsOf($r)->filter(fn ($t) => $this->rooms->mayReadTranscript($user, $t))->map(fn ($t) => '/transcripts/'.$t->id)->values()->all(),
        ];
    }

    // ── The scheduler ────────────────────────────────────────────────────────────────────────

    /** Ends the recordings whose meeting closed, whose room became encrypted or whose device is silent. A bounded batch. */
    public function closeEnded(int $limit = 50): int
    {
        $ended = 0;
        foreach (DB::table(self::TABLE)->where('status', self::ON)->orderBy('started_at')->limit($limit)->get() as $r) {
            $ref = $this->rooms->room((string) $r->room_kind, (string) $r->room_id);
            $reason = $ref === null || ! $ref['open'] || $ref['encrypted'] ? self::BY_MEETING : ($this->silent($r) ? self::BY_DEVICE : null);
            if ($reason !== null) {
                $this->close($r, $reason);
                $ended++;
            }
        }

        return $ended;
    }

    /** Queues again the recordings whose finishing work was lost. A bounded batch. */
    public function requeue(int $limit = 20): int
    {
        $rows = DB::table(self::TABLE)->where('status', self::SAVING)->where('updated_at', '<', now()->subMinutes(15))->orderBy('updated_at')->limit($limit)->pluck('id');
        foreach ($rows as $id) {
            DB::table(self::TABLE)->where('id', $id)->update(['updated_at' => now()]);
            FinishMeetingRecording::dispatch((string) $id);
        }

        return $rows->count();
    }

    // ── Small tools ──────────────────────────────────────────────────────────────────────────

    private function own(User $by, object $r): void
    {
        if ((string) $r->started_by_user_id !== (string) $by->getKey()) {
            throw new RecordingRefused(__('Only the person who records sends the recording.'), 403);
        }
    }

    /**
     * One file. `spans` are the times it covers: [start, seconds]. A file made of several parts covers several.
     *
     * @return array{n: int, name: string, type: string, bytes: int, spans: list<array{0: string, 1: float}>}
     */
    private static function newPart(int $n, string $type): array
    {
        return ['n' => $n, 'name' => 'part-'.$n.'.'.(self::TYPES[$type] ?? 'webm'), 'type' => $type, 'bytes' => 0, 'spans' => []];
    }

    /** @return list<array{n: int, name: string, type: string, bytes: int, spans: list<array{0: string, 1: float}>}> */
    public static function parts(?object $r): array
    {
        $parts = json_decode((string) ($r->parts ?? '[]'), true);

        return is_array($parts) ? array_values($parts) : [];
    }

    /** The parts that hold something. */
    public static function filled(object $r): array
    {
        return array_values(array_filter(self::parts($r), fn (array $p) => $p['bytes'] > 0));
    }

    public static function length(array $part): float
    {
        return (float) array_sum(array_column($part['spans'], 1));
    }
}
