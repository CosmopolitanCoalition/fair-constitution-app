/* ============================================================================
   CGA — lib/callSession.js
   THE ONE LIVE CALL. A single voice connection that belongs to the app, not to a
   page. Pages ask it to start a call; the floating dock shows it; navigating away
   leaves it running. It ends only when the person presses Leave.

   Recovery, in the order it is tried:
     1. A brief network drop: LiveKit resumes the media itself (useVoiceRoom shows
        "reconnecting").
     2. The connection is lost for good while the app stays open: this module
        rejoins the same room with growing waits, at once when the network returns
        or the tab is shown again.
     3. The window closes or the app reloads without Leave: the call descriptor is
        kept in localStorage and on the server. The next load rejoins when the last
        heartbeat is recent. A browser cannot hold a call open with the tab closed,
        so a rejoin on reopening is the most that is possible.
   Only one tab holds the call (a short lease in localStorage). A second tab that
   starts or recovers takes it and the first lets go, so two tabs never fight over
   one identity.
   ============================================================================ */

import { computed, effectScope, ref, watch } from 'vue';
import { csrfFetch } from '@/lib/csrf.js';
import { requestPrivateVoiceToken } from '@/lib/deviceIdentity.js';
import { useVoiceRoom } from '@/composables/useVoiceRoom.js';

const STORE = 'cga.call.session';
const LEASE = 'cga.call.lease';
const RECOVER_WINDOW_MS = 10 * 60 * 1000; // a call this recent is worth rejoining
const OTHER_DEVICE_QUIET_MS = 60 * 1000; // server copy: only when no device has beaten for this long
const BEAT_MS = 15 * 1000;
const SERVER_BEAT_MS = 20 * 1000;
const LEASE_STALE_MS = 30 * 1000;
const WAITS_S = [2, 4, 8, 15, 30]; // then 30 s until the give-up point
const GIVE_UP_MS = 5 * 60 * 1000;
const FATAL = ['action_signature_invalid', 'room_not_accessible', 'peer_refused'];
const REJOIN_LINK_TIMEOUT_MS = 10000; // a rejoin gives up on a stuck media link sooner than the 15 s default

// The tab's identity survives a reload (sessionStorage), so a reloaded page recognises its own lease and
// rejoins its call instead of treating it as another tab's.
const tabId = (() => {
    const fresh = () => (typeof crypto !== 'undefined' && crypto.randomUUID ? crypto.randomUUID() : String(Math.random()));
    try {
        if (typeof sessionStorage === 'undefined') return fresh();
        let id = sessionStorage.getItem('cga.call.tab');
        if (!id) { id = fresh(); sessionStorage.setItem('cga.call.tab', id); }
        return id;
    } catch { return fresh(); }
})();
const scope = effectScope(true); // detached: no page disposes this connection
const voice = scope.run(() => useVoiceRoom());

/** The call being held: { mode, room, jurisdictionId, pseudonym, subjectUserId, title, href, tokenUrl?, variant, mic, transcript? } */
const session = ref(null);
/** idle | active | retrying | lost */
const phase = ref('idle');
const recovering = ref(false);
/** W-0548: the room whose call a page shows with its own controls now. The floating window then stays away. */
const shownHere = ref(null);
/** A screen share that was on before the call dropped. A browser needs a click to start one, so the person is asked. */
const shareLost = ref(false);

let retryTimer = null;
let retryCount = 0;
let retryStartedAt = 0;
let beatTimer = null;
let serverBeatAt = 0;
let bound = false;
let lastConnectedAt = 0;
let media = { mic: false, cam: false, screen: false }; // what was on at the last heartbeat
let rejoining = false;
let flaps = 0;

