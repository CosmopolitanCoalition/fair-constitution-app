/**
 * Work row W-1119, lane 3: the recording of a call, made in this browser and kept on the box.
 *
 * The picture is the one of a room broadcast (roomPicture in lib/roomBroadcast.js). It goes to the box in pieces of a
 * few seconds, one after the other, and each piece is on the disk when the box answers. So a crash of the browser or of
 * the box loses one piece at most.
 *
 *   A lost connection   the pieces wait here and go when the connection is back. The box ends a silent recording by
 *                       itself (App\Services\Recordings\RecordingSizing), so this side gives up at about the same time.
 *   A reload            the browser goes on in a new part of the same recording as soon as the call is back.
 *   The end             the person presses Stop, or leaves the call. The host and the box may end it too: the box then
 *                       takes no more pieces and this browser stops.
 *
 * Who may record, and who may watch, is decided on the box (App\Services\Recordings\MeetingRecordings).
 */
import { effectScope, reactive, watch } from 'vue';
import { callPeople, inCallOf } from '@/lib/callBroadcast.js';
import { useCall } from '@/lib/callSession.js';
import { csrfFetch } from '@/lib/csrf.js';
import { roomPicture } from '@/lib/roomBroadcast.js';

export const recording = reactive({
    phase: 'idle', // idle | starting | on | stopping
    room: null, // the call room of the recording
    seconds: 0,
    late: false, // pieces wait for the connection
    error: null, // a sentence of the box
    errorKey: null, // or a line of c_dock, for a fault this module found
});

/** The type the box stores, and what the browser is asked for. A browser that records no WebM records MP4. */
const FORMATS = [['video/webm', 'video/webm;codecs=vp8,opus'], ['video/webm', 'video/webm'], ['video/mp4', 'video/mp4']];
const MARK = 'cga.call.recording'; // this tab records: it goes on after a reload
const WAITS_MS = [1000, 2000, 4000, 8000];
const GIVE_UP_MS = 110 * 1000;
const FLUSH_MS = 20 * 1000;
/** Waiting pieces go together, up to this size. */
export const TOGETHER_BYTES = 4 * 1048576;

let run = null;

const mark = (value) => { try { value ? sessionStorage.setItem(MARK, JSON.stringify(value)) : sessionStorage.removeItem(MARK); } catch { /* storage can be blocked */ } };
const marked = () => { try { return JSON.parse(sessionStorage.getItem(MARK) || 'null'); } catch { return null; } };

export const isRecordingRoom = (room) => recording.room === room && recording.phase !== 'idle';

async function ask(url, body, headers = { 'Content-Type': 'application/json' }) {
    const response = await csrfFetch(url, { method: 'POST', headers, body });
    const json = await response.json().catch(() => ({}));
    return { status: response.status, ok: response.ok, json };
}
const send = (url, data) => ask(url, JSON.stringify(data));

/**
 * The pieces of one part, in order. `put(at, blob)` sends one and answers { status, ok, json }.
 * done: null while it goes on, else why it cannot: { error } a sentence of the box, or { errorKey }.
 */
export function pieceLine({ put, late = () => {}, ended, wait = (ms) => new Promise((ok) => setTimeout(ok, ms)), now = () => Date.now() }) {
    const queue = [];
    let at = 0;
    let busy = null;
    let over = false;
    async function work() {
        while (queue.length && !over) {
            const some = [];
            let size = 0;
            while (some.length < queue.length && (size === 0 || size + queue[some.length].size <= TOGETHER_BYTES)) size += queue[some.length].size, some.push(queue[some.length]);
            let blob = some.length === 1 ? some[0] : new Blob(some);
            const from = now();
            const end = at + size;
            for (let tries = 0; at < end && !over; tries += 1) {
                const answer = await put(at, blob).catch(() => null); // null: no connection
                const has = Number(answer?.json?.received_bytes);
                if (answer?.ok) { at = end; break; }
                if (answer?.status === 409 && has > at && has <= end) { blob = blob.slice(has - at); at = has; continue; } // an answer was lost; the box has this piece
                if (answer && answer.status < 500 && ![408, 419, 429].includes(answer.status) || answer?.status === 507) {
                    over = true;
                    ended({ status: answer.status, error: answer.status === 410 ? null : answer.json?.error ?? null });
                    return;
                }
                if (now() - from > GIVE_UP_MS) { over = true; ended({ status: 0, error: null }); return; }
                late(true);
                await wait(WAITS_MS[Math.min(tries, WAITS_MS.length - 1)]);
            }
            queue.splice(0, some.length);
            late(false);
        }
    }
    return {
        add(blob) {
            if (over || !blob?.size) return;
            queue.push(blob);
            busy ??= work().finally(() => { busy = null; });
        },
        idle: () => busy ?? Promise.resolve(),
        drop() { over = true; queue.length = 0; },
    };
}

