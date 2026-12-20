/**
 * Dictation into a text field (work row W-0905).
 *
 * A person presses the microphone beside a field and speaks. The words are added after the text
 * the field already holds. Nothing is sent to the node by this file: the browser's own speech
 * recognition writes the words, the same service the assistant drawer uses.
 *
 * A browser with no speech recognition offers no microphone (dictationCtor gives null).
 */

/** The speech recognition class of this browser, or null. */
export function dictationCtor(win = typeof window !== 'undefined' ? window : null) {
    return win ? (win.SpeechRecognition || win.webkitSpeechRecognition || null) : null;
}

/** The text of a field after the heard words are added to it. Pure. */
export function appendDictated(before, heard) {
    const base = String(before ?? '');
    const words = String(heard ?? '').replace(/\s+/g, ' ').trim();
    if (!words) return base;
    if (!base) return words;
    return base + (/\s$/.test(base) ? '' : ' ') + words;
}

/**
 * One dictation. `start(before)` listens and calls `onText(text)` with the whole new text of the
 * field each time words are heard. `stop()` ends it. `onState(listening)` tells the button.
 * A dictation that ends on its own (silence) is started again until `stop()` is called, so a
 * long text (a bill) is spoken in one go. A refused microphone ends it.
 */
export function createDictation({ ctor = dictationCtor(), lang = '', onText = () => {}, onState = () => {} } = {}) {
    let recognizer = null;
    let wanted = false;
    let base = '';
    let current = '';

    function listen() {
        recognizer = new ctor();
        recognizer.lang = lang || 'en-US';
        recognizer.interimResults = true;
        recognizer.continuous = true;
        recognizer.onresult = (e) => {
            const heard = Array.from(e.results).map((r) => r[0].transcript).join(' ');
            current = appendDictated(base, heard);
            onText(current);
        };
        recognizer.onerror = (e) => {
            if (['not-allowed', 'service-not-allowed', 'audio-capture'].includes(e?.error)) wanted = false;
        };
        recognizer.onend = () => {
            recognizer = null;
            if (!wanted) return onState(false);
            // The words so far stay. The next words are added after them.
            base = current;
            try { listen(); } catch { wanted = false; onState(false); }
        };
        recognizer.start();
    }

    return {
        start(before = '') {
            if (!ctor || wanted) return false;
            base = String(before ?? '');
            current = base;
            wanted = true;
            try { listen(); } catch { wanted = false; return false; }
            onState(true);
            return true;
        },
        stop() {
            wanted = false;
            const live = recognizer;
            try { live?.stop(); } catch { /* already stopped */ }
            // A live recognizer tells the button when it has ended. With none, the button is told here.
            if (!live) onState(false);
        },
        get listening() { return wanted; },
    };
}