const hasStorage = () => typeof localStorage !== 'undefined';
const readJson = (key) => { try { return JSON.parse(localStorage.getItem(key) || 'null'); } catch { return null; } };
const writeJson = (key, value) => { try { localStorage.setItem(key, JSON.stringify(value)); } catch { /* storage can be blocked */ } };
const readLease = () => (hasStorage() ? readJson(LEASE) : null);
const iHoldLease = () => readLease()?.tab === tabId;
const leaseFree = () => { const l = readLease(); return !l || l.tab === tabId || Date.now() - l.ts > LEASE_STALE_MS; };
const takeLease = () => { if (hasStorage()) writeJson(LEASE, { tab: tabId, ts: Date.now() }); };

/**
 * Setup flow 19 (W-0784): a call guest has no account. The guest pass comes from the session's one
 * seat (POST /guest-call/token): one room, 15 minutes, asked again on every join. A pass the host
 * refused, removed or ended is final: the call is not retried.
 */
export const GUEST_TOKEN_URL = '/guest-call/token';

/** A pass from one address of this box: the seat of a guest, or a room on another box whose host allowed the person (W-0545). */
function passRequester(url) {
    return async () => {
        const response = await csrfFetch(url, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: '{}' });
        if (response.status === 503) {
            const e = new Error('voice_unavailable');
            e.response = { status: 503 };
            throw e;
        }
        if (!response.ok) throw Object.assign(new Error('room_not_accessible'), { response: { status: response.status, data: { error: 'room_not_accessible' } } });
        return response.json();
    };
}

function requesterFor(descriptor) {
    if (descriptor.mode === 'guest') return passRequester(GUEST_TOKEN_URL);
    if (descriptor.mode === 'cohost' && descriptor.tokenUrl) return passRequester(descriptor.tokenUrl);
    if (descriptor.mode === 'private') return ({ room }) => requestPrivateVoiceToken({ room });
    if (descriptor.mode === 'url' && descriptor.tokenUrl) {
        return async () => {
            const response = await csrfFetch(descriptor.tokenUrl, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: '{}' });
            if (!response.ok) throw new Error('room_not_accessible');
            return response.json();
        };
    }
    return null; // the commons uses the device-signed default
}

function joinArgs(d) {
    return {
        jurisdictionId: d.jurisdictionId, room: d.room, pseudonym: d.pseudonym, subjectUserId: d.subjectUserId, tokenRequester: requesterFor(d),
        connectOptions: rejoining ? { peerConnectionTimeout: REJOIN_LINK_TIMEOUT_MS } : undefined,
    };
}

function persist() {
    if (!session.value || !hasStorage()) return;
    // Remember what is on, so a rejoin can bring the microphone and camera back (a screen share needs a click).
    if (voice.connectionState.value === 'connected') media = { mic: voice.micEnabled.value, cam: voice.cameraEnabled.value, screen: voice.screenShareEnabled.value };
    const record = { descriptor: { ...session.value, mic: media.mic, cam: media.cam, screen: media.screen }, beat: Date.now() };
    writeJson(STORE, record);
    if (iHoldLease()) takeLease();
    if (Date.now() - serverBeatAt > SERVER_BEAT_MS) { serverBeatAt = Date.now(); putCall(record); }
}

function putCall(call) {
    // A call guest has no account, so there is no server copy of the call to keep.
    if (call?.descriptor?.mode === 'guest' || (call === null && session.value?.mode === 'guest')) return;
    csrfFetch('/messenger/state', { method: 'PUT', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ call }) }).catch(() => {});
}

function forget(mode = null) {
    if (hasStorage()) { try { localStorage.removeItem(STORE); } catch { /* ignore */ } }
    if (mode !== 'guest') putCall(null);
}

function startBeat() {
    stopBeat();
    persist();
    beatTimer = setInterval(persist, BEAT_MS);
}
function stopBeat() { if (beatTimer) { clearInterval(beatTimer); beatTimer = null; } }
function clearRetry() { if (retryTimer) { clearTimeout(retryTimer); retryTimer = null; } retryCount = 0; retryStartedAt = 0; }

