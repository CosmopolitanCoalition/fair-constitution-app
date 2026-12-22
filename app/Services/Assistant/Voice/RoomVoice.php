<?php

namespace App\Services\Assistant\Voice;

use App\Services\Assistant\VoiceCommands;
use App\Services\Flows\Spoken\SpokenWords;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-0914: the spoken acts of a live civic room.
 *
 * WHAT A PERSON SAYS, with a live civic room in front (the page /rooms/committee/{meeting}):
 *   raise my hand      the hand goes up in the queue of the floor
 *   lower my hand      the hand comes down
 *   join the hearing   the person joins the call of the room
 *   leave the room     the person leaves the call
 *   mute me            the microphone goes off; "unmute me" puts it on
 *
 * THE PAGE DOES THE ACT. The words name one act. The page in front does it with its own controls
 * and its own requests (LiveCivicRoom.vue for the hand, LiveRoom.vue for the call), so an act by
 * voice is the same act as the press of the button. A hand goes up only where the page offers the
 * button, and the server checks the hand request as it checks a press.
 *
 * TWO PATHS, ONE LIST OF WORDS.
 *   - the room voice loop: the room display reports the page it shows (OverlayController, cache
 *     jarvis:ui). The act goes to that display (VoiceCommands::sendToScreen, act "room").
 *   - the drawer: the drawer sends the address of its page with the words. The answer carries the
 *     act (room_act) and the drawer gives it to its page (resources/js/lib/roomActs.js).
 * Words said with no live civic room in front are not these acts: they go on ("mute me" stays the
 * command of a phone call).
 *
 * Nothing is stored. The words are not kept.
 */
class RoomVoice
{
    public function __construct(private readonly SpokenWords $words) {}

    /** The page of a live civic room. */
    public const PATH = '#^/rooms/committee/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/?$#i';

    /** The act of the page, the words that name it and the key of the words said back (c_flow, SpokenWords). */
    public const ACTS = [
        'raise' => ['/^(raise my hand|raise hand|put my hand up|hand up|i want to speak|i would like to speak)$/', 'spoken_room_raise'],
        'lower' => ['/^(lower my hand|lower hand|put my hand down|hand down|take my hand down)$/', 'spoken_room_lower'],
        'join' => ['/^(join the (hearing|call|meeting|room|sitting)( call)?|join this (hearing|call|meeting|room))$/', 'spoken_room_join'],
        'leave' => ['/^(leave the (room|call|hearing|meeting)|leave this (room|call|hearing|meeting)|hang up the room)$/', 'spoken_room_leave'],
        'mute' => ['/^(mute me|mute my microphone|mute my mic|turn off my microphone)$/', 'spoken_room_mute'],
        'unmute' => ['/^(unmute me|unmute my microphone|unmute my mic|turn on my microphone)$/', 'spoken_room_unmute'],
        // Work row W-0935: the caption button of the room page (RoomCaptions.vue).
        'captions_on' => ['/^((turn on|show|start|enable|switch on) (the |live )?(captions|subtitles)|(turn|switch) (the |live )?(captions|subtitles) on|(captions|subtitles) on)$/', 'spoken_room_captions_on'],
        'captions_off' => ['/^((turn off|hide|stop|disable|switch off) (the |live )?(captions|subtitles)|(turn|switch) (the |live )?(captions|subtitles) off|(captions|subtitles) off)$/', 'spoken_room_captions_off'],
    ];

    /** The act the words name, or null. The words are as VoiceCommands reads them: lower case, no marks. */
    public static function phrase(string $words): ?string
    {
        $t = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', strtolower(str_replace("'", '', $words)))));
        $t = trim((string) preg_replace('/^(please|can you|could you|would you) /', '', (string) preg_replace('/ (please|for me|now)$/', '', $t)));
        foreach (self::ACTS as $act => [$pattern]) {
            if (preg_match($pattern, $t) === 1) {
                return $act;
            }
        }

        return null;
    }

    /** True when the address is the page of a live civic room. */
    public static function inRoom(?string $path): bool
    {
        return is_string($path) && preg_match(self::PATH, (string) strtok($path, '?')) === 1;
    }

    /**
     * The room voice loop: the act goes to the display of the person that shows a live civic room.
     * Returns the words to say back, or null when the words are no room act or no room is in front.
     */
    public function spoken(string $uid, string $words): ?string
    {
        $act = self::phrase($words);
        $ui = Cache::get('jarvis:ui:'.$uid);
        if ($act === null || ! is_array($ui) || ! self::inRoom((string) ($ui['path'] ?? ''))) {
            return null;
        }
        VoiceCommands::sendToScreen($uid, 'room', $act);

        return $this->said($uid, $act);
    }

    /**
     * The drawer: the answer of a typed turn on the page of a live civic room, or null. The drawer
     * gives room_act to its page.
     *
     * @return array{text: string, mode: string, tool: null, denied: null, room_act: string}|null
     */
    public function typed(string $uid, string $words, ?string $path): ?array
    {
        $act = self::phrase($words);
        if ($act === null || ! self::inRoom($path)) {
            return null;
        }

        return ['text' => $this->said($uid, $act), 'mode' => 'command', 'tool' => null, 'denied' => null, 'room_act' => $act];
    }

    /** The words said back for an act, in the person's language (English until the next translation pass). */
    private function said(string $uid, string $act): string
    {
        $locale = rescue(fn () => DB::table('users')->where('id', $uid)->value('locale'), null, false);
        $locale = is_string($locale) && preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $locale) ? $locale : 'en';

        return $this->words->t(['catalogue' => SpokenWords::SHARED], self::ACTS[$act][1], [], $locale);
    }
}
