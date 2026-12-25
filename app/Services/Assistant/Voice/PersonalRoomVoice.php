<?php

namespace App\Services\Assistant\Voice;

use App\Models\MatrixRoom;
use App\Models\User;
use App\Services\Assistant\VoiceCommands;
use App\Services\Broadcast\Broadcasts;
use App\Services\Broadcast\Cohosts;
use App\Services\Broadcast\StreamTargets;
use App\Services\Flows\Spoken\SpokenWords;
use App\Services\Social\PersonalRooms;
use App\Support\ReaderLanguage;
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
 *     let them broadcast again    the host lets those people start again, and allows the people of other boxes who ask
 *     refuse the requests         the host refuses the people of other boxes who ask to broadcast the room
 *     ask the host to let me broadcast   opens the page that asks for a room another box holds (/broadcasts/rooms).
 *                              In a room of this box there is nobody to ask. The page of a room on another box takes
 *                              the call and broadcast words above too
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

    /** The word list that opens the personal room, from any page (CommandWords, key spoken_words_live_open of c_spoken). */
    public const OPEN = 'live_open';

    /**
     * The act of the page, the word list that names it (CommandWords, key spoken_words_<list> of
     * c_spoken) and the key of the words said back (c_flow). No word is written here.
     */
    public const ACTS = [
        'camera_on' => ['live_camera_on', 'spoken_live_camera_on'],
        'camera_off' => ['live_camera_off', 'spoken_live_camera_off'],
        'mute' => ['live_mute', 'spoken_room_mute'],
        'unmute' => ['live_unmute', 'spoken_room_unmute'],
        'start' => ['live_start', 'spoken_room_join'],
        'leave' => ['live_leave', 'spoken_room_leave'],
        'go_live' => ['live_go_live', 'spoken_live_go'],
        'stop_live' => ['live_stop_live', 'spoken_live_stop'],
        'refuse_live' => ['live_refuse_live', 'spoken_live_refuse'],
        'allow_live' => ['live_allow_live', 'spoken_live_allow'],
        'ask_live' => ['live_ask_live', 'spoken_live_ask_host'],
        'refuse_ask' => ['live_refuse_ask', 'spoken_live_refuse_ask'],
        'invite' => ['live_invite', 'spoken_live_invite'],
        'captions_on' => ['room_captions_on', 'spoken_room_captions_on'],
        'captions_off' => ['room_captions_off', 'spoken_room_captions_off'],
        'admit' => ['live_admit', 'spoken_live_admit'],
    ];

    /**
     * The acts that answer with the way to the room when no private room is in front. Every other act
     * goes on there: "turn the camera off" and "mute the microphone" stay the commands of the room devices.
     */
    private const ANSWER_ANYWHERE = ['go_live'];

    /** The page where a person asks for a room on another box, and the page of one such room (W-0545). */
    public const AWAY_PAGE = '/broadcasts/rooms';

    private const AWAY_PATH = '#^/broadcasts/rooms/([0-9a-fA-F-]{36})/?$#';

    /** The acts that a room on another box has no part for on this box. */
    private const HERE_ONLY = ['invite', 'admit', 'captions_on', 'captions_off', 'refuse_live', 'allow_live', 'refuse_ask'];

    /** The seconds the question of "go live" waits for its answer. */
    private const ASK_SECONDS = 60;

    /** This box in the list of places of a broadcast. Every other place is the key of a stream account. */
    public const BOX = 'box';

    /*
     * The other word lists of an answer (CommandWords): live_box is the words for this box; live_fill
     * is the words around the names of an answer (any other word means the sentence is about something
     * else); live_all is "all of them"; live_except is "except" and "not"; live_go_on is "go live on {name}".
     */

    public function __construct(
        private readonly SpokenWords $words,
        private readonly PersonalRooms $rooms,
        private readonly StreamTargets $targets,
    ) {}

    /** The words as VoiceCommands reads them: lower case, no marks, no "please". */
    public static function plain(string $words): string
    {
        return CommandWords::current()->heard($words, 'command_lead', 'room_tail');
    }

    /** True when the words ask for the personal room. */
    public static function opens(string $words): bool
    {
        return CommandWords::current()->is(self::OPEN, self::plain($words));
    }

    /** The act the words name, or null. */
    public static function phrase(string $words): ?string
    {
        $t = self::plain($words);
        $lists = CommandWords::current();
        foreach (self::ACTS as $act => [$list]) {
            if ($lists->is($list, $t)) {
                return $act;
            }
        }

        return null;
    }

    /** True when the address is the page of a private room, or of a room on another box. */
    public static function inRoom(?string $path): bool
    {
        return is_string($path) && (preg_match(self::PATH, (string) strtok($path, '?')) === 1 || self::away($path) !== null);
    }

    /** The id of the request behind the page of a room on another box, or null. */
    private static function away(string $path): ?string
    {
        return preg_match(self::AWAY_PATH, (string) strtok($path, '?'), $m) === 1 ? $m[1] : null;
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
        $named = $act === null && ($place = CommandWords::current()->name('live_go_on', self::plain($words))) !== null
            ? self::choice($place, $this->targets->accounts($uid)) : null;
        if ($named !== null) {
            $act = 'go_live';
        }
        if ($act === null) {
            return null;
        }
        $ui = Cache::get('jarvis:ui:'.$uid);
        $path = is_array($ui) ? (string) ($ui['path'] ?? '') : '';
        // "Ask the host": with a room of this box in front there is nobody to ask. Else the page with the address field opens.
        if ($act === 'ask_live' && self::away($path) === null) {
            if (self::inRoom($path)) {
                return $this->say($uid, 'spoken_live_no_ask');
            }
            VoiceCommands::sendToScreen($uid, 'nav', self::AWAY_PAGE);

            return $this->say($uid, 'spoken_live_ask_where');
        }
        if (self::away($path) !== null && in_array($act, self::HERE_ONLY, true)) {
            return null;
        }
        if (! is_array($ui) || ! self::inRoom($path)) {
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
        $lists = CommandWords::current();
        $names = array_fill_keys($lists->words('live_box'), [self::BOX]);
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
            $left = (string) preg_replace('/'.CommandWords::BEFORE.\App\Services\Flows\Spoken\SpokenScript::loose(preg_quote((string) $name, '/')).CommandWords::AFTER.'/u', ' ', $left, -1, $n);
            if ($n > 0) {
                array_push($found, ...$keys);
            }
        }
        $all = [self::BOX, ...array_map(fn ($a) => (string) $a['key'], $accounts)];
        $rest = trim((string) preg_replace('/'.CommandWords::BEFORE.$lists->part('live_fill').CommandWords::AFTER.'/u', ' ', $left));
        if ($rest !== '') {
            return null;
        }
        if ($found === []) {
            return $lists->is('live_all', trim($words)) ? $all : null;
        }
        $without = $lists->holds('live_except', $left);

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

        return $this->say($uid, $key.(in_array(self::BOX, $places, true) ? '_to' : '_only'), ['places' => ReaderLanguage::list($names)]);
    }

    /** True when the host of the room in front ended this person's broadcast and has not allowed a new one. */
    private function refused(string $uid, string $path): bool
    {
        if (($asked = self::away($path)) !== null) {
            return Cohosts::ready() && DB::table('room_cohosts')->where('id', $asked)->where('user_id', $uid)->value('status') === 'refused';
        }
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
