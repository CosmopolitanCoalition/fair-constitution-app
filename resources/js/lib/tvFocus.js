/**
 * Lane A0: TV focus for every page, with or without the shell.
 *
 * When the root carries data-screen="tv", the arrow keys move the focus to the nearest focusable
 * control in that direction and Enter activates it. Back and Escape close the open layer or go back.
 * The work is done by the one spatial engine in lib/tvInput.js (tvKeydown). This file only binds it
 * once, on the window, and reads the screen class from the root on each key, so a page that changes
 * the class needs no new binding.
 *
 * The shell's TvInputHost binds the same engine. Both may run: the engine leaves a key that was
 * already handled (defaultPrevented) alone, so a key never moves the focus twice.
 */
import { tvKeydown } from './tvInput.js';

let bound = false;

/** True when the root says this is a TV screen. */
export function tvFocusOn(doc = globalThis.document) {
    return doc?.documentElement?.dataset?.screen === 'tv';
}

/** One key press. Exported for tests. Returns what tvKeydown did, or null off a TV screen. */
export function tvFocusKey(e, doc = globalThis.document, win = globalThis.window) {
    if (!tvFocusOn(doc)) return null;
    return tvKeydown(e, { mode: 'tv', doc, win });
}

/** Bind once. Safe to call from every entry point. */
export function startTvFocus(win = globalThis.window) {
    if (bound || !win?.addEventListener) return;
    bound = true;
    win.addEventListener('keydown', (e) => tvFocusKey(e, win.document, win));
}
