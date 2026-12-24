/* Work row W-0545: the spoken acts of a person's own room (a private room page, /civic/rooms/{room}).

   The node reads the words (app/Services/Assistant/Voice/PersonalRoomVoice.php) and names one act.
   The act comes to the display by the overlay poll (JarvisOverlay.vue follow()):
     - "personal_room" with the address of the room: the display opens that page and gives it "start";
     - "live_room" with one act for the room page in front.
   The call of the room (LiveRoom.vue) takes the act. It does the call part itself and passes the act
   on to the broadcast panel and the guest panel as LIVE_PART. One taker means an act that waits
   for a page to open is never taken by the wrong part.
   Each part does the act with its own controls, so an act by voice is the same act as a press. */
import { holdForPage, sayToPage } from './spokenAct.js';

export const PERSONAL_ROOM_ACT = 'personal_room';
export const LIVE_ACT = 'live_room';
export const LIVE_PART = 'live_room_part';
export const LIVE_ACTS = ['start', 'leave', 'mute', 'unmute', 'camera_on', 'camera_off', 'go_live', 'stop_live', 'refuse_live', 'allow_live', 'ask_live', 'refuse_ask', 'invite', 'admit', 'captions_on', 'captions_off'];

/** This box in the list of places of a broadcast. Every other place is the key of a stream account. */
export const LIVE_BOX = 'box';

/**
 * One spoken act and the places it names. "go_live:box,youtube_key" is "go live" with the places the
 * person confirmed. Null for a word that is no act.
 */
export function readLiveAct(arg) {
    if (typeof arg !== 'string') return null;
    const [act, list = ''] = arg.split(':', 2);
    if (!LIVE_ACTS.includes(act)) return null;
    return { act, places: list.split(',').filter((k) => /^[a-z0-9_-]+$/i.test(k)) };
}

/** The address of a private room page, or null. The display opens no other address for these acts. */
export function roomPath(arg) {
    return typeof arg === 'string' && /^\/civic\/rooms\/[A-Za-z0-9-]{8,36}$/.test(arg) ? arg : null;
}

/**
 * What the display does with one act of the overlay poll. Returns true when the act was one of these.
 * "personal_room": the room page gets "start" now when it is in front, after the visit when it is not.
 */
export function followLiveAct(a, { currentPath = '', visit = () => {}, say = sayToPage, hold = holdForPage } = {}) {
    if (!a) return false;
    if (a.act === PERSONAL_ROOM_ACT) {
        const path = roomPath(a.arg);
        if (!path) return true; // an address that is no room page is not opened
        if (currentPath.split('?')[0] === path) say(LIVE_ACT, 'start');
        else { hold(LIVE_ACT, 'start'); visit(path); }
        return true;
    }
    if (a.act === LIVE_ACT) {
        if (readLiveAct(a.arg)) say(LIVE_ACT, a.arg);
        return true;
    }
    return false;
}

/**
 * What the call does for an act. Returns { join, leave, mic, camera }:
 *   join    true: join the call first;
 *   leave   true: leave the call;
 *   mic, camera   'on', 'off' or null: the state wanted (after the join when join is true).
 * "start", "go_live" and "camera_on" out of the call join it with the camera and the microphone on:
 * a display with no keyboard has no other way to turn them on. A repeated word changes nothing.
 */
export function liveCallStep(act, { inCall = false, micOn = false, cameraOn = false } = {}) {
    const none = { join: false, leave: false, mic: null, camera: null };
    if (!LIVE_ACTS.includes(act)) return none;
    if (!inCall) {
        return ['start', 'go_live', 'camera_on'].includes(act) ? { join: true, leave: false, mic: 'on', camera: 'on' } : none;
    }
    if (act === 'start') return { ...none, mic: micOn ? null : 'on', camera: cameraOn ? null : 'on' };
    if (act === 'leave') return { ...none, leave: true };
    if (act === 'mute') return { ...none, mic: micOn ? 'off' : null };
    if (act === 'unmute') return { ...none, mic: micOn ? null : 'on' };
    if (act === 'camera_on') return { ...none, camera: cameraOn ? null : 'on' };
    if (act === 'camera_off') return { ...none, camera: cameraOn ? 'off' : null };
    return none;
}

