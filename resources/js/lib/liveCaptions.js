/**
 * Work row W-0935: live captions under the stage of a call or a civic room, on the device of a
 * reader. The pure parts are here (tests/js/liveCaptions.test.mjs); the component is
 * Components/Civic/Room/RoomCaptions.vue.
 *
 * The box says where the lines come from: 'transcript' when the room records (the lines are kept in
 * the transcript), 'live' when it does not (the lines are not kept). The place of a line is counted
 * by its source, so a change of source starts the list again.
 */
import { shallowReactive } from 'vue';
import { foldLines } from './meetingTranscript.js';

/** The lines under the stage at one time. */
export const STAGE_LINES = 3;

/** A line that is not kept leaves the stage this long after it came, so old words do not stay under a silent room. */
export const STAGE_SECONDS = 20;

/** The time between two reads while captions are on, in milliseconds. */
export const READ_EVERY_MS = 2000;

/** The key of the person's choice on this device. A person who needs captions gets them in every room with no new act. */
export const CHOICE_KEY = 'cga.room.captions';

/** An empty view: nothing read yet. */
export function emptyView() {
    return { source: null, lines: [], last: 0, kept: false, on: false, available: false, wanted: false, notes: [] };
}

/** The address of one read. */
export function captionsUrl(kind, id, view = emptyView()) {
    let url = '/rooms/captions?kind=' + encodeURIComponent(kind) + '&id=' + encodeURIComponent(id);
    if (view.source && view.last > 0) url += '&after=' + view.last + '&source=' + view.source;
    return url;
}

/** The view after one answer of the box. `now` is the time of the device in milliseconds. */
export function takeCaptions(view, data, now = Date.now()) {
    const same = view.source === data.source;
    const incoming = (data.lines || []).map((line) => ({ ...line }));
    const seen = new Map((same ? view.lines : []).map((line) => [line.id, line.seenAt]));
    const lines = foldLines(same ? view.lines : [], incoming).map((line) => ({ ...line, seenAt: seen.get(line.id) ?? now }));
    return {
        source: data.source ?? null,
        lines,
        last: same ? Math.max(view.last, Number(data.last) || 0) : (Number(data.last) || 0),
        kept: !!data.kept,
        on: !!data.on,
        available: !!data.available,
        wanted: !!data.wanted,
        notes: Array.isArray(data.notes) ? data.notes : [],
    };
}

/** The lines to show under the stage now: the last few, and none that is too old. */
export function stageLines(view, now = Date.now(), { count = STAGE_LINES, seconds = STAGE_SECONDS } = {}) {
    return view.lines.filter((line) => now - (line.seenAt ?? now) <= seconds * 1000).slice(-count);
}

/**
 * What the button does for this person:
 *   'wish'   a signed-in person who may read the room: the box is told, and the speakers start to send
 *   'local'  a reader with no account in a room that records: the lines of the transcript are public; nothing is told
 *   'none'   captions cannot be turned on here (an encrypted room, or a reader with no account in a room that does not record)
 */
export function captionMeans(view) {
    if (view.available) return 'wish';
    if (view.kept) return 'local';
    return 'none';
}

/**
 * Work row W-1119: the choice of this person, shared by every place on the page: the lines under the stage, the control
 * bar of the call and the small windows. `on` is null until the choice is read. `bars` counts the control bars of a room
 * page that hold the caption switch now: the lines then show no second button.
 */
export const captionChoice = shallowReactive({ on: null, bars: 0 });

/** Reads and writes the person's choice on this device. A device with no storage keeps no choice. */
export function readChoice(storage = globalThis.localStorage) {
    let on = false;
    try { on = storage?.getItem(CHOICE_KEY) === '1'; } catch { /* no storage: no choice */ }
    captionChoice.on = on;
    return on;
}
export function writeChoice(on, storage = globalThis.localStorage) {
    captionChoice.on = on;
    try { on ? storage?.setItem(CHOICE_KEY, '1') : storage?.removeItem(CHOICE_KEY); } catch { /* no storage: the choice lasts for this page */ }
}