async function attempt() {
    const d = session.value;
    if (!d || phase.value === 'idle') return;
    if (['connecting', 'connected', 'reconnecting'].includes(voice.connectionState.value)) return;
    try { await voice.join(joinArgs(d)); } catch { /* the error state drives the next retry */ }
}

function scheduleRetry(immediate = false) {
    if (!session.value || phase.value === 'idle') return;
    if (retryTimer) { if (!immediate) return; clearTimeout(retryTimer); retryTimer = null; }
    if (!retryStartedAt) retryStartedAt = Date.now();
    if (Date.now() - retryStartedAt > GIVE_UP_MS) { phase.value = 'lost'; stopBeat(); return; }
    phase.value = 'retrying';
    const wait = immediate ? 0 : (WAITS_S[Math.min(retryCount, WAITS_S.length - 1)] * 1000);
    retryCount += 1;
    retryTimer = setTimeout(async () => {
        retryTimer = null;
        if (!iHoldLease() && !leaseFree()) { yieldCall(); return; } // another tab has the call
        takeLease();
        await attempt();
    }, wait);
}

/** Let go without ending the call for the tab that now owns it. */
function yieldCall() {
    clearRetry(); stopBeat();
    session.value = null; phase.value = 'idle'; recovering.value = false; shareLost.value = false; rejoining = false;
    void voice.leave();
}

function onVoiceState(state) {
    if (!session.value || phase.value === 'idle') return;
    if (state === 'connected') {
        lastConnectedAt = Date.now();
        // Read what was on BEFORE the heartbeat below overwrites it with the fresh connection's empty state.
        const wasRejoin = rejoining || recovering.value;
        const restore = { ...media };
        clearRetry(); phase.value = 'active'; recovering.value = false;
        startBeat();
        // After a rejoin: bring the microphone and camera back quietly (a refused permission leaves them off).
        if (wasRejoin) {
            if (restore.mic && !voice.micEnabled.value) void voice.toggleMic();
            if (restore.cam && !voice.cameraEnabled.value) void voice.toggleCamera();
            if (restore.screen) shareLost.value = true; // a screen share needs a click, so the person is asked
            media = { mic: restore.mic, cam: restore.cam, screen: false };
        }
        rejoining = false;
        return;
    }
    if (state === 'error' || state === 'degraded') {
        rejoining = true;
        const code = String(voice.error.value || '').split(':')[0].trim();
        if (FATAL.includes(code)) { phase.value = 'lost'; stopBeat(); return; }
        // Dropped again within seconds of connecting, several times over: the same identity joined from
        // another device or tab and keeps taking the call. Stop instead of taking it back in a loop.
        flaps = lastConnectedAt && Date.now() - lastConnectedAt < 8000 ? flaps + 1 : 0;
        lastConnectedAt = 0;
        if (flaps >= 3) { flaps = 0; phase.value = 'lost'; stopBeat(); return; }
        scheduleRetry();
    }
}

function bindOnce() {
    if (bound || typeof window === 'undefined') return;
    bound = true;
    scope.run(() => watch(voice.connectionState, onVoiceState));
    window.addEventListener('online', () => { if (phase.value === 'retrying' || phase.value === 'lost') { retryCount = 0; retryStartedAt = 0; phase.value = 'retrying'; scheduleRetry(true); } });
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState !== 'visible' || !session.value) return;
        if (phase.value === 'retrying') scheduleRetry(true);
        if (phase.value === 'active') persist();
    });
    window.addEventListener('pagehide', () => { if (session.value) persist(); });
    window.addEventListener('storage', (e) => {
        if (e.key !== LEASE || !session.value) return;
        const l = readLease();
        if (l && l.tab !== tabId) yieldCall(); // another tab took the call
    });
}

