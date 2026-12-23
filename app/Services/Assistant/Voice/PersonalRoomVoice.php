<?php

namespace App\Services\Assistant\Voice;

use App\Models\MatrixRoom;
use App\Models\User;
use App\Services\Assistant\VoiceCommands;
use App\Services\Broadcast\Broadcasts;
use App\Services\Broadcast\StreamTargets;
use App\Services\Flows\Spoken\SpokenWords;
use App\Services\Social\PersonalRooms;
use App\Support\ShortLinks;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-0545: a person's own room by voice, on the room voice loop.
 *
 * WHAT A PERSON SAYS
 *   from any page:
 *     start my personal room   the display opens the person's personal room, joins the call and
 *                              turns the camera and the microphone of the box on
 *   with a private room in front (the page /civic/rooms/{room}):
 *     turn on my camera, turn off my camera, mute me, unmute me
 *     go live                  the assistant names this box and the stream accounts the person
 *                              connected, and asks. Nothing starts before the answer: "yes" takes
 *                              all of them, "only YouTube" or "YouTube and this box" the named ones,
 *                              "all but Facebook" the others, "no" none (operator ruling
 *                              2026-12-20, rubric go-live-by-voice-confirm). "Go live on YouTube"
 *                              asks for the named ones. "Stop the broadcast" ends it
 *     stop the other broadcasts   the host ends the broadcasts of other people in the room
 *     let them broadcast again    the host lets those people start again
 *     invite a guest           a guest link with its QR code shows on the display
 *     let them in              the guests that wait are admitted
 *     end the call
 *     turn on captions, turn off captions   (work row W-0935: the caption button of the room page)
 *
 * THE PAGE DOES THE ACT. The words name one act. The display follows it (VoiceCommands::sendToScreen)
 * and the room page does it with its own controls and its own requests (resources/js/lib/liveRoomActs.js),
 * so an act by voice is the same act as the press of the button, with the same checks on the server.
 *
 * A live civic room keeps its own words (RoomVoice, asked first). Words said with no private room in
 * front go on, except "go live", which answers how to open the room.
 * Nothing is stored. The words are not kept. The open question is held in the cache for ASK_SECONDS.
 */
class PersonalRoomVoice
{
    /** The act of the display that opens the personal room. Its argument is the address of the room. */
    public const OPEN_ACT = 'personal_room';

    /** The act of the display for the room page in front. Its argument is one key of ACTS. */
    public const ROOM_ACT = 'live_room';

    /** The page of a private room. "new" and "mine" are other pages. */
    public const PATH = '#^/civic/rooms/(?!new/?$|mine/?$)[A-Za-z0-9-]{8,36}/?$#';

    /** The words that open the personal room, from any page. */
    public const OPEN = '/^(start|start up|open|open up|launch|bring up|show|show me|go to|take me to) my (own |personal |private )?room( call)?$/';

    /** The act of the page, the words that name it and the key of the words said back (c_flow). */
    public const ACTS = [
        'camera_on' => ['/^(turn on|start|enable|activate|switch on) (my|the) (camera|video|webcam)$|^(turn|switch) (my|the) (camera|video|webcam) on$|^(camera|video) on$/', 'spoken_live_camera_on'],
        'camera_off' => ['/^(turn off|stop|disable|switch off|hide) (my|the) (camera|video|webcam)$|^(turn|switch) (my|the) (camera|video|webcam) off$|^(camera|video) off$/', 'spoken_live_camera_off'],
        'mute' => ['/^(mute me|mute|mute my microphone|mute my mic|turn off my microphone|microphone off)$/', 'spoken_room_mute'],
        'unmute' => ['/^(unmute me|unmute|unmute my microphone|unmute my mic|turn on my microphone|microphone on)$/', 'spoken_room_unmute'],
        'start' => ['/^(join|start) (the|this) (call|room)$/', 'spoken_room_join'],
        'leave' => ['/^(leave|hang up|end) (the|this) (call|room)$|^hang up$/', 'spoken_room_leave'],
        'go_live' => ['/^(go live|go live now|start (the )?(broadcast|stream|live stream)|start (broadcasting|streaming)|broadcast (this|the|my) room|take (us|me|the room) live)$/', 'spoken_live_go'],
        'stop_live' => ['/^((stop|end) (the )?(broadcast|stream|live stream)|stop (broadcasting|streaming)|go off( the)? air|go offline)$/', 'spoken_live_stop'],
        'refuse_live' => ['/^(stop|end) (all )?(the )?(other|others|other persons|other peoples) (broadcast|broadcasts|stream|streams)$/', 'spoken_live_refuse'],
        'allow_live' => ['/^(allow|let) (them|everyone|everybody|people|him|her) (to )?(broadcast|stream)( (the|this|my) room)?( again)?$/', 'spoken_live_allow'],
        'invite' => ['/^(invite (a |some )?(guest|guests|someone|somebody|people)|(make|show|create) (a |an |the |me a |me an )?(guest|invite|invitation) link)$/', 'spoken_live_invite'],
        'captions_on' => ['/^((turn on|show|start|enable|switch on) (the |live )?(captions|subtitles)|(turn|switch) (the |live )?(captions|subtitles) on|(captions|subtitles) on)$/', 'spoken_room_captions_on'],
        'captions_off' => ['/^((turn off|hide|stop|disable|switch off) (the |live )?(captions|subtitles)|(turn|switch) (the |live )?(captions|subtitles) off|(captions|subtitles) off)$/', 'spoken_room_captions_off'],
        'admit' => ['/^((admit|let in) (the |my )?(guest|guests|them|everyone)|let (them|him|her|the guest|the guests|everyone) in)$/', 'spoken_live_admit'],
    ];

