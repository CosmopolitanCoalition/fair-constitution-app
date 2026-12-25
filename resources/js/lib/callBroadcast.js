/**
 * Work row W-1119: the room broadcast (lib/roomBroadcast.js) follows the call, not a page.
 *
 * The picture of a broadcast is drawn from the people in the call. The list is read from the call
 * itself, so a person who joins after the broadcaster opened another page is in the picture. The
 * broadcast ends when the person leaves that call, on any page. A call that is being connected
 * again keeps its broadcast. The people of another room are never drawn: a broadcast of one room
 * gets an empty list as soon as the call is the call of another room.
 */
import { effectScope, watch } from 'vue';
import { useCall } from '@/lib/callSession.js';
import { broadcast, stopBroadcast } from '@/lib/roomBroadcast.js';

/** True while this person is in the call of the room, also while the call connects again. */
export function inCallOf(room, call = useCall()) {
    return !!room && call.isFor(room) && ['active', 'retrying'].includes(call.phase.value);
}

/** The people of the room's call, read at each frame. */
export function callPeople(room, call = useCall()) {
    return () => (inCallOf(room, call) ? call.voice.participants.value : []);
}

let started = false;

/** Ends the broadcast of a call that ended. The shell calls it once; a second call changes nothing. */
export function startCallBroadcast() {
    if (started) return;
    started = true;
    effectScope(true).run(() => {
        const call = useCall();
        watch(() => broadcast.phase === 'live' && !!broadcast.info?.room && !inCallOf(broadcast.info.room, call), (gone) => { if (gone) void stopBroadcast(); });
    });
}
