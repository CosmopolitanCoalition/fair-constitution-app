/**
 * Lane S1: the sound of the first start. Nothing here is recorded speech.
 *
 *   chime(), blip(), ambient on/off   made in the browser (Web Audio), as in the approved design
 *   speak(text)                       the box's own local voice: POST /api/flows/<id>/speak returns a WAV
 *                                     made by the box's speech service, in the voice of the language
 *                                     of the screens (W-0839, LanguageVoices on the server). A box whose
 *                                     speech service does not answer (5xx, no network) or a language the box
 *                                     has no voice for (409, no_voice): the browser's own speech, and
 *                                     watchNoVoice tells the page so it says so in plain words. A service
 *                                     that did not answer is asked again after RETRY_MS, so one missed
 *                                     answer never silences the rest of a tour (W-1024). Sound off or voice
 *                                     off: nothing.
 *   hear(voice, tempo)                the voice sample of the voice step: POST /settings/voice-sounds/hear
 *                                     for a signed-in person, POST /api/flows/<id>/speak {sample} before.
 *
 * The browser starts audio only after a touch or a key, so the flow starts all sound at "Tap to begin".
 */
import { csrfHeaders } from '../lib/csrf.js';

let ac = null;
let amb = null;
let current = null; // the playing Audio element of the box voice
/** W-1024: after the speech service did not answer, the next lines go to the browser voice for this long. */
export const RETRY_MS = 20000;
let boxVoiceBackAt = 0; // the clock time from which the box voice is asked again
let toldDown = false; // the page shows that the box voice does not answer
let onState = () => {};
let onNoVoice = () => {};
/** W-0839: the languages the box answered it has no voice for, with its plain line. */
const noVoice = new Map();

/** state: 'speaking' | 'idle'. The page moves the orb with it. */
export function watchSpeech(fn) {
    onState = typeof fn === 'function' ? fn : () => {};
}

let unlockedOnce = false;

/**
 * W-0839: fn(lang, message) runs once per language the box has no voice for. W-1024: it also runs when
 * the speech service does not answer, and with an empty message when it answers again.
 */
export function watchNoVoice(fn) {
    onNoVoice = typeof fn === 'function' ? fn : () => {};
}

/** The language code of a locale, as the server reads it: 'pt-BR' is 'pt', 'zh-Hans' stays itself. */
export function langCode(lang) {
    const l = String(lang || 'en').trim();
    if (/^zh/i.test(l)) return 'zh-Hans';
    return (l.split(/[-_]/)[0] || 'en').toLowerCase();
}

/** True once unlockAudio() ran on this page load: the viewer has touched the page, so sound may play (lane T1). */
export function unlocked() {
    return unlockedOnce;
}

/** Call inside the tap or key handler: the browser allows audio from then on. */
export function unlockAudio() {
    unlockedOnce = true;
    if (!ac) {
        const AC = globalThis.AudioContext || globalThis.webkitAudioContext;
        if (AC) {
            try { ac = new AC(); } catch { ac = null; }
        }
    }
    if (ac && ac.state === 'suspended') ac.resume().catch(() => {});
}

export function chime() {
    if (!ac) return;
    const t = ac.currentTime + 0.05;
    const out = ac.createGain(); out.gain.value = 0.2; out.connect(ac.destination);
    const dl = ac.createDelay(1); dl.delayTime.value = 0.3;
    const fb = ac.createGain(); fb.gain.value = 0.3;
    const lp = ac.createBiquadFilter(); lp.type = 'lowpass'; lp.frequency.value = 2400;
    const wet = ac.createGain(); wet.gain.value = 0.45;
    out.connect(dl); dl.connect(lp); lp.connect(fb); fb.connect(dl); lp.connect(wet); wet.connect(ac.destination);
    [523.25, 659.25, 783.99, 1046.5].forEach((f, i) => {
        const s = t + i * 0.15;
        const o = ac.createOscillator(); o.type = 'sine'; o.frequency.value = f;
        const o2 = ac.createOscillator(); o2.type = 'sine'; o2.frequency.value = f * 2;
        const g = ac.createGain(); g.gain.setValueAtTime(0.0001, s); g.gain.linearRampToValueAtTime(0.5, s + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, s + 1.9);
        const g2 = ac.createGain(); g2.gain.value = 0.12;
        o.connect(g); o2.connect(g2); g2.connect(g); g.connect(out);
        o.start(s); o2.start(s); o.stop(s + 2); o2.stop(s + 2);
    });
}