/**
 * What the broadcast panel does for an act: 'start', 'wait' (start when the call is joined), 'stop' or null.
 * "Go live" acts only when no broadcast of this browser runs and the box can broadcast.
 * "Stop" acts only on this browser's own broadcast of this room.
 */
export function liveBroadcastStep(act, { inCall = false, phase = 'idle', ready = false, mine = false } = {}) {
    if (act === 'go_live') {
        if (!ready || phase !== 'idle') return null;
        return inCall ? 'start' : 'wait';
    }
    if (act === 'stop_live') return mine && (phase === 'live' || phase === 'starting') ? 'stop' : null;
    return null;
}

/**
 * What the panel does for the two acts of the host: the ids of the other people's broadcasts to end, or the ids of the
 * refusals to take away. Both lists hold only what the server lets this person do.
 */
export function liveHostStep(act, { others = [], refusals = [] } = {}) {
    if (act === 'refuse_live') return { end: others.filter((b) => b.can_end && !b.away).map((b) => b.id), allow: [] };
    if (act === 'allow_live') return { end: [], allow: refusals.map((r) => r.id) };
    return { end: [], allow: [] };
}

/**
 * Work row W-0545, between two boxes. What the panel does for the acts of the host about people of other boxes:
 *   end     the ids of their broadcasts to end ("stop the other broadcasts");
 *   allow   the ids of their requests to allow ("let them broadcast"): the ones that wait and the ones the host refused;
 *   refuse  the ids of the requests that wait, to refuse ("refuse the requests").
 * The lists hold only what the server gave this person, so they are empty for everyone but the host.
 */
export function liveCohostStep(act, { others = [], asks = [] } = {}) {
    const none = { end: [], allow: [], refuse: [] };
    if (act === 'refuse_live') return { ...none, end: others.filter((b) => b.can_end && b.away).map((b) => b.id) };
    if (act === 'allow_live') return { ...none, allow: asks.filter((a) => a.state !== 'allowed').map((a) => a.id) };
    if (act === 'refuse_ask') return { ...none, refuse: asks.filter((a) => a.state === 'asked').map((a) => a.id) };
    return none;
}

/**
 * "Ask the host": true when the room is on another box and no question of this person stands there.
 * A question that waits, an answer and a refusal are not asked again by a repeated word.
 */
export function liveAskStep(act, away = null) {
    return act === 'ask_live' && Boolean(away) && away.state === 'none';
}

/**
 * Where a broadcast started by voice goes: the places the person confirmed (operator ruling 2026-12-20).
 * Null when no confirmed place is left: then nothing starts. An account that is not connected any more is left out.
 */
export function liveBroadcastChoice(places = [], accounts = []) {
    const onNode = places.includes(LIVE_BOX);
    const keys = accounts.map((a) => a.key).filter((k) => typeof k === 'string' && k !== '' && k !== LIVE_BOX && places.includes(k));
    return onNode || keys.length ? { onNode, accounts: keys } : null;
}

/**
 * The line with the address other tools pull the stream from. It holds a home network address, and a
 * shared screen can carry this page to every viewer. So: only on request, and never while this
 * display shares its screen (operator ruling 2026-12-20). 'hidden' | 'button' | 'line'.
 */
export function pullLine({ url = null, asked = false, sharing = false } = {}) {
    if (!url || sharing) return 'hidden';
    return asked ? 'line' : 'button';
}

/**
 * What the guest panel does for an act: 'link' (open the panel and make a guest link), 'admit'
 * (admit each guest that waits) or null. Only what the server lets this person do.
 */
export function liveGuestStep(act, { canInvite = false, canManage = false, waiting = 0 } = {}) {
    if (act === 'invite') return canInvite ? 'link' : 'open';
    if (act === 'admit') return canManage && waiting > 0 ? 'admit' : null;
    return null;
}
