<?php

namespace App\Services\Rooms;

use App\Http\Presenters\CandidacyPanel;
use App\Models\GuestCallSeat;
use App\Models\MatrixRoom;
use App\Models\User;
use App\Services\Broadcast\Broadcasts;
use App\Services\Broadcast\Cohosts;
use App\Services\Display\VoicePrints;
use App\Services\Recordings\MeetingRecordings;
use App\Services\Recordings\RecordingFiles;
use App\Services\Recordings\RecordingSizing;
use App\Services\Transcripts\LiveCaptions;
use App\Services\Transcripts\MeetingSpeakers;
use App\Services\Transcripts\MeetingTranscripts;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Work row W-1119, lane 2: the one state of the running parts of a meeting, and the one door to turn
 * a part on or off. The control bar of a call (resources/js/Components/Shell/MeetingControls.vue), the
 * spoken words (Voice\CallWindowVoice) and the assistant tools (MeetingTools) all read this class.
 *
 * A PART OF A MEETING (an "item") says:
 *   key          transcript | speakers | recording | captions | broadcast | streams (KEYS names the order; a later part adds its own key)
 *   on           the part runs now in this room. Every person in the call sees it
 *   mine         it runs for or by this person
 *   by           who turned it on, or null
 *   by_rule      it runs because the record rule of a public body keeps it, with no act of a person
 *   can_on       this person may turn it on now
 *   can_off      this person may turn it off now
 *   needs        what the act of this moment asks for: 'reason' (a written reason to turn it off),
 *                'places' (the places a broadcast goes to), 'publish' (what happens with a recording at
 *                the end), 'address' (the name of a stream, for its send address), or null
 *   others       broadcasts of other people that this person ends by turning it off. An own one ends first
 *   why          one plain sentence when this person may not change it, or null
 *
 * The recording says also: id (the recording that runs), audience ('members' or 'public'), auto (it is
 * published by itself at the end), waits (its device sends nothing now), hours (the room on the disk) and
 * past (the address of the earlier recordings this person may watch).
 *
 * The speaker names say also: waits (the speaker service does not answer now) and voice (this person: 'none' taught
 * the box no voice, 'off' did and did not agree to its use in meetings, 'on' agreed).
 *
 * The streams in say also: streams (the ones this person sees, StreamsIn::listing) and waiting (how many stand at the
 * door, for the host only). `by` holds the names of the streams, not of people: that is the name under the tile.
 *
 * NO RULE IS HERE. Each part has its owner and its rules stay there:
 *   transcript   MeetingTranscripts and TranscriptPower: the presiding role or the owner of the room.
 *                Off in a public body: only with the power the body gave, and with a reason
 *   speakers     MeetingSpeakers: the presiding person or the owner of the room, while a transcript is kept
 *   recording    MeetingRecordings: the presiding person or the owner of the room starts it from the browser
 *                (lib/callRecording.js); that person and the host end it
 *   captions     LiveCaptions: any person who may read the room, for that person. Nobody is told who
 *                reads captions; the room sees only that somebody does
 *   broadcast    Broadcasts and Cohosts: a person in the room starts an own one; its owner, the host
 *                of a private room and an operator end it. The picture comes from the browser of the
 *                person, so the browser starts it (lib/roomBroadcast.js), after the person chose the places
 *   streams      StreamsIn: a person who may enter the room makes a send address; the presiding person or the
 *                owner of the room lets the stream in, mutes it and takes it out
 *
 * THE ROOM is named by its call room (the Matrix room id), which every call knows. Its body or private
 * room is found from it. A public square has no body and no host: it has only a broadcast. A room that another box
 * holds is seen as far as this box knows it.
 *
 * Nothing is stored here. A refused act throws RuntimeException with one plain sentence.
 */
class MeetingState
{
    public const TRANSCRIPT = 'transcript';

    public const SPEAKERS = 'speakers';

    public const RECORDING = 'recording';

    public const CAPTIONS = 'captions';

    public const BROADCAST = 'broadcast';

    public const STREAMS = 'streams';

    /** The parts, in the order a person sees them. */
    public const KEYS = [self::TRANSCRIPT, self::SPEAKERS, self::RECORDING, self::CAPTIONS, self::BROADCAST, self::STREAMS];

    /** The body or private room behind a call room: the entity of the Matrix room => the kind of GuestCalls. */
    private const KINDS = [
        MatrixRoom::ENTITY_LEGISLATURE => 'legislature', MatrixRoom::ENTITY_CASE => 'court', MatrixRoom::ENTITY_BOARD => 'board',
        MatrixRoom::ENTITY_COMMITTEE_MEETING => 'committee', MatrixRoom::ENTITY_SOCIAL_SPACE => 'private',
    ];

