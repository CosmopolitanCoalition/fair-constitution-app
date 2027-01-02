<?php

namespace App\Services\Music;

use App\Services\Assistant\VoiceCommands;
use App\Services\Media\ConnectorSpeakerOutput;
use App\Services\Media\SpeakerOutput;
use App\Services\Sharing\Audience;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0621 - rooms, the speaker in each room, and what plays in each room.
 *
 * A room is a name a person gives, with the speaker in it or no speaker. A room of a household is
 * seen and used by every member of that household. The speaker of a room is reached through the
 * speaker output interface (SpeakerOutput), as the person who set up the room: that person's
 * connected service (Home Assistant by default, or a direct connector) holds the speaker.
 *
 * Each room has one play queue. "Play it in the kitchen" sends the queue to the kitchen speaker:
 * the first track starts and the others follow in the speaker's own queue. A room with no
 * speaker plays on the display of the person who asked, and the answer says so.
 *
 * A speaker named directly, with no room of that name, is used as a room too.
 */
class MusicRooms
{
    private const ROOMS = 'music_rooms';

    private const QUEUES = 'music_queues';

    /** Words that mean the display the person is at. */
    public const SCREEN_WORDS = 'media_here';

    /** The most tracks one play sends to a speaker. */
    private const SPEAKER_QUEUE = 25;

    /** The most tracks one queue holds. */
    private const QUEUE_MAX = 500;

    /** The most rooms one person sees. */
    private const ROOMS_MAX = 100;

    public const ACTIONS = ['play', 'pause', 'stop', 'next', 'previous', 'volume', 'volume_up', 'volume_down'];

    public function __construct(
        private readonly SpeakerOutput $output,
        private readonly MusicLibrary $library,
        private readonly Audience $audience,
    ) {}

    public function ready(): bool
    {
        return Schema::hasTable(self::ROOMS) && Schema::hasTable(self::QUEUES);
    }

    // ── Rooms ────────────────────────────────────────────────────────────────────────────────

    /**
     * The rooms this person sees: their own, and the rooms of the households they belong to.
     *
     * @return list<array{id: string, name: string, speaker_id: ?string, speaker_name: ?string, household_id: ?string, mine: bool}>
     */
    public function rooms(string $viewerId): array
    {
        if (! $this->ready()) {
            return [];
        }
        $households = $this->audience->households($viewerId);
        $rows = DB::table(self::ROOMS)
            ->where(fn ($w) => $w->where(fn ($q) => $q->where('user_id', $viewerId)->whereNull('household_id'))
                ->when($households !== [], fn ($q) => $q->orWhereIn('household_id', $households)))
            ->orderBy('name')->limit(self::ROOMS_MAX)->get();
        // A room of a household is used through the speaker of the person who added it. When that
        // person is no longer a full member of the household, the others do not see the room.
        $still = [];
        $rows = $rows->filter(function ($r) use ($viewerId, &$still) {
            $owner = (string) $r->user_id;
            if ($owner === $viewerId || $r->household_id === null) {
                return $owner === $viewerId;
            }
            $still[$owner] ??= $this->audience->households($owner, true);

            return in_array((string) $r->household_id, $still[$owner], true);
        })->values();

        return $rows->map(fn ($r) => $this->shape($viewerId, $r))->all();
    }

