/**
 * Lane S1: the sound of the first start. Nothing here is recorded speech.
 *
 *   chime(), blip(), ambient on/off   made in the browser (Web Audio), as in the approved design
 *   speak(text)                       the box's own local voice: POST /api/flows/<id>/speak returns a WAV
 *                                     made by the box's speech service. A box with no speech service
 *                                     (503) or a language the box voice does not speak: the browser's
 *                                     own speech. Sound off or voice off: nothing.
 *   hear(voice, tempo)                the voice sample of the voice step: POST /settings/voice-sounds/hear
 *                                     for a signed-in person, POST /api/flows/<id>/speak {sample} before.
 *
 * The browser starts audio only after a touch or a key, so the flow starts all sound at "Tap to begin".
 */
import { csrfHeaders } from '../lib/csrf.js';

let ac = null;
let amb = null;
let current = null; // the playing Audio element of the box voice
let boxVoiceWorks = true;
let onState = () => {};

/** state: 'speaking' | 'idle'. The page moves the orb with it. */
export function watchSpeech(fn) {
    onState = typeof fn === 'function' ? fn : () => {};
}

let unlockedOnce = false;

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

/** Stops any speech now. */
export function hush() {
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

function playWav(blob, { tempo = 1, volume = 100 } = {}) {
    const url = URL.createObjectURL(blob);
    const audio = new Audio(url);
    audio.playbackRate = tempo > 0 ? tempo : 1;
    audio.preservesPitch = true;
    audio.volume = Math.max(0, Math.min(1, volume / 100));
    current = audio;
    audio.onplay = () => onState('speaking');
    audio.onended = audio.onerror = () => {
        if (current === audio) { current = null; URL.revokeObjectURL(url); onState('idle'); }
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

async function postWav(url, body) {
    const r = await fetch(url, {
        method: 'POST', credentials: 'same-origin',
        headers: { Accept: 'audio/wav', 'Content-Type': 'application/json', ...csrfHeaders() },
        body: JSON.stringify(body),
    });
    if (!r.ok) throw new Error('speech ' + r.status);
    return r.blob();
}

/** True when the box voice (English Piper voices) can say text in this language. */
export function boxSpeaks(lang) {
    return /^en\b/i.test(String(lang || 'en'));
}

/** The speak address of the first start (lane GF7: the flow API). A flow page passes its own. */
const SPEAK_URL = '/api/flows/first-start/speak';

let ticket = 0;

/**
 * Says one caption. opts: { lang, voice, tempo, volume, url }. Each call stops the one before.
 * Never throws: a failure leaves the caption on screen.
 */
export async function speak(text, opts = {}) {
    hush();
    if (!text) return;
    const mine = ++ticket;
    if (boxVoiceWorks && boxSpeaks(opts.lang)) {
        try {
            // Lane GF1: a guided flow passes its own speak address (/api/flows/<id>/speak).
            const blob = await postWav(opts.url || SPEAK_URL, { text, voice: opts.voice || null });
            if (mine !== ticket) return; // a newer caption came first
            await playWav(blob, opts);
            return;
        } catch {
            boxVoiceWorks = false; // no speech service on this box: the browser voice from now on
            if (mine !== ticket) return;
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
