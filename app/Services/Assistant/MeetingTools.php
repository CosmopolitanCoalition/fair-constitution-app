<?php

namespace App\Services\Assistant;

use App\Models\User;
use App\Services\Assistant\Voice\CallWindowVoice;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Display\VoicePrints;
use App\Services\Rooms\MeetingState;
use App\Services\Rooms\StreamsIn;
use App\Support\ReaderLanguage;
use RuntimeException;

/**
 * Work row W-1119, lane 2: the running parts of the call this person is in, for the assistant and for
 * the spoken words of a call (Voice\CallWindowVoice).
 *
 *   mtg_state   says what is on, who turned it on and what the person may change. Reads only.
 *   mtg_turn    turns the transcript, the speaker names or the captions on or off, or ends a recording or a broadcast. Both start
 *               in the call window: the person makes the choice there, and the picture comes from
 *               the browser of the person.
 *               For the streams of other tools it lets in the one that waits, mutes, unmutes and takes out. The send
 *               address is made in the call window, because its key shows there one time.
 *
 *   mtg_voice   says whether meetings may use the voice print of the person, and takes that agreement back. The
 *               person GIVES it with a press on the own voice page: a room speaker hears everybody in the room.
 *
 * The rules are those of the control bar: MeetingState asks the owner of each part.
 */
class MeetingTools
{
    public const STATE = 'mtg_state';

    public const TURN = 'mtg_turn';

    public const VOICE = 'mtg_voice';

    public const TOOLS = [self::STATE, self::TURN, self::VOICE];

    public function __construct(private readonly MeetingState $meeting, private readonly StreamsIn $streams) {}

    /**
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    public function run(string $userId, string $toolId, array $args): array
    {
        if ($toolId === self::VOICE) {
            return $this->voice($userId, $args);
        }
        $user = User::query()->find($userId);
        $place = $user === null ? null : $this->meeting->current($userId);
        if ($place === null || ! $this->meeting->mayRead($user, $place)) {
            return ['text' => __('You are in no call of this box now. Join the call first.'), 'data' => []];
        }
        if ($toolId === self::STATE) {
            return ['text' => $this->sentence($user, $place), 'data' => $this->data($user, $place)];
        }
        $ofStreams = $this->streamWish($args);
        if ($ofStreams !== null) {
            return ['text' => $this->streamAct($user, $place, $ofStreams), 'data' => $this->data($user, $place)];
        }
        [$key, $on] = $this->wanted($args);
        if ($key === null || $on === null) {
            return ['text' => __('Say what goes on or off: the transcript, the speaker names, the recording, the captions, the broadcast or a stream.'), 'data' => $this->data($user, $place)];
        }
        $reason = is_string($args['reason'] ?? null) ? $args['reason'] : null;

        return ['text' => $this->turn($user, $place, $key, $on, $reason) ?? $this->sentence($user, $place), 'data' => $this->data($user, $place)];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    private function voice(string $userId, array $args): array
    {
        $prints = app(VoicePrints::class);
        $now = $prints->status($userId);
        $lists = CommandWords::current();
        $words = is_string($args['text'] ?? null) ? $lists->heard($args['text'], 'command_lead', 'room_tail') : '';
        $state = in_array($args['state'] ?? null, ['on', 'off'], true) ? $args['state'] : ($lists->is('mtg_voice_off', $words) ? 'off' : ($lists->is('mtg_voice_on', $words) ? 'on' : null));
        if ($state === 'off' && $now['meetings']) {
            $prints->setMeetings($userId, false);
            $now['meetings'] = false;
            $text = __('Meetings do not use your voice print any more.');
        } else {
            $text = match (true) {
                ! $now['enrolled'] => __('This box has no voice print of you, so no meeting uses one.'),
                $now['meetings'] => __('Meetings may use your voice print to write your name beside your words.'),
                $state === 'on' => __('Open the page Your voice in your settings and press the switch there. Only your own press lets meetings use your voice print.'),
                default => __('Meetings do not use your voice print.'),
            };
        }

        return ['text' => $text, 'data' => ['enrolled' => $now['enrolled'], 'meetings' => $now['meetings'], 'page' => '/settings/voice-print']];
    }

    /**
     * One spoken act of a call. The box turns what it can turn, and the sentence says the result.
     * Null when the box does not know the call yet or the plain answer of the act is right.
     */
    public function act(string $userId, string $act): ?string
    {
        $user = User::query()->find($userId);
        $place = $user === null ? null : $this->meeting->current($userId);
        if ($place === null || ! $this->meeting->mayRead($user, $place)) {
            return null;
        }
        if ($act === 'meeting_state') {
            return $this->sentence($user, $place);
        }
        $cut = (int) strrpos($act, '_');
        $key = substr($act, 0, $cut);
        if ($key === MeetingState::STREAMS) {
            return $this->streamAct($user, $place, substr($act, $cut + 1));
        }
        // The browser that sends the broadcast ends it itself, so its picture stops first and it shows no fault.
        // The same holds for a recording: its last seconds arrive before it ends.
        if (in_array($act, ['broadcast_off', 'recording_off'], true) && (MeetingState::item($this->meeting->view($user, $place), $key)['mine'] ?? false)) {
            return null;
        }

        return $this->turn($user, $place, $key, substr($act, $cut + 1) === 'on');
    }