    /**
     * The acts that answer with the way to the room when no private room is in front. Every other act
     * goes on there: "turn the camera off" and "mute the microphone" stay the commands of the room devices.
     */
    private const ANSWER_ANYWHERE = ['go_live'];

    /** The seconds the question of "go live" waits for its answer. */
    private const ASK_SECONDS = 60;

    /** This box in the list of places of a broadcast. Every other place is the key of a stream account. */
    public const BOX = 'box';

    /** The words for this box. */
    private const BOX_WORDS = ['this box', 'the box', 'my box', 'this computer', 'this node', 'box'];

    /** The words around the names of an answer. Any other word means the sentence is about something else. */
    private const FILL = '/\b(yes|okay|ok|go|live|only|just|and|or|on|to|with|the|my|account|accounts|channel|page|please|but|not|all|everything|every|except|without|of|them|one)\b/';

    public function __construct(
        private readonly SpokenWords $words,
        private readonly PersonalRooms $rooms,
        private readonly StreamTargets $targets,
    ) {}

    /** The words as VoiceCommands reads them: lower case, no marks, no "please". */
    public static function plain(string $words): string
    {
        $t = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', strtolower(str_replace("'", '', $words)))));

        return trim((string) preg_replace('/^(please|can you|could you|would you) /', '', (string) preg_replace('/ (please|for me|now)$/', '', $t)));
    }

    /** True when the words ask for the personal room. */
    public static function opens(string $words): bool
    {
        return preg_match(self::OPEN, self::plain($words)) === 1;
    }

    /** The act the words name, or null. */
    public static function phrase(string $words): ?string
    {
        $t = self::plain($words);
        foreach (self::ACTS as $act => [$pattern]) {
            if (preg_match($pattern, $t) === 1) {
                return $act;
            }
        }

        return null;
    }

    /** True when the address is the page of a private room. */
    public static function inRoom(?string $path): bool
    {
        return is_string($path) && preg_match(self::PATH, (string) strtok($path, '?')) === 1;
    }

    /**
     * The room voice loop. Returns the words to say back, or null when the words are not for a
     * private room. The act goes to the display of the person.
     */
    public function spoken(string $uid, string $words): ?string
    {
        if (self::opens($words)) {
            return $this->open($uid);
        }
        if (($answered = $this->answer($uid, $words)) !== null) {
            return $answered;
        }
        $act = self::phrase($words);
        // "Go live on YouTube": the same question, for the named places. A name the person did not connect is no act.
        $named = $act === null && preg_match('/^go live (?:on|to|with) (.+)$/', self::plain($words), $m) === 1
            ? self::choice($m[1], $this->targets->accounts($uid)) : null;
        if ($named !== null) {
            $act = 'go_live';
        }
        if ($act === null) {
            return null;
        }
        $ui = Cache::get('jarvis:ui:'.$uid);
        if (! is_array($ui) || ! self::inRoom((string) ($ui['path'] ?? ''))) {
            return in_array($act, self::ANSWER_ANYWHERE, true) ? $this->say($uid, 'spoken_live_no_room') : null;
        }
        if ($act === 'go_live') {
            if (! Broadcasts::ready()) {
                return $this->say($uid, 'spoken_live_not_set_up');
            }
            if ($this->refused($uid, (string) $ui['path'])) {
                return $this->say($uid, 'spoken_live_refused');
            }
            $places = $named ?? [self::BOX, ...array_column($this->targets->accounts($uid), 'key')];
            Cache::put(self::askKey($uid), ['places' => $places, 'path' => (string) strtok((string) $ui['path'], '?')], self::ASK_SECONDS);

            return $this->sayPlaces($uid, 'spoken_live_ask', $places);
        }
        VoiceCommands::sendToScreen($uid, self::ROOM_ACT, $act);

        return $this->say($uid, self::ACTS[$act][1]);
    }

