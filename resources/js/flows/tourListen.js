/**
 * Lane T1: the microphone of the grand tour. The speech service of the browser hears the viewer;
 * a whole phrase that is one of the control words (flows/tourPlayer.js, tourWord) moves the tour.
 * Nothing that is heard leaves the page, and nothing else that is heard does anything.
 *
 * createTourListener({ lang, lists, onWord, onState, service })
 *   lang     the language of the page
 *   lists    { next, back, pause, play, skip }: the words of each control, commas between them
 *   onWord   (control) => void
 *   onState  (listening) => void
 *   service  the speech class (a test passes one); default: the browser's
 * Answers { supported, start(), stop() }. The browser ends a listening after a pause; it starts
 * again while the microphone is on. A browser that refuses the microphone turns it off.
 */
import { tourWord } from './tourPlayer.js';

export function createTourListener({ lang = 'en', lists = {}, onWord = () => {}, onState = () => {}, service } = {}) {
    const Service = service || (typeof window !== 'undefined' ? window.SpeechRecognition || window.webkitSpeechRecognition : null) || null;
    let on = false;
    let rec = null;

    function end() {
        on = false;
        const r = rec;
        rec = null;
        try { r?.stop(); } catch { /* it had stopped */ }
        onState(false);
    }
    function begin() {
        rec = new Service();
        rec.lang = lang;
        rec.continuous = true;
        rec.interimResults = false;
        rec.onresult = (e) => {
            const last = e.results?.[e.results.length - 1];
            const word = tourWord(last?.[0]?.transcript, lists);
            if (word) onWord(word);
        };
        rec.onerror = (e) => { if (e?.error === 'not-allowed' || e?.error === 'service-not-allowed') end(); };
        rec.onend = () => {
            if (!on) return;
            try { begin(); } catch { end(); }
        };
        rec.start();
    }

    return {
        supported: Boolean(Service),
        start() {
            if (!Service || on) return on;
            on = true;
            try { begin(); } catch { end(); return false; }
            onState(true);
            return true;
        },
        stop: end,
    };
}