    /** The call of a person counts as running this long after the last sign of life of its device (it gives one every 20 seconds). */
    public const CALL_SECONDS = 90;

    public function __construct(
        private readonly MeetingTranscripts $transcripts,
        private readonly LiveCaptions $captions,
        private readonly Broadcasts $broadcasts,
        private readonly Cohosts $cohosts,
        private readonly MeetingRecordings $recordings,
        private readonly MeetingSpeakers $speakers,
        private readonly StreamsIn $streams,
    ) {}

    // =========================================================================
    // The room
    // =========================================================================

    /** @return array{room: string, jurisdiction_id: ?string, ref: ?array<string, mixed>} */
    public function place(string $room, ?string $jurisdictionId = null): array
    {
        $row = $room === '' ? null : DB::table('matrix_rooms')->where('matrix_room_id', $room)->whereNull('tombstoned_at')->first(['entity_type', 'entity_id']);
        $kind = $row === null ? null : (self::KINDS[(string) $row->entity_type] ?? null);

        return ['room' => $room, 'jurisdiction_id' => $jurisdictionId ?: null, 'ref' => $kind === null ? null : $this->transcripts->room($kind, (string) $row->entity_id)];
    }

    /**
     * The place of the call this person is in now, from the copy the device keeps on the box, or null.
     *
     * @return array{room: string, jurisdiction_id: ?string, ref: ?array<string, mixed>, title: string}|null
     */
    public function current(string $userId): ?array
    {
        $state = json_decode((string) (DB::table('dock_states')->where('user_id', $userId)->value('state') ?? ''), true);
        $call = is_array($state) ? ($state['call'] ?? null) : null;
        $d = is_array($call) ? ($call['descriptor'] ?? null) : null;
        if (! is_array($d) || ! is_string($d['room'] ?? null) || $d['room'] === '' || now()->getTimestampMs() - (int) ($call['beat'] ?? 0) > self::CALL_SECONDS * 1000) {
            return null;
        }
        $jurisdiction = ($d['mode'] ?? '') === 'commons' && is_string($d['jurisdictionId'] ?? null) ? $d['jurisdictionId'] : null;

        return $this->place($d['room'], $jurisdiction) + ['title' => trim((string) ($d['title'] ?? ''))];
    }

    /** Who may see the state of a room: everyone for a public body, the members of a private room, and whoever may enter any other room. */
    public function mayRead(?User $user, array $place): bool
    {
        if ($place['ref'] !== null) {
            return $this->transcripts->mayRead($user, $place['ref']);
        }

        return $user !== null && ($this->broadcasts->mayRead($user, $place['room'], $place['jurisdiction_id']) || $this->cohosts->mine((string) $user->getKey(), $place['room']) !== null);
    }

    // =========================================================================
    // What a person in the call sees
    // =========================================================================

    /** @return array{room: string, kind: ?string, id: ?string, items: list<array<string, mixed>>} */
    public function view(?User $user, array $place): array
    {
        $ref = $place['ref'];

        return [
            'room' => $place['room'],
            // The record of the room: the call of the person takes it, so the words reach the transcript from every page.
            'kind' => $ref['kind'] ?? null, 'id' => $ref['id'] ?? null,
            'items' => array_values(array_filter([
                $ref === null ? null : $this->transcript($user, $ref),
                $ref === null ? null : $this->speakersOf($user, $ref),
                $ref === null ? $this->recordingAway($user, $place) : $this->recording($user, $ref),
                $ref === null ? null : $this->captionsOf($user, $ref),
                $this->broadcast($user, $place),
                $ref === null ? null : $this->streamsOf($user, $ref),
            ])),
        ];
    }

    /**
     * What a call guest sees: every sign, and no switch. The seat is the right to see it.
     *
     * @return array{room: string, kind: null, id: null, items: list<array<string, mixed>>}
     */
    public function forGuest(GuestCallSeat $seat): array
    {
        $ref = $this->transcripts->room((string) $seat->room_kind, (string) $seat->room_entity_id);
        $view = $this->view(null, ['room' => (string) ($ref['matrix_room_id'] ?? ''), 'jurisdiction_id' => null, 'ref' => $ref]);
        $needs = __('This needs an account.');

        // The guest page gets no address of the room: the call of a guest needs none. A guest who waits is told what runs
        // before the entry, and gets no name of a person inside.
        $names = $seat->isAdmitted() ? [] : ['by' => null];

        return ['room' => 'guest:'.$seat->getKey(), 'kind' => null, 'id' => null,
            'items' => array_map(fn (array $item) => ['why' => $needs, 'can_on' => false, 'can_off' => false, 'needs' => null] + $names + (array_key_exists('past', $item) ? ['past' => null, 'hours' => null] : []) + (array_key_exists('streams', $item) ? ['streams' => []] : []) + $item, $view['items'])];
    }