    /**
     * Makes a room, or changes one the person made. A speaker must be one of the person's own
     * speakers. A household must be one the person is a full member of.
     *
     * @return array<string, mixed>|string the room, or a sentence
     */
    public function save(string $userId, ?string $id, string $name, ?string $speakerId, ?string $householdId): array|string
    {
        if (! $this->ready()) {
            return __('Rooms are not set up on this box yet.');
        }
        $name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($name))), 0, 60);
        if ($name === '') {
            return __('Give the room a name.');
        }
        if ($householdId !== null && ! in_array($householdId, $this->audience->households($userId, true), true)) {
            return __('Choose a household you belong to. A guest of a household does not add rooms to it.');
        }
        $speakerName = null;
        if ($speakerId !== null) {
            $speaker = $this->output->byId($userId, $speakerId);
            if ($speaker === null) {
                return __('That speaker is not one of your speakers.');
            }
            $speakerName = mb_substr((string) $speaker['name'], 0, 120);
        }
        $row = ['name' => $name, 'speaker_id' => $speakerId, 'speaker_name' => $speakerName, 'household_id' => $householdId, 'updated_at' => now()];
        if ($id !== null) {
            $have = Str::isUuid($id) ? DB::table(self::ROOMS)->where('id', $id)->first() : null;
            if ($have === null || (string) $have->user_id !== $userId) {
                return __('That room was not found. Only the person who added a room changes it.');
            }
            DB::table(self::ROOMS)->where('id', $id)->update($row);
        } else {
            $id = (string) Str::uuid();
            DB::table(self::ROOMS)->insert($row + ['id' => $id, 'user_id' => $userId, 'created_at' => now()]);
        }

        return $this->shape($userId, DB::table(self::ROOMS)->where('id', $id)->first());
    }

    public function delete(string $userId, string $id): ?string
    {
        $have = $this->ready() && Str::isUuid($id) ? DB::table(self::ROOMS)->where('id', $id)->first() : null;
        if ($have === null || (string) $have->user_id !== $userId) {
            return __('That room was not found. Only the person who added a room removes it.');
        }
        DB::table(self::QUEUES)->where('room_key', 'room:'.$id)->delete();
        DB::table(self::ROOMS)->where('id', $id)->delete();

        return null;
    }

    /**
     * The place a spoken name means: a room, a speaker of the person, or this screen.
     * Null when the name is none of these.
     *
     * @return array{key: string, name: string, owner: string, speaker: ?string, room: ?string}|null
     */
    public function place(string $viewerId, string $spoken): ?array
    {
        $said = ConnectorSpeakerOutput::clean($spoken);
        if ($said === '' || \App\Services\Assistant\Voice\CommandWords::current()->isEither(self::SCREEN_WORDS, $said)) {
            return $this->screen($viewerId);
        }
        $best = null;
        foreach ($this->rooms($viewerId) as $room) {
            $have = ConnectorSpeakerOutput::clean($room['name']);
            if ($have === '') {
                continue;
            }
            // Whole words only: "it" is not the kitchen.
            $score = $have === $said ? 2 : (\App\Services\Flows\Spoken\SpokenScript::holds($have, $said) ? 1 : 0);
            if ($score > 0 && ($best === null || $score > $best[0])) {
                $best = [$score, $room];
            }
        }
        if ($best !== null) {
            $room = $best[1];
            $owner = DB::table(self::ROOMS)->where('id', $room['id'])->value('user_id');

            return ['key' => 'room:'.$room['id'], 'name' => $room['name'], 'owner' => (string) $owner, 'speaker' => $room['speaker_id'], 'room' => $room['id']];
        }
        $speaker = $this->output->find($viewerId, $spoken);
        if ($speaker !== null) {
            return ['key' => 'speaker:'.$speaker['id'].':'.$viewerId, 'name' => (string) $speaker['name'], 'owner' => $viewerId, 'speaker' => (string) $speaker['id'], 'room' => null];
        }

        return null;
    }

    /** True when the name is a room the person sees. A speaker name alone does not count. */
    public function isRoom(string $viewerId, string $spoken): bool
    {
        $p = $this->ready() ? $this->place($viewerId, $spoken) : null;

        return $p !== null && $p['room'] !== null;
    }

    /** @return array{key: string, name: string, owner: string, speaker: null, room: null} */
    private function screen(string $viewerId): array
    {
        return ['key' => 'screen:'.$viewerId, 'name' => __('this screen'), 'owner' => $viewerId, 'speaker' => null, 'room' => null];
    }

    // ── Play ─────────────────────────────────────────────────────────────────────────────────

    /**
     * Plays tracks in a place. The person must be able to hear every track that is sent. A room
     * with a speaker gets the tracks through the speaker output interface. A room with no speaker,
     * or a speaker that does not answer, plays on the person's own display.
     *
     * @param  list<string>  $trackIds
     * @return array{text: string, data: array<string, mixed>}
     */
    public function play(string $viewerId, array $trackIds, string $where): array
    {
        if (! $this->ready() || ! $this->library->ready()) {
            return $this->say(__('The music library is not set up on this box yet.'));
        }
        $place = $this->place($viewerId, $where);
        if ($place === null) {
            return $this->say(__('I do not know a room called :where.', ['where' => trim($where)]));
        }
        $tracks = array_slice($this->library->audible($viewerId, $trackIds), 0, self::QUEUE_MAX);
        if ($tracks === []) {
            return $this->say(__('There is nothing to play.'));
        }
        $first = $tracks[0];
        if ($place['speaker'] !== null) {
            $said = '';
            $one = false;
            foreach (array_slice($tracks, 0, self::SPEAKER_QUEUE) as $i => $track) {
                $url = $this->library->speakerAddress($viewerId, $track);
                if ($url === null) {
                    continue;
                }
                $said = $this->output->playMedia($place['owner'], $place['speaker'], $url, $track->title.'.'.pathinfo((string) $track->path, PATHINFO_EXTENSION), $i > 0);
                if ($said !== '' && $i > 0) {
                    // A speaker that takes no queue plays the first track only. The room queue still holds every track.
                    $said = '';
                    $one = $i === 1;
                    break;
                }
                if ($said !== '') {
                    break;
                }
            }
            if ($said === '') {
                $this->keep($place['key'], $viewerId, $tracks);

                return $this->say(__('Playing :title in :name.', ['title' => $first->title, 'name' => $place['name']])
                    .($one ? ' '.__('This speaker takes one file at a time, so only this one of :count plays.', ['count' => count($tracks)]) : ''), ['where' => $place['key'], 'room' => $place['name'], 'track' => (string) $first->id, 'count' => count($tracks), 'fallback' => false]);
            }
            // The speaker did not take the track. The display plays it, and the answer says why.
            $screen = $this->screen($viewerId);
            $this->keep($screen['key'], $viewerId, $tracks);
            $this->showOnScreen($viewerId);

            return $this->say($said.' '.__('Playing :title on this screen instead.', ['title' => $first->title]), ['where' => $screen['key'], 'room' => $place['name'], 'track' => (string) $first->id, 'count' => count($tracks), 'fallback' => true]);
        }
        $screen = $this->screen($viewerId);
        $this->keep($screen['key'], $viewerId, $tracks);
        $this->showOnScreen($viewerId);
        if ($place['room'] !== null) {
            return $this->say(__(':name has no speaker. Playing :title on this screen.', ['name' => $place['name'], 'title' => $first->title]), ['where' => $screen['key'], 'room' => $place['name'], 'track' => (string) $first->id, 'count' => count($tracks), 'fallback' => true]);
        }

        return $this->say(__('Playing :title on this screen.', ['title' => $first->title]), ['where' => $screen['key'], 'room' => null, 'track' => (string) $first->id, 'count' => count($tracks), 'fallback' => false]);
    }

    /**
     * Play, pause, stop, next, previous or volume in a place. A room with a speaker asks the
     * speaker. This screen follows the queue row, which its music page reads.
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    public function control(string $viewerId, string $where, string $action, ?int $level = null): array
    {
        if (! $this->ready()) {
            return $this->say(__('The music library is not set up on this box yet.'));
        }
        if (! in_array($action, self::ACTIONS, true)) {
            return $this->say(__('That is not something the player does.'));
        }
        $place = $this->place($viewerId, $where);
        if ($place === null) {
            return $this->say(__('I do not know a room called :where.', ['where' => trim($where)]));
        }
        if ($action === 'volume' && $level === null) {
            return $this->say(__('Say a volume from 0 to 100.'));
        }
        $level = $level !== null ? max(0, min(100, $level)) : null;
        // A room with no speaker is played on this screen.
        $key = $place['speaker'] !== null ? $place['key'] : $this->screen($viewerId)['key'];
        $queue = DB::table(self::QUEUES)->where('room_key', $key)->first();
        if ($place['speaker'] !== null) {
            $said = $this->output->act($place['owner'], $place['speaker'], $action, $level);
            if ($said !== '') {
                return $this->say($said);
            }
        } elseif ($queue === null) {
            return $this->say(__('Nothing is playing on this screen.'));
        }
        if ($queue !== null) {
            $this->step($queue, $action, $level);
        }
        $facts = ['name' => $place['name'], 'level' => $level];
        $said = $place['speaker'] !== null ? match ($action) {
            'play' => __('Playing in :name.', $facts),
            'pause' => __('Paused in :name.', $facts),
            'stop' => __('Stopped in :name.', $facts),
            'next' => __('Skipped in :name.', $facts),
            'previous' => __('Went back one in :name.', $facts),
            'volume' => __('Volume :level in :name.', $facts),
            'volume_up' => __('Volume up in :name.', $facts),
            default => __('Volume down in :name.', $facts),
        } : match ($action) {
            'play' => __('Playing on this screen.', $facts),
            'pause' => __('Paused on this screen.', $facts),
            'stop' => __('Stopped on this screen.', $facts),
            'next' => __('Skipped on this screen.', $facts),
            'previous' => __('Went back one on this screen.', $facts),
            'volume' => __('Volume :level on this screen.', $facts),
            'volume_up' => __('Volume up on this screen.', $facts),
            default => __('Volume down on this screen.', $facts),
        };

        return $this->say($said, ['where' => $key, 'action' => $action]);
    }

    /**
     * What plays in one place, for a person who may see it. Tracks the person may not hear are
     * shown with no title. Null when the person may not see the place.
     *
     * @return array<string, mixed>|null
     */
    public function queue(string $viewerId, string $key): ?array
    {
        if (! $this->ready() || ! $this->maySeeQueue($viewerId, $key)) {
            return null;
        }
        $row = DB::table(self::QUEUES)->where('room_key', $key)->first();
        if ($row === null) {
            return ['key' => $key, 'tracks' => [], 'position' => 0, 'state' => 'stopped', 'volume' => null, 'version' => 0];
        }
        $ids = json_decode((string) $row->items, true);
        $ids = is_array($ids) ? array_map('strval', $ids) : [];
        $heard = collect($this->library->present($viewerId, $this->library->audible($viewerId, $ids)))->keyBy('id');
        $tracks = array_map(fn ($id) => $heard[$id] ?? ['id' => null, 'title' => null, 'hidden' => true], $ids);

        return ['key' => $key, 'tracks' => $tracks, 'position' => (int) $row->position, 'state' => (string) $row->state,
            'volume' => $row->volume !== null ? (int) $row->volume : null, 'version' => (int) $row->version];
    }

    /** The display reports what it plays now, so a spoken "next" starts from the right place. */
    public function report(string $viewerId, int $position, string $state, ?int $volume = null): ?string
    {
        if (! $this->ready() || ! in_array($state, ['playing', 'paused', 'stopped'], true)) {
            return __('That is not a state of the player.');
        }
        $key = $this->screen($viewerId)['key'];
        $row = DB::table(self::QUEUES)->where('room_key', $key)->first();
        if ($row === null) {
            return __('Nothing is playing on this screen.');
        }
        $count = count((array) json_decode((string) $row->items, true));
        DB::table(self::QUEUES)->where('id', $row->id)->update(['position' => max(0, min(max(0, $count - 1), $position)), 'state' => $state, 'updated_at' => now()]
            // A spoken "louder" starts from the level that the screen has now.
            + ($volume !== null ? ['volume' => max(0, min(100, $volume))] : []));

        return null;
    }

    private function maySeeQueue(string $viewerId, string $key): bool
    {
        if ($key === 'screen:'.$viewerId) {
            return true;
        }
        if (str_starts_with($key, 'speaker:')) {
            return str_ends_with($key, ':'.$viewerId);
        }
        if (str_starts_with($key, 'room:')) {
            $id = substr($key, 5);

            return in_array($id, array_column($this->rooms($viewerId), 'id'), true);
        }

        return false;
    }

    /**
     * Keeps the tracks as the queue of a place, from the first track, playing.
     *
     * @param  list<object>  $tracks
     */
    private function keep(string $key, string $userId, array $tracks): void
    {
        $ids = array_map(fn ($t) => (string) $t->id, $tracks);
        $have = DB::table(self::QUEUES)->where('room_key', $key)->first();
        $row = ['user_id' => $userId, 'items' => json_encode($ids), 'position' => 0, 'state' => 'playing', 'updated_at' => now()];
        if ($have !== null) {
            DB::table(self::QUEUES)->where('id', $have->id)->update($row + ['version' => (int) $have->version + 1]);
        } else {
            DB::table(self::QUEUES)->insert($row + ['id' => (string) Str::uuid(), 'room_key' => $key, 'volume' => null, 'version' => 1, 'created_at' => now()]);
        }
    }

    /** Moves a queue by one action. */
    private function step(object $queue, string $action, ?int $level): void
    {
        $count = count((array) json_decode((string) $queue->items, true));
        $position = (int) $queue->position;
        $state = (string) $queue->state;
        $volume = $queue->volume !== null ? (int) $queue->volume : 60;
        match ($action) {
            'next' => $position = min(max(0, $count - 1), $position + 1),
            'previous' => $position = max(0, $position - 1),
            'play' => $state = 'playing',
            'pause' => $state = 'paused',
            'stop' => $state = 'stopped',
            'volume' => $volume = (int) $level,
            'volume_up' => $volume = min(100, $volume + 10),
            'volume_down' => $volume = max(0, $volume - 10),
            default => null,
        };
        if (in_array($action, ['next', 'previous'], true)) {
            $state = 'playing';
        }
        DB::table(self::QUEUES)->where('id', $queue->id)->update(['position' => $position, 'state' => $state,
            'volume' => in_array($action, ['volume', 'volume_up', 'volume_down'], true) ? $volume : $queue->volume,
            'version' => (int) $queue->version + 1, 'updated_at' => now()]);
    }

    /** Asks the person's display to open the music page, which plays the screen queue. */
    private function showOnScreen(string $viewerId): void
    {
        VoiceCommands::sendToScreen($viewerId, 'nav', '/workspace/music?play=screen');
    }

    /** @return array<string, mixed> */
    private function shape(string $viewerId, object $r): array
    {
        return ['id' => (string) $r->id, 'name' => (string) $r->name, 'speaker_id' => $r->speaker_id !== null ? (string) $r->speaker_id : null,
            'speaker_name' => $r->speaker_name !== null ? (string) $r->speaker_name : null,
            'household_id' => $r->household_id !== null ? (string) $r->household_id : null, 'mine' => (string) $r->user_id === $viewerId];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{text: string, data: array<string, mixed>}
     */
    private function say(string $text, array $data = []): array
    {
        return ['text' => $text, 'data' => $data];
    }
}
