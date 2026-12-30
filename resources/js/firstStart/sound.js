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
 *                                     answer never silences the rest of a tour (W-1024). A service that is
 *                                     still starting (503, state "starting") is asked again on a timer for
 *                                     the line on the screen, until it answers. Sound off or voice off:
 *                                     nothing.
 *   hear(voice, tempo)                the voice sample of the voice step: POST /settings/voice-sounds/hear
 *                                     for a signed-in person, POST /api/flows/<id>/speak {sample} before.
 *
 * The browser starts audio only after a touch or a key, so the flow starts all sound at "Let's begin".
 */
import { csrfHeaders } from '../lib/csrf.js';

let ac = null;
let amb = null;
let current = null; // the playing Audio element of the box voice
/** W-1024: after the speech service did not answer, the next lines go to the browser voice for this long. */
export const RETRY_MS = 20000;
let boxVoiceBackAt = 0; // the clock time from which the box voice is asked again
let starting = false; // the speech service said last that it is still starting
let again = null; // the timer of the next try while it starts
let told = ''; // the language and the line the page shows about a voice that does not answer; '' when none
let utter = null; // the line the browser voice reads now
let readOut = 0; // the line the browser voice read to its end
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
    told = ''; // a new page shows no line yet
}

/** Tells the page the line about the box voice, once per line and language. An empty line takes it away. */
function tell(lang, line) {
    const key = line ? langCode(lang) + '|' + line : '';
    if (key === told) return;
    told = key;
    try { onNoVoice(langCode(lang), line); } catch { /* the page keeps going */ }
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

function stopAsking() {
    clearTimeout(again);
    again = null;
}
// A page that closes asks no more.
globalThis.addEventListener?.('pagehide', stopAsking);

function stopBrowserVoice() {
    utter = null;
    try { globalThis.speechSynthesis?.cancel(); } catch { /* none */ }
}

/** Stops any speech now, and the speech that is on its way. */
export function hush() {
    ticket++;
    stopAsking();
    if (current) {
        try { current.pause(); } catch { /* none */ }
        if (current.src) URL.revokeObjectURL(current.src);
        current = null;
    }
    stopBrowserVoice();
    onState('idle');
}

/** Stops everything: speech, music. */
export function silence() {
    hush();
    // Nobody waits for the voice now, and no try takes the line "still starting" away later.
    if (starting) tell('', '');
    ambientStop(0.3);
}

/**
 * What the player does with a volume of the settings (100 is normal). The ear hears 75 of 100 as the same, so
 * Quieter goes to about half. An audio element cannot go over 1, so Louder needs a gain after it.
 * @returns {{element: number, gain: number}}
 */
export function loudness(volume = 100) {
    const v = Number(volume) > 0 ? Number(volume) / 100 : 0;
    return v <= 1 ? { element: Math.round(v ** 2.4 * 100) / 100, gain: 1 } : { element: 1, gain: Math.round((1 + (v - 1) * 2.7) * 100) / 100 };
}

/** Louder than the recording: a gain, and a limiter after it so the voice does not crackle. */
function amplify(audio, gain) {
    if (gain <= 1 || !ac || ac.state !== 'running' || typeof ac.createMediaElementSource !== 'function') return;
    try {
        const g = ac.createGain(); g.gain.value = gain;
        const limit = ac.createDynamicsCompressor(); limit.threshold.value = -6; limit.knee.value = 6; limit.ratio.value = 12; limit.attack.value = 0.003;
        ac.createMediaElementSource(audio).connect(g); g.connect(limit); limit.connect(ac.destination);
    } catch { /* it plays at the normal volume */ }
}

function playWav(blob, { tempo = 1, volume = 100 } = {}, more = null) {
    const url = URL.createObjectURL(blob);
    const audio = new Audio(url);
    audio.playbackRate = tempo > 0 ? tempo : 1;
    audio.preservesPitch = true;
    const loud = loudness(volume);
    audio.volume = loud.element;
    amplify(audio, loud.gain);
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
    u.volume = loudness(volume).element;
    const mine = ticket;
    let begun = false;
    const done = (whole) => {
        if (utter !== u) return; // stopped: another voice speaks now
        utter = null;
        if (whole) readOut = mine;
        onState('idle');
    };
    utter = u;
    u.onstart = () => { if (utter === u) { begun = true; onState('speaking'); } };
    u.onend = () => done(begun);
    u.onerror = () => done(false);
    setTimeout(() => { if (utter === u) { try { synth.speak(u); } catch { /* no voice */ } } }, 60);
}

class NoVoice extends Error {
    constructor(message) { super(message || 'no voice'); this.noVoice = true; }
}

/** The time to the next try in ms when a 503 says the speech service is still starting; 0 for any other answer. */
export function retryAfter(d) {
    if (d?.state !== 'starting') return 0;
    const s = Number(d.retry_seconds);
    return (s >= 1 && s <= 60 ? s : 5) * 1000;
}

async function postWav(url, body) {
    const r = await fetch(url, {
        method: 'POST', credentials: 'same-origin',
        headers: { Accept: 'audio/wav', 'Content-Type': 'application/json', ...csrfHeaders() },
        body: JSON.stringify(body),
    });
    if (r.status === 204) throw Object.assign(new Error('dropped'), { dropped: true });
    if (r.status === 409) {
        let d = {};
        try { d = await r.json(); } catch { d = {}; }
        if (d && d.no_voice) throw new NoVoice(d.message);
    }
    if (!r.ok) {
        const e = new Error('speech ' + r.status);
        // The service is down only when the server says so (5xx). A line it refused (4xx) says nothing about the next line.
        e.down = r.status >= 500;
        if (e.down) {
            try {
                const d = await r.json();
                e.plain = d.message;
                e.retryMs = retryAfter(d);
            } catch { /* no plain line */ }
        }
        throw e;
    }
    return r.blob();
}

/*
 * Sounds kept on this page: the voice samples, so the same sample at another speed or volume plays at once, and
 * the lines preload() makes before they are needed.
 */
const KEEP = 12;
const made = new Map();
function wavOf(url, body) {
    const key = url + JSON.stringify(body);
    if (made.has(key)) return made.get(key);
    const p = postWav(url, body);
    made.set(key, p);
    p.catch(() => { if (made.get(key) === p) made.delete(key); });
    if (made.size > KEEP) made.delete(made.keys().next().value);
    return p;
}

/** The sound of a line: the one made ahead, else a new one. One made ahead that failed is asked for again. */
function lineOf(url, body) {
    const ahead = made.get(url + JSON.stringify(body));
    return ahead ? ahead.catch(() => postWav(url, body)) : postWav(url, body);
}

/** Makes the sound of a line ahead of its time. 'ready', 'wait' (the voice service still starts) or 'no'. Says nothing, never throws. */
export async function preload(text, opts = {}) {
    if (!text || !boxSpeaks(opts.lang)) return 'no';
    if (boxVoiceBackAt > Date.now()) return starting ? 'wait' : 'no';
    try { await wavOf(opts.url || SPEAK_URL, { text: pieces(text)[0], voice: opts.voice || null, lang: langCode(opts.lang) }); return 'ready'; } catch (e) { return e?.retryMs ? 'wait' : 'no'; }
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

/** A line as the box says it: ask() gets the sound of its first piece, play(sound) plays the whole line. */
function boxLine(text, opts, mine) {
    // W-0839: the language of the screens picks the box voice of that language.
    const parts = pieces(text);
    // Lane GF1: a guided flow passes its own speak address (/api/flows/<id>/speak).
    const wav = (part) => lineOf(opts.url || SPEAK_URL, { text: part, voice: opts.voice || null, lang: langCode(opts.lang) });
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
    return { lang: opts.lang, ask: () => wav(parts[0]), play: (sound) => from(0, sound), fallback: () => browserSpeak(text, opts) };
}

/** The box voice answered: the page takes its line away. */
function answered(lang) {
    starting = false;
    boxVoiceBackAt = 0;
    tell(lang, '');
}

/** The box voice did not answer. Keeps when it is asked again and tells the page why, when the box said why. */
function missed(e, lang) {
    starting = e?.retryMs > 0;
    if (e?.noVoice) {
        // No box voice for this language: say so once, then the browser voice reads.
        noVoice.set(langCode(lang), e.message);
        told = '';
        try { onNoVoice(langCode(lang), e.message); } catch { /* the page keeps going */ }
    } else if (e?.down || e instanceof TypeError) {
        // No answer from the speech service (or no network): the browser voice reads until the next try.
        boxVoiceBackAt = Date.now() + (e.retryMs || RETRY_MS);
        if (e.plain) tell(lang, e.plain);
    }
}

/** While the speech service starts: asks for the same line again after ms. hush() stops it. */
function askAgain(line, mine, ms) {
    stopAsking();
    again = setTimeout(async () => {
        again = null;
        let blob;
        try {
            blob = await line.ask();
        } catch (e) {
            if (mine !== ticket) return;
            const known = e?.noVoice || (e?.plain && !e.retryMs);
            if (known || e?.retryMs) missed(e, line.lang);
            // The box gave another reason: it is on the screen, and the next line asks again. An answer
            // that says nothing about the service (no network, too many calls) leaves the wait as it is.
            if (!known) askAgain(line, mine, e?.retryMs || RETRY_MS);
            return;
        }
        answered(line.lang);
        // A line the browser voice read to its end is not said twice.
        if (mine !== ticket || readOut === mine) return;
        stopBrowserVoice();
        try { await line.play(blob); } catch { if (mine === ticket) line.fallback(); }
    }, ms);
}

/**
 * Says one caption. opts: { lang, voice, tempo, volume, url }. Each call stops the one before.
 * Never throws: a failure leaves the caption on screen.
 */
export async function speak(text, opts = {}) {
    hush();
    if (!text) return;
    const mine = ++ticket;
    if (boxSpeaks(opts.lang)) {
        const line = boxLine(text, opts, mine);
        const wait = boxVoiceBackAt - Date.now();
        if (wait <= 0) {
            asked = mine;
            try {
                const blob = await line.ask();
                answered(opts.lang);
                if (mine !== ticket) return; // a newer caption came first
                await line.play(blob);
                return;
            } catch (e) {
                if (e?.dropped) return;
                missed(e, opts.lang);
                if (mine !== ticket) return;
                if (e?.retryMs) askAgain(line, mine, e.retryMs);
            } finally {
                if (asked === mine) asked = 0;
            }
        } else if (starting) {
            askAgain(line, mine, wait);
        }
    }
    browserSpeak(text, opts);
}

/** The voice sample, in a chosen voice and tempo. A box voice that does not answer is told as in speak(). */
export async function hear(voice, { tempo = 1, volume = 100, signedIn = false, lang = 'en', fallbackText = '', url = SPEAK_URL } = {}) {
    hush();
    const mine = ++ticket;
    const fallback = () => { if (fallbackText) browserSpeak(fallbackText, { lang, tempo, volume }); };
    const line = {
        lang, fallback, play: (sound) => playWav(sound, { tempo, volume }),
        ask: () => (signedIn
            ? wavOf('/settings/voice-sounds/hear', { voice: voice || null })
            : wavOf(url, { sample: true, voice: voice || null, lang: langCode(lang) })),
    };
    try {
        const blob = await line.ask();
        answered(lang);
        if (mine === ticket) await line.play(blob);
    } catch (e) {
        if (e?.retryMs) missed(e, lang);
        else if (e?.plain) tell(lang, e.plain); // one voice failed: the captions still ask the box
        if (mine !== ticket) return;
        if (e?.retryMs) askAgain(line, mine, e.retryMs);
        fallback();
    }
}