    /** One part of a view, or null. */
    public static function item(array $view, string $key): ?array
    {
        foreach ($view['items'] as $item) {
            if ($item['key'] === $key) {
                return $item;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function row(string $key, array $with): array
    {
        return array_merge(['key' => $key, 'on' => false, 'mine' => false, 'by' => null, 'by_rule' => false, 'can_on' => false, 'can_off' => false, 'needs' => null, 'others' => 0, 'why' => null], $with);
    }

    /** @return array<string, mixed> */
    private function transcript(?User $user, array $ref): array
    {
        $s = $this->transcripts->state($user, $ref);
        $starter = $s['on'] && ! $s['by_rule'] ? ($this->transcripts->active($ref)?->started_by_user_id ?? null) : null;
        $on = (bool) $s['on'];
        $canOn = ! $on && $s['can_turn'] && $ref['open'];
        $canOff = $on && $s['can_turn_off'];

        return self::row(self::TRANSCRIPT, [
            'on' => $on, 'mine' => $starter !== null && (string) $starter === (string) $user?->getKey(),
            'by' => $starter === null ? null : (CandidacyPanel::displayNames([(string) $starter])[(string) $starter] ?? null),
            // A transcript with no person behind it began by the record rule of the body.
            'by_rule' => $on && $starter === null,
            'can_on' => $canOn, 'can_off' => $canOff,
            'needs' => $canOff && $s['off_needs_reason'] ? 'reason' : null,
            'why' => match (true) {
                $canOn || $canOff => null,
                (bool) $ref['encrypted'] => __('An encrypted room never has a transcript.'),
                ! $ref['open'] => __('This meeting is closed.'),
                $on && ! $ref['private'] => __('The transcript of a public body is part of its record. The presiding person stops it only when the body gave that power by its own decision.'),
                default => __('Only the presiding person or the owner of this room changes this.'),
            },
        ]);
    }

    /** @return array<string, mixed>|null */
    private function speakersOf(?User $user, array $ref): ?array
    {
        if (! $this->speakers->built()) {
            return null;
        }
        $s = $this->speakers->state($user, $ref);
        if (! $s['on'] && ! $this->transcripts->mayTurn($user, $ref)) {
            // It is off, and this person may not turn it on: there is nothing to say.
            return null;
        }
        $voice = $user === null ? null : app(VoicePrints::class)->status((string) $user->getKey());

        return self::row(self::SPEAKERS, [
            'on' => $s['on'], 'mine' => $s['by'] !== null && $s['by'] === (string) $user?->getKey(),
            'by' => $s['by'] === null ? null : (CandidacyPanel::displayNames([$s['by']])[$s['by']] ?? null),
            'can_on' => $s['can_on'], 'can_off' => $s['can_off'], 'why' => $s['can_on'] || $s['can_off'] ? null : $s['why'], 'waits' => $s['waits'],
            'voice' => $voice === null ? null : (! $voice['enrolled'] ? 'none' : ($voice['meetings'] ? 'on' : 'off')),
        ]);
    }

    /** @return array<string, mixed>|null */
    private function recording(?User $user, array $ref): ?array
    {
        if (! $this->recordings->ready()) {
            return null;
        }
        $r = $this->recordings->active($ref);
        $may = $this->recordings->mayTurn($user, $ref);
        $mine = $r !== null && $user !== null && (string) $r->started_by_user_id === (string) $user->getKey();
        $closed = $r === null ? $this->recordings->closed($ref) : null;
        $canOn = $r === null && $may && $closed === null;
        $canOff = $r !== null && ($mine || $may);
        $by = (string) ($r->started_by_user_id ?? '');
        $private = $r === null ? (bool) $ref['private'] : (bool) $r->is_private;

        return self::row(self::RECORDING, [
            'on' => $r !== null, 'mine' => $mine, 'by' => $by === '' ? null : (CandidacyPanel::displayNames([$by])[$by] ?? null),
            'can_on' => $canOn, 'can_off' => $canOff, 'needs' => $canOn ? 'publish' : null,
            'why' => $canOn || $canOff ? null : ($r === null && $closed !== null ? $closed : __('Only the presiding person or the owner of this room changes this.')),
            'id' => $mine ? (string) $r->id : null, 'audience' => $private ? 'members' : 'public',
            'auto' => $r === null ? ! $private : $r->publish === MeetingRecordings::AUTO, 'waits' => $r !== null && $this->recordings->waits($r),
            'hours' => $canOn ? app(RecordingSizing::class)->hours(app(RecordingFiles::class)->root()) : null,
            'past' => $this->recordings->hasPast($user, $ref) ? '/recordings?'.http_build_query(['kind' => $ref['kind'], 'id' => $ref['id']]) : null,
        ]);
    }

    /** The sign for a person of this box in a room of another box, while its recording runs there. @return array<string, mixed>|null */
    private function recordingAway(?User $user, array $place): ?array
    {
        $far = $user === null || $place['room'] === '' ? null : $this->cohosts->awayView($user, $place['room']);

        return ($far['recorded'] ?? false) === true ? self::row(self::RECORDING, ['on' => true, 'why' => __('The box of this room makes the recording.')]) : null;
    }

    /** Is this room of this box recorded now? For the other box of a person in the call (Cohosts). */
    public function recorded(string $room): bool
    {
        $ref = $this->place($room)['ref'];

        return $ref !== null && $this->recordings->active($ref) !== null;
    }

    /** @return array<string, mixed> */
    private function captionsOf(?User $user, array $ref): array
    {
        $s = $this->captions->state($user, $ref);

        return self::row(self::CAPTIONS, [
            // While a transcript is kept its own sign says that the words are written. This sign is for words that are not kept.
            'on' => $s['wanted'] && ! $s['kept'], 'mine' => (bool) $s['on'],
            'can_on' => (bool) $s['available'] && ! $s['on'], 'can_off' => (bool) $s['on'],
            'why' => $s['available'] ? null : ($ref['encrypted'] ? __('An encrypted room has no captions. The box cannot hear it.') : __('This needs an account.')),
        ]);
    }

    /** @return array<string, mixed> */
    private function broadcast(?User $user, array $place): array
    {
        [$live, $away] = $this->live($user, $place);
        $uid = (string) $user?->getKey();
        $mine = array_filter($live, fn (array $b) => $b['mine']);
        // This person's own broadcast ends first. With none, the press ends the ones this person may end as the host.
        $others = $mine !== [] ? 0 : count(array_filter($live, fn (array $b) => $b['can_end']));
        $names = array_values(array_unique(array_filter(array_map(fn (array $b) => (string) $b['by'], $live))));
        $why = match (true) {
            $user === null => __('This needs an account.'),
            ! Broadcasts::ready() => __('Broadcasting is not set up on this box.'),
            $this->broadcasts->refused($uid, $place['room']) || $away === 'refused' => __(Broadcasts::REFUSED),
            $away !== null && $away !== 'allowed' => __('Ask the host of this room first. The room is on another box.'),
            $away === null && ! $this->broadcasts->mayRead($user, $place['room'], $place['jurisdiction_id']) => __('This room does not go out as a broadcast.'),
            default => null,
        };
        $canOn = $live === [] && $why === null;
        $canOff = $mine !== [] || $others > 0;

        return self::row(self::BROADCAST, [
            'on' => $live !== [], 'mine' => $mine !== [], 'by' => $names === [] || $user === null ? null : ReaderLanguage::list(array_slice($names, 0, 5)),
            'can_on' => $canOn, 'can_off' => $canOff, 'needs' => $canOn ? 'places' : null, 'others' => $others,
            'why' => $canOn || $canOff ? null : ($live !== [] ? __('Only the person who broadcasts and the host of the room end this.') : $why),
        ]);
    }

    /** @return array<string, mixed>|null */
    private function streamsOf(?User $user, array $ref): ?array
    {
        if (! $this->streams->built()) {
            return null;
        }
        $all = $this->streams->listing($user, $ref);
        $closed = $this->streams->closed($ref);
        if ($all === [] && $closed !== null && ! (StreamsIn::ready() ? $this->streams->isHost($user, $ref) : $user?->is_operator)) {
            // No stream is there and none can come: the host reads why, or the operator when the program does not run.
            return null;
        }
        $in = array_values(array_filter($all, fn (array $s) => $s['state'] === 'in'));
        $canOn = $closed === null && $this->streams->mayOffer($user, $ref);
        $canOff = in_array(true, array_column($all, 'can_end'), true);

        return self::row(self::STREAMS, [
            'on' => $in !== [], 'mine' => in_array(true, array_column($in, 'mine'), true),
            'by' => $in === [] ? null : ReaderLanguage::list(array_slice(array_column($in, 'name'), 0, 5)),
            'can_on' => $canOn, 'can_off' => $canOff, 'needs' => $canOn ? 'address' : null,
            'why' => $canOn || $canOff ? null : ($closed ?? __('This needs an account.')),
            'streams' => $all, 'waiting' => count(array_filter($all, fn (array $s) => $s['state'] === 'waiting' && $s['can_admit'])),
        ]);
    }

    /**
     * The broadcasts of the room that run now, of this box and of others, and the state of this
     * person's request when another box holds the room (null for a room of this box).
     *
     * @return array{0: list<array{id: string, away: bool, mine: bool, by: string, can_end: bool}>, 1: ?string}
     */
    private function live(?User $user, array $place): array
    {
        $room = $place['room'];
        if ($room === '') {
            return [[], null];
        }
        $this->broadcasts->sweep();
        $out = [];
        foreach (DB::table('room_broadcasts')->where('room', $room)->where('status', '!=', 'ended')->orderBy('started_at')->limit(50)->get() as $b) {
            $view = $this->broadcasts->view($b, $user === null ? null : (string) $user->getKey());
            $out[] = ['id' => (string) $b->id, 'away' => false, 'mine' => $view['mine'], 'by' => $view['by'], 'can_end' => $user !== null && $this->broadcasts->mayEnd($user, $b) !== null];
        }
        $far = $user !== null && $place['ref'] === null ? $this->cohosts->awayView($user, $room) : null;
        foreach ($far['live'] ?? $this->cohosts->liveIn($room, $user) as $b) {
            $out[] = ['id' => (string) $b['id'], 'away' => true, 'mine' => false, 'by' => (string) $b['by'], 'can_end' => (bool) $b['can_end']];
        }

        return [$out, $far['state'] ?? null];
    }

    // =========================================================================
    // On and off
    // =========================================================================

    /**
     * Turns one part on or off for this person. The owner of the part checks its rules.
     * A part that is already in that state is left as it is.
     */
    public function turn(User $by, array $place, string $key, bool $on, ?string $reason = null): void
    {
        if (! $this->mayRead($by, $place)) {
            throw new RuntimeException(__('You are not in this room.'));
        }
        $ref = $place['ref'];
        if ($key === self::BROADCAST) {
            $on ? throw new RuntimeException(__('Choose first where the broadcast goes. The call window asks you.')) : $this->endBroadcasts($by, $place);

            return;
        }
        if ($ref === null) {
            throw new RuntimeException(__('This room has no such part.'));
        }
        if ($key === self::RECORDING) {
            if ($on) {
                throw new RuntimeException(__('The recording starts in the call window. The picture comes from your browser.'));
            }
            $r = $this->recordings->active($ref);
            if ($r !== null) {
                $this->recordings->stop($by, $r);
            }

            return;
        }
        if ($key === self::STREAMS) {
            $on ? throw new RuntimeException(__('Make a send address for the stream in the call window.')) : $this->streams->endAll($by, $ref);

            return;
        }
        if ($key === self::SPEAKERS) {
            $this->speakers->turn($by, $ref, $on);
        } elseif ($key === self::CAPTIONS) {
            $on ? $this->captions->want($by, $ref) : $this->captions->stop($by, $ref);
        } elseif ($key === self::TRANSCRIPT) {
            if (! $on) {
                $this->transcripts->turnOff($by, $ref, $reason);
            } elseif ($this->transcripts->active($ref) === null || ! $this->transcripts->mayTurn($by, $ref)) {
                // With one on already, turnOn would change its language and its means. This door never does.
                $this->transcripts->turnOn($by, $ref);
            }
        } else {
            throw new RuntimeException(__('This room has no such part.'));
        }
    }

    private function endBroadcasts(User $by, array $place): void
    {
        [$live] = $this->live($by, $place);
        $ended = 0;
        $own = in_array(true, array_column($live, 'mine'), true);
        foreach ($live as $b) {
            if (! $b['can_end'] || ($own && ! $b['mine'])) {
                continue;
            }
            $row = $b['away'] ? null : DB::table('room_broadcasts')->find($b['id']);
            $ended += (int) ($b['away'] ? $this->cohosts->end($by, $b['id']) : ($row !== null && $this->broadcasts->stop($by, $row)));
        }
        if ($live !== [] && $ended === 0) {
            throw new RuntimeException(__('Only the person who broadcasts and the host of the room end this.'));
        }
    }
}