/** Resolves once a page that is still loading has finished and the browser is idle (or after a short cap). */
function afterLoad() {
    if (typeof document === 'undefined' || document.readyState === undefined || document.readyState === 'complete'
        || typeof window.requestIdleCallback !== 'function') return Promise.resolve();
    return new Promise((resolve) => {
        const idle = () => window.requestIdleCallback(() => resolve(), { timeout: 4000 });
        window.addEventListener('load', idle, { once: true });
        setTimeout(resolve, 8000); // never wait longer than this for a page that will not finish
    });
}

/**
 * Work row W-1119: a person is told before the entry that a call is recorded. The shell gives the question
 * (lib/recordingNotice.js); it answers true to go in. A call this browser holds already is not asked again.
 */
let entryQuestion = null;
let entryTurn = 0;
function askBeforeEntry(ask) { entryQuestion = ask; }

/** Start (or switch to) a call. One call at a time: joining a different room leaves the old one. */
async function startCall(descriptor) {
    bindOnce();
    if (entryQuestion && session.value?.room !== descriptor.room) {
        const turn = ++entryTurn;
        if (!(await entryQuestion(descriptor)) || turn !== entryTurn) return;
    }
    // The old room is torn down in the background: its disconnect can stall on a dead connection, and the new
    // join must not wait for it. endCall clears the session and frees the join latch before it awaits.
    if (session.value && session.value.room !== descriptor.room) void endCall();
    clearRetry();
    takeLease();
    // Work row W-1119: a page that joins its room again names no record. The record the call has for this room stays.
    const record = session.value?.transcript;
    session.value = { ...(record ? { transcript: record } : {}), ...descriptor };
    phase.value = 'active';
    recovering.value = false;
    persist();
    await attempt();
}

/** The person pressed Leave. */
async function endCall() {
    clearRetry(); stopBeat();
    const mode = session.value?.mode ?? null;
    session.value = null; phase.value = 'idle'; recovering.value = false; shareLost.value = false; rejoining = false;
    media = { mic: false, cam: false, screen: false };
    forget(mode);
    if (hasStorage()) { try { localStorage.removeItem(LEASE); } catch { /* ignore */ } }
    await voice.leave();
}

/** A fresh load: rejoin a recent call this browser (or, when quiet, another device) left running. */
async function recover() {
    bindOnce();
    if (session.value || !hasStorage() || !leaseFree()) return;
    let record = readJson(STORE);
    if (!record) {
        try {
            const r = await fetch('/messenger/state', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            const call = r.ok ? (await r.json())?.state?.call : null;
            // The server copy may belong to a device still on the call: use it only after it went quiet.
            if (call?.descriptor && Date.now() - (call.beat || 0) > OTHER_DEVICE_QUIET_MS) record = call;
        } catch { /* no server copy */ }
    }
    if (!record?.descriptor || Date.now() - (record.beat || 0) > RECOVER_WINDOW_MS) return;
    if (session.value || !leaseFree()) return;
    takeLease();
    session.value = { ...record.descriptor };
    media = { mic: !!record.descriptor.mic, cam: !!record.descriptor.cam, screen: !!record.descriptor.screen };
    phase.value = 'active';
    recovering.value = true;
    rejoining = true;
    await afterLoad(); // do not compete with the page's own load for the first seconds
    await attempt();
}

/**
 * Work row W-1119: the record of the call's room ({ kind, id }), told by the transcript panel of the room page. The call
 * keeps it, so the words of the person reach the transcript and the captions from every page and after a reload
 * (lib/callSpeech.js).
 */
function setTranscript(room, record) {
    const d = session.value;
    if (!d || d.room !== room || (d.transcript?.kind === record.kind && d.transcript?.id === record.id)) return;
    session.value = { ...d, transcript: { kind: record.kind, id: record.id } };
    persist();
}

const peopleCount = computed(() => voice.participants.value.length);

export function useCall() {
    return { session, phase, recovering, shownHere, shareLost, voice, peopleCount, startCall, askBeforeEntry, endCall, recover, setTranscript, clearShareLost: () => { shareLost.value = false; }, isFor: (room) => session.value?.room === room };
}

export default useCall;