    /**
     * The answer to the question of "go live". Null when no question is open or the words are no
     * answer: they go on, and the question stays open for its time. The voice turn asks this before
     * the approvals, so a yes to this question approves no other request.
     */
    public function answer(string $uid, string $words): ?string
    {
        $ask = Cache::get(self::askKey($uid));
        if (! is_array($ask)) {
            return null;
        }
        $yes = ApprovalWindow::yesNo($words);
        $places = $yes === true ? (array) $ask['places'] : ($yes === false ? [] : self::choice(self::plain($words), $this->targets->accounts($uid)));
        if ($places === null) {
            return null;
        }
        if ($yes !== false && OwnSpeech::echoes($uid, $words)) {
            return ''; // The box heard its own question. Nothing starts and the question stays open.
        }
        Cache::forget(self::askKey($uid));
        if ($places === []) {
            return $this->say($uid, 'spoken_live_not_going');
        }
        $ui = Cache::get('jarvis:ui:'.$uid);
        if (! is_array($ui) || (string) strtok((string) ($ui['path'] ?? ''), '?') !== $ask['path']) {
            return $this->say($uid, 'spoken_live_no_room');
        }
        if ($this->refused($uid, (string) $ui['path'])) {
            return $this->say($uid, 'spoken_live_refused');
        }
        VoiceCommands::sendToScreen($uid, self::ROOM_ACT, 'go_live:'.implode(',', $places));

        return $this->sayPlaces($uid, 'spoken_live_go', $places);
    }

    /**
     * The places the words name: BOX and the keys of stream accounts. "All but Facebook" and "not
     * Facebook" give the others. Null when the words name no place, or hold any other word.
     *
     * @param  list<array{key: string, name: string, service: string}>  $accounts
     * @return list<string>|null
     */
    public static function choice(string $words, array $accounts): ?array
    {
        $names = array_fill_keys(self::BOX_WORDS, [self::BOX]);
        foreach ($accounts as $a) {
            $service = self::plain((string) preg_replace('/\(.*?\)/', '', (string) $a['service']));
            foreach (array_unique([self::plain((string) $a['name']), self::plain((string) $a['service']), $service, (string) strtok($service, ' ')]) as $name) {
                if ($name !== '') {
                    $names[$name][] = (string) $a['key'];
                }
            }
        }
        // The longest name first, so "YouTube Live" is not read as "YouTube" and a word that is left.
        uksort($names, fn ($a, $b) => strlen((string) $b) <=> strlen((string) $a));
        $left = $words;
        $found = [];
        foreach ($names as $name => $keys) {
            $left = (string) preg_replace('/\b'.preg_quote((string) $name, '/').'\b/', ' ', $left, -1, $n);
            if ($n > 0) {
                array_push($found, ...$keys);
            }
        }
        $all = [self::BOX, ...array_map(fn ($a) => (string) $a['key'], $accounts)];
        $rest = trim((string) preg_replace(self::FILL, ' ', $left));
        if ($rest !== '') {
            return null;
        }
        if ($found === []) {
            return preg_match('/^(yes )?(all|everything|all of them|every one|go live on (all of them|everything))$/', trim($words)) === 1 ? $all : null;
        }
        $without = preg_match('/\b(except|without|not|but)\b/', $left) === 1;

        return array_values(array_filter($all, fn (string $k) => in_array($k, $found, true) !== $without));
    }

    /** One sentence with the places: this box alone, this box and accounts (_to), or accounts alone (_only). */
    private function sayPlaces(string $uid, string $key, array $places): string
    {
        // The names only. An address or a key is never read here. Two accounts of one service are told apart by their own names.
        $accounts = array_filter($this->targets->accounts($uid), fn ($a) => in_array($a['key'], $places, true));
        $services = array_count_values(array_column($accounts, 'service'));
        $names = array_map(fn ($a) => (string) ($services[$a['service']] > 1 ? $a['name'] : $a['service']), $accounts);
        if ($names === []) {
            return $this->say($uid, $key);
        }

        return $this->say($uid, $key.(in_array(self::BOX, $places, true) ? '_to' : '_only'), ['places' => implode(', ', $names)]);
    }

    /** True when the host of the room in front ended this person's broadcast and has not allowed a new one. */
    private function refused(string $uid, string $path): bool
    {
        $name = basename((string) strtok($path, '?'));
        $space = ShortLinks::isUuid($name) ? $name : ShortLinks::idFor('room', $name);
        $room = $space !== null
            ? DB::table('matrix_rooms')->where('entity_type', MatrixRoom::ENTITY_SOCIAL_SPACE)->where('entity_id', $space)->whereNull('deleted_at')->value('matrix_room_id')
            : null;

        return $room !== null && app(Broadcasts::class)->refused($uid, (string) $room);
    }

    private static function askKey(string $uid): string
    {
        return 'vlp:go-live:'.$uid;
    }

    /** Opens the person's personal room on the display. The room is made on the first call. */
    private function open(string $uid): string
    {
        $person = User::query()->find($uid);
        $room = $person ? rescue(fn () => $this->rooms->open($person), null, true) : null;
        if ($room === null) {
            return $this->say($uid, 'spoken_live_room_failed');
        }
        VoiceCommands::sendToScreen($uid, self::OPEN_ACT, $room->shortPath());

        return $this->say($uid, 'spoken_live_open');
    }

    private function say(string $uid, string $key, array $args = []): string
    {
        $locale = rescue(fn () => DB::table('users')->where('id', $uid)->value('locale'), null, false);
        $locale = is_string($locale) && preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $locale) ? $locale : 'en';

        return $this->words->t(['catalogue' => SpokenWords::SHARED], $key, $args, $locale);
    }
}
