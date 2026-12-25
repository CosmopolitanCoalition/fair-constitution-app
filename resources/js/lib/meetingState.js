/**
 * Work row W-1119, lane 2: what runs in the room of a call, for every place that shows the call.
 *
 * The box holds the state and every rule (App\Services\Rooms\MeetingState). Each part of the meeting
 * (transcript, recording, captions, broadcast, streams of other tools) says whether it is on, who turned it on and what this person may
 * change. Components/Shell/MeetingControls.vue draws it in the room, in the floating window, in the
 * window on top and on the page of a call guest. One reader for each room, also when three places show it.
 *
 * It reads in a hidden tab too: the person may be in another program, and the signs must stay true.
 */
import { computed, onScopeDispose, shallowReactive, watch } from 'vue';
import { isRecordingRoom, stopRecording } from '@/lib/callRecording.js';
import { useCall } from '@/lib/callSession.js';
import { csrfFetch } from '@/lib/csrf.js';
import { writeChoice } from '@/lib/liveCaptions.js';
import { broadcast, stopBroadcast } from '@/lib/roomBroadcast.js';

/** The time between two reads of one room. */
export const READ_MEETING_MS = 5000;

/** room => { items, error, users, timer, source, seq } */
const rooms = shallowReactive(new Map());
const EMPTY = [];

/** A form a spoken word asks for: the control bar of the room opens it. `at` counts up with each one. */
export const meetingAsk = shallowReactive({ room: null, key: null, at: 0 });
export function askMeeting(room, key) { Object.assign(meetingAsk, { room, key }); meetingAsk.at += 1; }

/** The control bars on room pages: room => how many. A panel of that page then shows no second switch. */
const bars = shallowReactive(new Map());
export function holdBar(room) {
    bars.set(room, (bars.get(room) ?? 0) + 1);
    return () => { const left = (bars.get(room) ?? 1) - 1; left > 0 ? bars.set(room, left) : bars.delete(room); };
}

export const meetingItems = (room) => rooms.get(room)?.items ?? EMPTY;
export const meetingItem = (room, key) => meetingItems(room).find((x) => x.key === key) ?? null;
/** True when a bar of the page shows a switch for this part. */
export const barHolds = (room, key) => { const x = bars.has(room) ? meetingItem(room, key) : null; return !!x && (x.can_on || x.can_off); };

const query = (s) => new URLSearchParams({ room: s.room, ...(s.jurisdictionId ? { jurisdiction_id: s.jurisdictionId } : {}) });

function take(entry, answer) {
    entry.items = Array.isArray(answer?.items) ? answer.items : [];
    // The call learns the record of its room here, so the words of the person reach it also from a call that no room page shows.
    if (answer?.kind && answer?.id) useCall().setTranscript(entry.source.room, { kind: answer.kind, id: answer.id });
}

/** Reads one room now. A slow old answer never replaces a newer one. */
export async function readMeeting(room) {
    const entry = rooms.get(room);
    if (!entry) return;
    const seq = ++entry.seq;
    try {
        const url = entry.source.guest ? '/guest-call/meeting' : '/rooms/meeting?' + query(entry.source);
        const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (seq !== entry.seq || !rooms.has(room)) return;
        if (response.ok) take(entry, await response.json());
        // The person may not see this room any more: no old sign stays.
        else if ([401, 403, 404, 419].includes(response.status)) entry.items = EMPTY;
    } catch { /* the next read tries again */ }
}

function hold(source) {
    let entry = rooms.get(source.room);
    if (!entry) {
        entry = shallowReactive({ items: EMPTY, users: 0, seq: 0, source, timer: null });
        rooms.set(source.room, entry);
        entry.timer = setInterval(() => void readMeeting(source.room), READ_MEETING_MS);
        void readMeeting(source.room);
    } else if (source.jurisdictionId && !entry.source.jurisdictionId) entry.source = source;
    entry.users += 1;
    return () => {
        entry.users -= 1;
        if (entry.users > 0) return;
        clearInterval(entry.timer);
        rooms.delete(source.room);
    };
}

