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
export const LIVE_ACTS = ['start', 'leave', 'mute', 'unmute', 'camera_on', 'camera_off', 'go_live', 'stop_live', 'invite', 'admit', 'captions_on', 'captions_off'];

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
        if (LIVE_ACTS.includes(a.arg)) say(LIVE_ACT, a.arg);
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
 * Where a broadcast started by voice goes: this box, and every stream account the person connected.
 * The person said "go live" with no screen to choose on, so nothing connected is left out.
 */
export function liveBroadcastChoice(accounts = []) {
    return { onNode: true, accounts: accounts.map((a) => a.key).filter((k) => typeof k === 'string' && k !== '') };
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
