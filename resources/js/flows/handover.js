/**
 * The first start goes on, on a phone (App\Services\Flows\BoxClaim has the rules). The address in the QR
 * code has the hand-over code after the #: a browser does not send that part, so no log has the code.
 *
 * Kept free of Vue and of the DOM, so it is tested on its own (tests/js/flowHandover.test.mjs).
 */

/** The code of an address, or null. Small letters, spaces and lines in a typed code are fine. */
export function codeOf(hash) {
    let text = String(hash || '').replace(/^#/, '');
    try { text = decodeURIComponent(text); } catch { /* not encoded */ }
    text = text.replace(/[\s-]/g, '').toUpperCase();
    return /^[A-Z0-9]{8}$/.test(text) ? text : null;
}

/** True when this screen offers the phone. The box's own screen (localhost) always does; a phone and a car do not. */
export function offersPhone(deviceMode, hostname = '') {
    return ['localhost', '127.0.0.1', '[::1]'].includes(hostname) || !['phone', 'car'].includes(deviceMode);
}

/**
 * Keeps a working code on the screen.
 *   ask      () => { url, seconds }   a new code, or url null when this screen may not offer one
 *   onUrl    (url | null)
 *   now      () => milliseconds
 * check() asks when it is time: one minute before the code ends, 60 seconds after "no code", 15
 * seconds after a failure. The caller calls it every few seconds, so a screen that slept asks at once.
 */
export function createOffer({ ask, onUrl, now = () => Date.now() }) {
    let due = 0;
    let ends = 0;
    let asking = false;
    return {
        async check() {
            if (asking || now() < due) return;
            asking = true;
            try {
                const r = await ask();
                const seconds = Number(r?.seconds) || 0;
                ends = r?.url ? now() + seconds * 1000 : 0;
                due = r?.url ? now() + Math.max(30, seconds - 60) * 1000 : now() + 60000;
                onUrl(r?.url || null);
            } catch {
                due = now() + 15000;
                // A code that still works stays on the screen.
                if (now() >= ends) onUrl(null);
            } finally {
                asking = false;
            }
        },
    };
}
