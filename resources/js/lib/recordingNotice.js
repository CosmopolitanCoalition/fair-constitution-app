/**
 * Work row W-1119, lane 3: everyone is told that a call is recorded.
 *
 *   In the call         a line and a spoken sentence when a recording starts and when it ends.
 *   Before the entry    a person who joins a recorded call is asked first (askEntry). The call begins only after a yes.
 *
 * The box says it in the state of the room (lib/meetingState.js). The call server says it too, to every person in the
 * call, also to a call guest and to a person of another box (useVoiceRoom roomFacts).
 * Components/Shell/RecordingNotice.vue shows it.
 */
import { shallowReactive } from 'vue';

/** The open question: the title of the call, who records, and who may watch. */
export const entry = shallowReactive({ open: false, room: null, title: '', by: null, audience: null });
let answer = null;
/** The room this person entered after the question: the notice is not said a second time. */
let accepted = null;

export function closeEntry(yes) {
    if (!entry.open) return;
    if (yes) accepted = entry.room;
    entry.open = false;
    const reply = answer;
    answer = null;
    reply?.(yes);
}

/** True when this person said yes to a recorded call of this room. It counts once. */
export function wasAccepted(room) {
    const yes = accepted !== null && accepted === room;
    if (yes) accepted = null;
    return yes;
}

const ASK_MS = 3000;

/** The state of the recording of a room before the call, or null. A box that does not answer never keeps a person out: the notice comes in the call. */
async function readRecording(d) {
    const guest = d.mode === 'guest';
    const url = guest ? '/guest-call/meeting' : '/rooms/meeting?' + new URLSearchParams({ room: d.room, ...(d.mode === 'commons' && d.jurisdictionId ? { jurisdiction_id: d.jurisdictionId } : {}) });
    const stop = typeof AbortController === 'undefined' ? null : new AbortController();
    const timer = setTimeout(() => stop?.abort(), ASK_MS);
    try {
        const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', ...(stop ? { signal: stop.signal } : {}) });
        const items = response.ok ? (await response.json())?.items : null;
        return Array.isArray(items) ? items.find((x) => x.key === 'recording') ?? null : null;
    } catch { return null; } finally { clearTimeout(timer); }
}

/** The question before the entry. Answers true to go in. A second join of the same room, for example by voice, is the yes. */
export async function askEntry(d) {
    if (entry.open) {
        const same = entry.room === d.room;
        closeEntry(same);
        if (same) return true;
    }
    const item = await readRecording(d);
    if (!item?.on || item.mine) return true;
    if (entry.open) closeEntry(false);
    Object.assign(entry, { open: true, room: d.room, title: d.title || '', by: item.by ?? null, audience: item.audience ?? null });
    return new Promise((ok) => { answer = ok; });
}

/** Two short tones, then the sentence. A browser that plays no sound shows the line only. */
export function sayAloud(text, up = true) {
    try {
        const AC = window.AudioContext || window.webkitAudioContext;
        const ac = new AC();
        (up ? [660, 880] : [880, 660]).forEach((f, i) => {
            const o = ac.createOscillator();
            const g = ac.createGain();
            const at = ac.currentTime + i * 0.18;
            o.frequency.value = f;
            g.gain.setValueAtTime(0.0001, at);
            g.gain.exponentialRampToValueAtTime(0.18, at + 0.02);
            g.gain.exponentialRampToValueAtTime(0.0001, at + 0.16);
            o.connect(g).connect(ac.destination);
            o.start(at);
            o.stop(at + 0.18);
        });
        setTimeout(() => ac.close().catch(() => {}), 900);
    } catch { /* the line on the screen stays */ }
    try {
        if (!window.speechSynthesis) return;
        const u = new SpeechSynthesisUtterance(String(text));
        u.lang = document.documentElement.lang || 'en-US';
        window.speechSynthesis.speak(u);
    } catch { /* the line on the screen stays */ }
}