/** Starts a recording, or goes on with one after a reload (`id`). Returns null, or the fault that recording.error tells. */
export async function startRecording({ room, publish = 'auto', participants, nameOf, screenWord = '', id = null }) {
    if (recording.phase !== 'idle') return null;
    Object.assign(recording, { phase: 'starting', room, seconds: 0, late: false, error: null, errorKey: null });
    let picture = null;
    let made = null;
    try {
        const format = FORMATS.find(([, asked]) => window.MediaRecorder?.isTypeSupported(asked));
        if (!format) { recording.errorKey = 'rc_no_recorder'; throw new Error('format'); }
        const answer = id ? await send(`/rooms/recording/${id}/part`, { type: format[0] }) : await send('/rooms/recording', { room, type: format[0], publish });
        if (!answer.ok) {
            // A recording that ended while the page was loading is no fault: its notice was given.
            if (id) mark(null);
            recording.error = answer.json.error ?? answer.json.message ?? null;
            throw new Error('refused');
        }
        made = answer.json.id;
        const { part, picture: size } = answer.json;
        mark({ id: made, room });
        picture = roomPicture({ W: size.width, H: size.height, participants, nameOf, screenWord, onAir: false, fps: 24 });
        // After a reload a browser may hold the sound until the next press.
        const wake = () => { void picture.audio.resume?.(); };
        if (picture.audio.state === 'suspended') { wake(); document.addEventListener('pointerdown', wake, { once: true }); document.addEventListener('keydown', wake, { once: true }); }
        const recorder = new MediaRecorder(picture.stream, { mimeType: format[1], videoBitsPerSecond: size.video_kbps * 1000, audioBitsPerSecond: size.audio_kbps * 1000 });
        const line = pieceLine({
            put: (at, blob) => ask(`/rooms/recording/${made}/piece/${part}?at=${at}`, blob, { 'Content-Type': 'application/octet-stream' }),
            late: (on) => { recording.late = on; },
            ended: ({ status, error }) => {
                if (run?.id !== made) return;
                recording.error = error;
                recording.errorKey = error ? null : status === 410 ? 'rc_ended' : 'rc_lost';
                void stopRecording(status === 410 || status === 507);
            },
        });
        recorder.ondataavailable = (e) => line.add(e.data);
        const stopped = new Promise((ok) => { recorder.onstop = ok; });
        const clock = setInterval(() => { recording.seconds += 1; }, 1000);
        run = { id: made, recorder, line, stopped, close() { clearInterval(clock); document.removeEventListener('pointerdown', wake); document.removeEventListener('keydown', wake); picture.close(); } };
        recorder.start(size.piece_seconds * 1000);
        recording.phase = 'on';
        return null;
    } catch {
        picture?.close();
        run = null;
        if (made && !id) { mark(null); void send(`/rooms/recording/${made}/stop`, {}).catch(() => {}); }
        if (!recording.error && !recording.errorKey) recording.errorKey = 'rc_no_start';
        recording.phase = 'idle';
        return 'fault';
    }
}

/** Ends the recording of this browser: the last piece goes first. `ended`: the box ended it already. */
export async function stopRecording(ended = false) {
    if (!run) return;
    const { id, recorder, line, stopped, close } = run;
    run = null;
    recording.phase = 'stopping';
    mark(null);
    try { if (recorder.state !== 'inactive') recorder.stop(); } catch { /* it stopped by itself */ }
    const limit = (ms) => new Promise((ok) => setTimeout(ok, ms));
    await Promise.race([stopped, limit(3000)]);
    close();
    if (!ended) {
        await Promise.race([line.idle(), limit(FLUSH_MS)]);
        line.drop();
        await send(`/rooms/recording/${id}/stop`, {}).catch(() => {}); // with no connection the box ends it by itself
    } else line.drop();
    recording.late = false;
    recording.phase = 'idle';
}

let started = false;

/** A recording ends with the call of its room, on any page, and goes on after a reload. The shell calls it once. */
export function startCallRecording({ nameOf = (id) => id, screenWord = () => '' } = {}) {
    if (started) return;
    started = true;
    effectScope(true).run(() => {
        const call = useCall();
        watch(() => recording.phase === 'on' && !!recording.room && !inCallOf(recording.room, call), (gone) => { if (gone) void stopRecording(); });
        watch(() => call.phase.value === 'active' && call.voice.connectionState.value === 'connected' && recording.phase === 'idle', (free) => {
            const own = free ? marked() : null;
            if (own && call.isFor(own.room)) void startRecording({ room: own.room, id: own.id, participants: callPeople(own.room, call), nameOf, screenWord: screenWord() });
        }, { immediate: true });
    });
}
