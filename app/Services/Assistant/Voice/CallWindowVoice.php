<?php

namespace App\Services\Assistant\Voice;

use App\Services\Assistant\MeetingTools;
use App\Services\Assistant\VoiceCommands;
use App\Services\Flows\Spoken\SpokenWords;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-1119: the running call and the stream that plays, by voice or typed in the drawer, from
 * any page of the app.
 *
 * WHAT A PERSON SAYS, while a call runs in the app:
 *   share my screen            the short choice of what to share opens
 *   stop sharing               the share ends
 *   keep the call on top       the small window above other programs, or a button for it
 *   take the call off the top  that window closes; the call goes on in the app
 *   mute me, unmute me, turn my camera on or off, leave the call
 *   turn the transcript on or off, turn the speaker names on or off, record this call, stop the recording, turn captions on or off, broadcast this call, stop the
 *   broadcast, add a stream, mute the stream, take the stream out, what is on in this call       the parts of the meeting (MEETING, MeetingTools)
 * While a stream of this box plays:
 *   keep the stream on top, close the stream
 *
 * THE SHELL DOES THE ACT with its own controls (resources/js/lib/callWindowActs.js, DockHost.vue).
 * A room page in front is asked first (RoomVoice, PersonalRoomVoice): it knows more words.
 *
 * THE APP SAYS WHAT RUNS. The display reports with its page (cache jarvis:ui), and the drawer sends
 * with the words, what runs in that browser: "call", "stream" or both (LIVE). An act whose thing does
 * not run there is not taken: the words go on, so "mute me" stays the command of a phone call, and
 * the answer never says that a microphone is off when it is not. Nothing is stored. The words are
 * not kept.
 */
class CallWindowVoice
{
    /** The act of the display. Its argument is one key of ACTS. */
    public const ACT = 'call_window';

    /** What an app can report as running. */
    public const LIVE = ['call', 'stream'];

    /**
     * The act, the word list that names it (CommandWords, key spoken_words_<list> of c_spoken) and
     * the key of the words said back (c_flow).
     */
    public const ACTS = [
        'share' => ['call_share', 'spoken_call_share'],
        'share_stop' => ['call_share_stop', 'spoken_call_share_stop'],
        'top' => ['call_top', 'spoken_call_top'],
        'top_off' => ['call_top_off', 'spoken_call_top_off'],
        'stream_top' => ['stream_top', 'spoken_stream_top'],
        'stream_close' => ['stream_close', 'spoken_stream_close'],
        'mute' => ['live_mute', 'spoken_room_mute'],
        'unmute' => ['live_unmute', 'spoken_room_unmute'],
        'camera_on' => ['live_camera_on', 'spoken_live_camera_on'],
        'camera_off' => ['live_camera_off', 'spoken_live_camera_off'],
        'leave' => ['live_leave', 'spoken_room_leave'],
        'transcript_on' => ['call_transcript_on', 'spoken_call_transcript_on'],
        'transcript_off' => ['call_transcript_off', 'spoken_call_transcript_off'],
        'speakers_on' => ['call_speakers_on', 'spoken_call_speakers_on'],
        'speakers_off' => ['call_speakers_off', 'spoken_call_speakers_off'],
        'recording_on' => ['call_recording_on', 'spoken_call_recording_on'],
        'recording_off' => ['call_recording_off', 'spoken_call_recording_off'],
        'captions_on' => ['room_captions_on', 'spoken_room_captions_on'],
        'captions_off' => ['room_captions_off', 'spoken_room_captions_off'],
        'broadcast_on' => ['call_broadcast_on', 'spoken_call_broadcast_on'],
        'broadcast_off' => ['call_broadcast_off', 'spoken_call_broadcast_off'],
        'streams_on' => ['call_streams_on', 'spoken_call_streams_on'],
        'streams_off' => ['call_streams_off', 'spoken_call_streams_off'],
        'streams_mute' => ['call_streams_mute', 'spoken_call_streams_mute'],
        'streams_unmute' => ['call_streams_unmute', 'spoken_call_streams_unmute'],
        'meeting_state' => ['call_meeting_state', 'spoken_call_meeting_state'],
    ];

    /** The acts on the running parts of the meeting. The answer comes from the state of the room, so it is never a guess. */
    public const MEETING = ['transcript_on', 'transcript_off', 'speakers_on', 'speakers_off', 'recording_on', 'recording_off', 'captions_on', 'captions_off', 'broadcast_on', 'broadcast_off',
        'streams_on', 'streams_off', 'streams_mute', 'streams_unmute', 'meeting_state'];

    /** The acts of a stream. Every other act needs the call. */
    private const OF_STREAM = ['stream_top', 'stream_close'];

    public function __construct(private readonly SpokenWords $words, private readonly MeetingTools $meeting) {}

    /** The act the words name in the language of the request, or null. */
    public static function phrase(string $words): ?string
    {
        $lists = CommandWords::current();
        $t = $lists->heard($words, 'command_lead', 'room_tail');
        foreach (self::ACTS as $act => [$list]) {
            if ($lists->is($list, $t)) {
                return $act;
            }
        }

        return null;
    }

    /** The room voice loop: the act goes to the display of the person. Null when the words are not for this class. */
    public function spoken(string $uid, string $words): ?string
    {
        $ui = Cache::get('jarvis:ui:'.$uid);
        $act = self::act($words, is_array($ui) ? ($ui['live'] ?? []) : []);
        if ($act === null) {
            return null;
        }
        $text = $this->said($uid, $act);
        VoiceCommands::sendToScreen($uid, self::ACT, $act);

        return $text;
    }

    /**
     * The drawer: the answer carries the act, and the drawer gives it to its own page.
     *
     * @param  mixed  $live  what the drawer said runs in its browser
     * @return array{text: string, mode: string, tool: null, denied: null, call_act: string}|null
     */
    public function typed(string $uid, string $words, mixed $live): ?array
    {
        $act = self::act($words, $live);

        return $act === null ? null : ['text' => $this->said($uid, $act), 'mode' => 'command', 'tool' => null, 'denied' => null, 'call_act' => $act];
    }

    /** The act the words name, when the thing it acts on runs in that browser. */
    private static function act(string $words, mixed $live): ?string
    {
        $act = is_array($live) && $live !== [] ? self::phrase($words) : null;

        return $act !== null && in_array(in_array($act, self::OF_STREAM, true) ? 'stream' : 'call', $live, true) ? $act : null;
    }

    private function said(string $uid, string $act): string
    {
        // The box does what it can do itself, then says what is true. The app does the rest: a choice of places, a written reason.
        $text = in_array($act, self::MEETING, true) ? $this->meeting->act($uid, $act) : null;
        if ($text !== null) {
            return $text;
        }
        $locale = rescue(fn () => DB::table('users')->where('id', $uid)->value('locale'), null, false);
        $locale = is_string($locale) && preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $locale) ? $locale : 'en';

        return $this->words->t(['catalogue' => SpokenWords::SHARED], self::ACTS[$act][1], [], $locale);
    }
}