    /**
     * on (let the one that waits in), off (take out), mute or unmute, when the call names the streams of other tools.
     *
     * @param  array<string, mixed>  $args
     */
    private function streamWish(array $args): ?string
    {
        $wish = in_array($args['state'] ?? null, ['on', 'off', 'mute', 'unmute'], true) ? $args['state'] : null;
        if (($args['item'] ?? null) === MeetingState::STREAMS && $wish !== null) {
            return $wish;
        }
        $act = isset($args['item']) && $args['item'] !== MeetingState::STREAMS ? null : CallWindowVoice::phrase(is_string($args['text'] ?? null) ? $args['text'] : '');

        return $act !== null && str_starts_with($act, 'streams_') ? substr($act, 8) : null;
    }

    /** One act on the streams of the room, and the sentence that says the result. */
    private function streamAct(User $user, array $place, string $wish): string
    {
        $ref = $place['ref'];
        if ($ref === null) {
            return __('This room has no host who lets a stream in.');
        }
        $all = $this->streams->listing($user, $ref);
        if ($wish === 'on') {
            $waiting = array_values(array_filter($all, fn (array $s) => $s['state'] === 'waiting' && $s['can_admit']));
            if (count($waiting) > 1) {
                return __('More than one stream waits. Choose in the call window which one comes in.');
            }
            if ($waiting === []) {
                return $this->streams->closed($ref) ?? __('Make a send address for the stream in the call window.');
            }
        }
        $picked = match ($wish) {
            'on' => $waiting,
            'off' => array_filter($all, fn (array $s) => $s['can_end'] && $s['state'] !== 'address'),
            default => array_filter($all, fn (array $s) => $s['can_mute'] && $s['muted'] === ($wish === 'unmute')),
        };
        if ($picked === []) {
            return __('No stream is there for that act.');
        }
        try {
            foreach ($picked as $s) {
                match ($wish) {
                    'on' => $this->streams->admit($user, $s['id']),
                    'off' => $this->streams->end($user, $s['id']),
                    default => $this->streams->mute($user, $s['id'], $wish === 'mute'),
                };
            }
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
        $names = ReaderLanguage::list(array_column($picked, 'name'));

        return match ($wish) {
            'on' => __(':name is let in. It shows in the call in a few seconds.', ['name' => $names]),
            'off' => __('Taken out of the call: :names. The send address works no more.', ['names' => $names]),
            'mute' => __('Muted: :names.', ['names' => $names]),
            default => __('The sound comes back in a few seconds: :names.', ['names' => $names]),
        };
    }

    /** Turns one part. Null when it is as the person wanted; else the sentence that says why it is not. */
    private function turn(User $user, array $place, string $key, bool $on, ?string $reason = null): ?string
    {
        $item = MeetingState::item($this->meeting->view($user, $place), $key);
        if ($item === null) {
            return __('This room has no such part.');
        }
        if (($key === MeetingState::CAPTIONS ? $item['mine'] : $item['on']) === $on) {
            return null;
        }
        if (! $item[$on ? 'can_on' : 'can_off']) {
            return $item['why'] ?? __('You may not change this in this room.');
        }
        if ($key === MeetingState::BROADCAST) {
            // A choice of places, the own broadcast of this browser and the end of the broadcast of another person belong to the call window.
            return $on ? __('Choose in the call window where the broadcast goes.')
                : ($item['mine'] ? $this->ended($user, $place) : __('Press the button in the call window to end the broadcast of the other person.'));
        }
        if ($key === MeetingState::RECORDING && $on) {
            return __('Press Start in the call window. Every person in the call is told.');
        }
        if (! $on && $item['needs'] === 'reason' && trim((string) $reason) === '') {
            return __('Write in the call window why the transcript stops. The reason goes into the record.');
        }
        try {
            $this->meeting->turn($user, $place, $key, $on, $reason);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        return null;
    }

    private function ended(User $user, array $place): ?string
    {
        try {
            $this->meeting->turn($user, $place, MeetingState::BROADCAST, false);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** What is on now, in one or more plain sentences. */
    private function sentence(User $user, array $place): string
    {
        $out = [];
        foreach ($this->meeting->view($user, $place)['items'] as $item) {
            if ($item['key'] === MeetingState::CAPTIONS && $item['mine']) {
                $out[] = __('Your captions are on.');
            } elseif ($item['on']) {
                $out[] = match ($item['key']) {
                    MeetingState::TRANSCRIPT => $item['by_rule'] ? __('The transcript is on. The record rule of this body keeps it.')
                        : ($item['by'] === null ? __('The transcript is on.') : __('The transcript is on. :name turned it on.', ['name' => $item['by']])),
                    MeetingState::SPEAKERS => $item['by'] === null ? __('The box tells the voices of a shared device apart.') : __('The box tells the voices of a shared device apart. :name turned it on.', ['name' => $item['by']]),
                    MeetingState::RECORDING => $item['by'] === null ? __('This call is recorded.') : __('This call is recorded. :name records it.', ['name' => $item['by']]),
                    MeetingState::STREAMS => __('A stream of another tool is in this call: :name.', ['name' => (string) $item['by']]),
                    MeetingState::CAPTIONS => __('A person in this call reads captions. The words are not kept.'),
                    default => $item['by'] === null ? __('This call goes out as a broadcast.') : __('This call goes out as a broadcast. :name sends it.', ['name' => $item['by']]),
                };
            }
            if (($item['waiting'] ?? 0) > 0) {
                $out[] = __('A stream waits for you to let it in.');
            }
        }

        return $out === [] ? __('No transcript, no recording, no captions, no broadcast and no stream run in this call.') : implode(' ', $out);
    }

    /** @return array{items: list<array<string, mixed>>} */
    private function data(User $user, array $place): array
    {
        return ['items' => $this->meeting->view($user, $place)['items']];
    }

    /**
     * The part and the state the call names, from the values of the model or from the words of the person.
     *
     * @param  array<string, mixed>  $args
     * @return array{0: ?string, 1: ?bool}
     */
    private function wanted(array $args): array
    {
        $key = in_array($args['item'] ?? null, MeetingState::KEYS, true) ? $args['item'] : null;
        $on = match ($args['state'] ?? null) {
            'on' => true, 'off' => false, default => null
        };
        $act = $key === null || $on === null ? CallWindowVoice::phrase(is_string($args['text'] ?? null) ? $args['text'] : '') : null;
        if ($act !== null && $act !== 'meeting_state' && in_array($act, CallWindowVoice::MEETING, true)) {
            $cut = (int) strrpos($act, '_');

            return [$key ?? substr($act, 0, $cut), $on ?? substr($act, $cut + 1) === 'on'];
        }

        return [$key, $on];
    }
}