/**
 * Turns one part on or off on the box. Returns the sentence that says why it did not change, or null.
 * `fallback` is the sentence for a fault with no words of the box.
 */
export async function turnMeeting(source, key, on, { reason = null, fallback = '', t } = {}) {
    try {
        const response = await csrfFetch('/rooms/meeting', {
            method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ room: source.room, jurisdiction_id: source.jurisdictionId || null, item: key, on, ...(reason ? { reason } : {}) }),
        }, t);
        const json = await response.json().catch(() => ({}));
        if (!response.ok) return json.error || json.message || fallback || 'error';
        const entry = rooms.get(source.room);
        if (entry) { entry.seq += 1; take(entry, json); }
        // The choice of captions is one choice of this device, for every room and every page.
        if (key === 'captions') writeChoice(on);
        return null;
    } catch {
        return fallback || 'error';
    }
}

/** Ends the broadcast this person sends from this browser, else the ones the box lets this person end. */
export async function endMeetingBroadcast(source, how = {}) {
    if (broadcast.info?.room === source.room && broadcast.phase !== 'idle') {
        await stopBroadcast();
        await readMeeting(source.room);
        return null;
    }
    return turnMeeting(source, 'broadcast', false, how);
}

/** Ends the recording. The browser that records sends its last seconds first; for any other browser the box ends it. */
export async function endMeetingRecording(source, how = {}) {
    if (isRecordingRoom(source.room)) {
        await stopRecording();
        await readMeeting(source.room);
        return null;
    }
    return turnMeeting(source, 'recording', false, how);
}

/** A session of a call, or the room of a page, as the source of the reads. */
const sourceOf = (s) => (s?.room ? { room: s.room, jurisdictionId: (s.mode && s.mode !== 'commons' ? null : s.jurisdictionId) || null, guest: s.guest === true || s.mode === 'guest' } : null);

/** Keeps the state of a room current while the caller lives. `where` gives a call session, { room, jurisdictionId, guest } or null. */
export function useMeeting(where) {
    let drop = null;
    const source = computed(() => sourceOf(where()));
    watch(() => (source.value ? source.value.room + '|' + (source.value.jurisdictionId ?? '') + '|' + source.value.guest : null), () => {
        const before = drop;
        drop = source.value ? hold(source.value) : null;
        before?.();
    }, { immediate: true });
    onScopeDispose(() => { drop?.(); drop = null; });
    return { source, items: computed(() => (source.value ? meetingItems(source.value.room) : EMPTY)) };
}

/**
 * One spoken act of the call. The box did what it could before it answered, so the state is read first and an act that
 * is done already changes nothing. A choice of places, a written reason and the end of the broadcast of another person
 * open the form in the control bar.
 */
export async function meetingAct(session, act) {
    const source = sourceOf(session);
    if (!source || source.guest) return;
    const cut = act.lastIndexOf('_');
    const key = act.slice(0, cut);
    const on = act.slice(cut + 1) === 'on';
    await readMeeting(source.room);
    if (act === 'meeting_state') { askMeeting(source.room, null); return; }
    const item = meetingItem(source.room, key);
    if (!item) return;
    // The box did the act on the streams. "Add a stream" opens the list and the form for a send address.
    if (key === 'streams') { if (act === 'streams_on') askMeeting(source.room, key); return; }
    if (key === 'captions') { if (item.can_on || item.can_off) { writeChoice(on); if (item.mine !== on) await turnMeeting(source, key, on); } return; }
    if (item.on === on || !(on ? item.can_on : item.can_off)) return;
    if (item.needs || (key === 'broadcast' && !on && item.others > 0)) askMeeting(source.room, key);
    else if (key === 'broadcast') await endMeetingBroadcast(source);
    else if (key === 'recording') await endMeetingRecording(source);
    else await turnMeeting(source, key, on);
}