export function blip() {
    if (!ac) return;
    const t = ac.currentTime;
    const o = ac.createOscillator(); o.type = 'sine';
    o.frequency.setValueAtTime(880, t); o.frequency.exponentialRampToValueAtTime(1320, t + 0.06);
    const g = ac.createGain(); g.gain.setValueAtTime(0.0001, t); g.gain.linearRampToValueAtTime(0.04, t + 0.01); g.gain.exponentialRampToValueAtTime(0.0001, t + 0.15);
    o.connect(g); g.connect(ac.destination); o.start(t); o.stop(t + 0.2);
}

export function ambientStart() {
    if (!ac || amb) return;
    const t = ac.currentTime;
    const master = ac.createGain(); master.gain.setValueAtTime(0.0001, t); master.gain.linearRampToValueAtTime(0.05, t + 3);
    const lp = ac.createBiquadFilter(); lp.type = 'lowpass'; lp.frequency.value = 1000; lp.Q.value = 0.4;
    lp.connect(master); master.connect(ac.destination);
    const nodes = [];
    [130.81, 196.0, 261.63, 329.63, 392.0].forEach((f, i) => {
        const o = ac.createOscillator(); o.type = i % 2 ? 'sine' : 'triangle'; o.frequency.value = f; o.detune.value = i % 2 ? 5 : -5;
        const g = ac.createGain(); g.gain.value = 0.2 / Math.sqrt(i + 1);
        const l = ac.createOscillator(); l.frequency.value = 0.06 + i * 0.03;
        const lg = ac.createGain(); lg.gain.value = 0.07;
        l.connect(lg); lg.connect(g.gain); o.connect(g); g.connect(lp);
        o.start(t); l.start(t); nodes.push(o, l);
    });
    amb = { master, nodes };
}

export function ambientStop(fade = 1.5) {
    if (!ac || !amb) return;
    const t = ac.currentTime;
    const m = amb.master.gain;
    m.cancelScheduledValues(t); m.setValueAtTime(m.value, t); m.linearRampToValueAtTime(0.0001, t + fade);
    amb.nodes.forEach((n) => { try { n.stop(t + fade + 0.1); } catch { /* already stopped */ } });
    amb = null;
}

/** Stops any speech now, and the speech that is on its way. */
export function hush() {
    ticket++;
    if (current) {
        try { current.pause(); } catch { /* none */ }
        if (current.src) URL.revokeObjectURL(current.src);
        current = null;
    }
    try { globalThis.speechSynthesis?.cancel(); } catch { /* none */ }
    onState('idle');
}

/** Stops everything: speech, music. */
export function silence() {
    hush();
    ambientStop(0.3);
}

function playWav(blob, { tempo = 1, volume = 100 } = {}, more = null) {
    const url = URL.createObjectURL(blob);
    const audio = new Audio(url);
    audio.playbackRate = tempo > 0 ? tempo : 1;
    audio.preservesPitch = true;
    audio.volume = Math.max(0, Math.min(1, volume / 100));
    current = audio;
    audio.onplay = () => onState('speaking');
    audio.onended = audio.onerror = () => {
        if (current !== audio) return;
        current = null;
        URL.revokeObjectURL(url);
        // A line in more than one piece is one line: the voice speaks until its last piece is said.
        if (more) more(); else onState('idle');
    };
    return audio.play();
}

function browserSpeak(text, { lang = 'en', tempo = 1, volume = 100 } = {}) {
    const synth = globalThis.speechSynthesis;
    if (!synth || typeof globalThis.SpeechSynthesisUtterance !== 'function') return;
    const u = new globalThis.SpeechSynthesisUtterance(text);
    u.lang = lang;
    u.rate = tempo;
    u.volume = Math.max(0, Math.min(1, volume / 100));
    u.onstart = () => onState('speaking');
    u.onend = u.onerror = () => onState('idle');
    setTimeout(() => { try { synth.speak(u); } catch { /* no voice */ } }, 60);
}

class NoVoice extends Error {
    constructor(message) { super(message || 'no voice'); this.noVoice = true; }
}

async function postWav(url, body) {
    const r = await fetch(url, {
        method: 'POST', credentials: 'same-origin',
        headers: { Accept: 'audio/wav', 'Content-Type': 'application/json', ...csrfHeaders() },
        body: JSON.stringify(body),
    });
    if (r.status === 204) throw Object.assign(new Error('a newer line came first'), { dropped: true });
    if (r.status === 409) {
        let d = {};
        try { d = await r.json(); } catch { d = {}; }
        if (d && d.no_voice) throw new NoVoice(d.message);
    }
    if (!r.ok) {
        const e = new Error('speech ' + r.status);
        // The service is down only when the server says so (5xx). A line it refused (4xx) says nothing about the next line.
        e.down = r.status >= 500;
        if (e.down) { try { e.plain = (await r.json()).message; } catch { /* no plain line */ } }
        throw e;
    }
    return r.blob();
}

