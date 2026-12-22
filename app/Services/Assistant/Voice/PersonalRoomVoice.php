<?php

namespace App\Services\Assistant\Voice;

use App\Models\User;
use App\Services\Assistant\VoiceCommands;
use App\Services\Broadcast\Broadcasts;
use App\Services\Broadcast\StreamTargets;
use App\Services\Flows\Spoken\SpokenWords;
use App\Services\Social\PersonalRooms;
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
 *     go live                  the room is broadcast to this box and to every stream account the
 *                              person connected; "stop the broadcast" ends it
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
 * Nothing is stored. The words are not kept.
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
        $act = self::phrase($words);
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
            // The names of the services only. An address or a key is never read here.
            $names = array_values(array_unique(array_map(fn ($a) => (string) $a['service'], $this->targets->accounts($uid))));
            VoiceCommands::sendToScreen($uid, self::ROOM_ACT, $act);

            return $names === []
                ? $this->say($uid, 'spoken_live_go')
                : $this->say($uid, 'spoken_live_go_to', ['places' => implode(', ', $names)]);
        }
        VoiceCommands::sendToScreen($uid, self::ROOM_ACT, $act);

        return $this->say($uid, self::ACTS[$act][1]);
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
