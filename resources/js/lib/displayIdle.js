/* The idle timer of a shared display, and the keys of its PIN pad. No imports: plain functions,
   so they run the same in the browser and in a test. */

/* What counts as a person using the display. */
export const IDLE_EVENTS = ['pointerdown', 'pointermove', 'keydown', 'wheel', 'touchstart'];

/**
 * Watches for no use. `minutes` is the wait. Call touch() on every use. When the wait passes with
 * no use, onIdle runs once. While playing() is true (a film or a call is on), the wait does not run.
 * A wait of zero or less means the timer is off.
 */
export function idleWatch({ minutes, onIdle, playing = () => false, now = () => Date.now(), every = 15000, setTimer = setInterval, clearTimer = clearInterval }) {
    const limit = Number(minutes) * 60000;
    if (!(limit > 0)) return { touch() {}, stop() {}, check() {}, on: false };
    let last = now(), done = false, id = null;
    const stop = () => { if (id !== null) clearTimer(id); id = null; };
    const check = () => {
        if (done) return;
        if (playing()) { last = now(); return; }
        if (now() - last >= limit) { done = true; stop(); onIdle(); }
    };
    id = setTimer(check, Math.min(every, limit));
    return { touch() { last = now(); }, stop, check, on: true };
}

/* True while a video or a sound plays on the page. */
export function mediaPlaying(doc) {
    return [...doc.querySelectorAll('video, audio')].some(m => !m.paused && !m.ended);
}

/**
 * One key on the PIN pad or the remote. Returns the new PIN and what to do next:
 * "send" to unlock, "back" to leave the pad, or null. A PIN is 4 to 8 digits.
 */
export function pinKey(pin, key) {
    if (/^[0-9]$/.test(key)) return { pin: (pin + key).slice(0, 8), action: null, used: true };
    if (key === 'Backspace' || key === 'Delete') return { pin: pin.slice(0, -1), action: pin === '' && key === 'Backspace' ? 'back' : null, used: true };
    if (key === 'Enter') return { pin, action: pin.length >= 4 ? 'send' : null, used: pin.length >= 4 };
    if (key === 'Escape' || key === 'BrowserBack' || key === 'GoBack') return { pin: '', action: 'back', used: true };
    return { pin, action: null, used: false };
}