/**
 * W-0839: true while the box voice may say text in this language. Every language is asked of the
 * box once; a language the box answered it has no voice for goes to the browser's voice from then on.
 */
export function boxSpeaks(lang) {
    return !noVoice.has(langCode(lang));
}

/** The speak address of the first start (lane GF7: the flow API). A flow page passes its own. */
const SPEAK_URL = '/api/flows/first-start/speak';

let ticket = 0;
let asked = 0; // the line the box makes the sound of now

/**
 * W-1024: true while the box still makes the sound of the last line. The first line after a start of the box
 * waits for the voice model (12 s on a slow disk); the tour waits for it and does not go on over it.
 */
export function speechComing() {
    return asked !== 0 && asked === ticket;
}

/** The longest text of one call to the box (App\Services\Flows\FlowSpeech::MAX_TEXT). */
export const MAX_PIECE = 400;

/** W-1024: a long line in pieces the box takes, cut after a sentence, or else at a space. */
export function pieces(text, max = MAX_PIECE) {
    const out = [];
    let rest = String(text || '').trim();
    while (rest.length > max) {
        const head = rest.slice(0, max);
        const ends = [...head.matchAll(/[.!?…](?=\s)|[。！？।؟۔]/gu)];
        const last = ends.length ? ends[ends.length - 1] : null;
        const at = last ? last.index + last[0].length : head.lastIndexOf(' ') > 0 ? head.lastIndexOf(' ') : max;
        out.push(rest.slice(0, at).trim());
        rest = rest.slice(at).trim();
    }
    if (rest) out.push(rest);
    return out;
}

/**
 * Says one caption. opts: { lang, voice, tempo, volume, url }. Each call stops the one before.
 * Never throws: a failure leaves the caption on screen.
 */
export async function speak(text, opts = {}) {
    hush();
    if (!text) return;
    const mine = ++ticket;
    if (Date.now() >= boxVoiceBackAt && boxSpeaks(opts.lang)) {
        asked = mine;
        try {
            // Lane GF1: a guided flow passes its own speak address (/api/flows/<id>/speak).
            // W-0839: the language of the screens picks the box voice of that language.
            const parts = pieces(text);
            const wav = (part) => postWav(opts.url || SPEAK_URL, { text: part, voice: opts.voice || null, lang: langCode(opts.lang) });
            const blob = await wav(parts[0]);
            if (toldDown) {
                toldDown = false;
                try { onNoVoice(langCode(opts.lang), ''); } catch { /* the page keeps going */ }
            }
            if (mine !== ticket) return; // a newer caption came first
            // The next piece is asked for while the one before it plays.
            const from = (i, sound) => {
                const next = i + 1 < parts.length ? wav(parts[i + 1]) : null;
                next?.catch(() => {});
                return playWav(sound, opts, next && (async () => {
                    try {
                        const b = await next;
                        if (mine === ticket) await from(i + 1, b);
                    } catch {
                        if (mine === ticket) browserSpeak(parts.slice(i + 1).join(' '), opts);
                    }
                }));
            };
            await from(0, blob);
            return;
        } catch (e) {
            if (e?.dropped) return;
            if (e && e.noVoice) {
                // No box voice for this language: say so once, then the browser voice reads.
                const code = langCode(opts.lang);
                noVoice.set(code, e.message);
                try { onNoVoice(code, e.message); } catch { /* the page keeps going */ }
            } else if (e?.down || e instanceof TypeError) {
                // No answer from the speech service (or no network): the browser voice reads until the next try.
                boxVoiceBackAt = Date.now() + RETRY_MS;
                if (e.plain && !toldDown) {
                    toldDown = true;
                    try { onNoVoice(langCode(opts.lang), e.plain); } catch { /* the page keeps going */ }
                }
            }
            if (mine !== ticket) return;
        } finally {
            if (asked === mine) asked = 0;
        }
    }
    browserSpeak(text, opts);
}

/** The voice sample, in a chosen voice and tempo. */
export async function hear(voice, { tempo = 1, volume = 100, signedIn = false, lang = 'en', fallbackText = '', url = SPEAK_URL } = {}) {
    hush();
    const mine = ++ticket;
    try {
        const blob = signedIn
            ? await postWav('/settings/voice-sounds/hear', { voice: voice || null })
            : await postWav(url, { sample: true, voice: voice || null });
        if (mine === ticket) await playWav(blob, { tempo, volume });
    } catch {
        if (mine === ticket && fallbackText) browserSpeak(fallbackText, { lang, tempo, volume });
    }
}
