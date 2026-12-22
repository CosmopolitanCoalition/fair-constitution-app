/* Work row W-0914: the spoken acts of a live civic room.

   The node reads the words (app/Services/Assistant/Voice/RoomVoice.php) and names one act:
   raise, lower, join, leave, mute or unmute. The act comes to the page in front by two paths:
     - the room voice loop: the overlay poll carries act "room" (JarvisOverlay.vue follow());
     - the drawer: the answer carries room_act (useAssistant.js).
   Both give it to the page as the spoken act ROOM_ACT. The page does the act with its own
   controls, so an act by voice is the same act as the press of the button. */
import { sayToPage } from './spokenAct.js';

export const ROOM_ACT = 'room';
export const ROOM_ACTS = ['raise', 'lower', 'join', 'leave', 'mute', 'unmute', 'captions_on', 'captions_off'];

/** Work row W-0935: what the caption button does for an act: true (on), false (off) or null. */
export function captionStep(act, { on = false, can = true } = {}) {
    if (!can) return null;
    if (act === 'captions_on') return on ? null : true;
    if (act === 'captions_off') return on ? false : null;
    return null;
}

/** The act an answer of the assistant carries, or null. */
export function replyRoomAct(data) {
    const act = data && !data.denied ? data.room_act : null;
    return ROOM_ACTS.includes(act) ? act : null;
}

/** Gives an act to the page in front. Returns true when the act was given. */
export function giveRoomAct(act, say = sayToPage) {
    if (!ROOM_ACTS.includes(act)) return false;
    say(ROOM_ACT, act);
    return true;
}

/**
 * What the hand panel of the room does for an act: 'raise', 'lower' or null.
 * A hand goes up only where the page offers the hand button, and only when it is down.
 */
export function handStep(act, { canRaise = false, raised = false } = {}) {
    if (!canRaise) return null;
    if (act === 'raise' && !raised) return 'raise';
    if (act === 'lower' && raised) return 'lower';
    return null;
}

/**
 * What the call of the room does for an act: 'join', 'leave', 'toggleMic' or null.
 * "Join" acts only out of the call, "leave" only in it. "Mute" acts only on an open microphone,
 * "unmute" only on a closed one, so a repeated word changes nothing.
 */
export function callStep(act, { inCall = false, micOn = false } = {}) {
    if (act === 'join') return inCall ? null : 'join';
    if (act === 'leave') return inCall ? 'leave' : null;
    if (act === 'mute') return inCall && micOn ? 'toggleMic' : null;
    if (act === 'unmute') return inCall && !micOn ? 'toggleMic' : null;
    return null;
}
