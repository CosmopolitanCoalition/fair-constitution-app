/* THE POINTER AND THE REMOTE. A box screen is driven by the arrows, OK and Back of a remote. The
   mouse pointer then only covers the page. One of those keys hides it. A press, or a move of the
   pointer to another place, shows it again. The rule that hides it is in css/cga/appearance.css.

   It does not ask for TV mode: a box screen that reports a mouse is detected as a desktop. */

const HIDE_KEYS = ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Enter', 'Escape', 'BrowserBack', 'GoBack'];
/* Back on a webOS remote and on a Tizen remote. They send a number and no key name. */
const BACK_CODES = [461, 10009];

/** True for a key of a remote: an arrow, OK or Back. */
export function hidesPointer(e) {
    return !!e && (HIDE_KEYS.includes(e.key) || BACK_CODES.includes(e.keyCode));
}

/**
 * True when the pointer is at another place of the screen than `last`. A browser also sends a move
 * when only the page scrolled under the pointer; the screen position is then the same. With no
 * earlier position the browser's own movement numbers decide.
 */
export function pointerMoved(last, e) {
    if (last) return last.x !== e.screenX || last.y !== e.screenY;
    return !!(e.movementX || e.movementY);
}

let stopCurrent = null;

/** Start listening, once for the page. Returns a function that stops it and shows the pointer. */
export function startPointerHide(win = globalThis.window) {
    if (stopCurrent) return stopCurrent;
    const root = win?.document?.documentElement;
    if (!root) return () => {};
    let last = null;
    const show = () => root.removeAttribute('data-pointer');
    const onKey = (e) => { if (hidesPointer(e)) root.setAttribute('data-pointer', 'hidden'); };
    const onPress = (e) => { last = { x: e.screenX, y: e.screenY }; show(); };
    const onMove = (e) => {
        const moved = pointerMoved(last, e);
        last = { x: e.screenX, y: e.screenY };
        if (moved) show();
    };
    // Capture: a control that stops the event does not stop this.
    const opts = { capture: true, passive: true };
    win.addEventListener('keydown', onKey, opts);
    win.addEventListener('pointerdown', onPress, opts);
    win.addEventListener('pointermove', onMove, opts);
    stopCurrent = () => {
        win.removeEventListener('keydown', onKey, opts);
        win.removeEventListener('pointerdown', onPress, opts);
        win.removeEventListener('pointermove', onMove, opts);
        show();
        stopCurrent = null;
    };
    return stopCurrent;
}
