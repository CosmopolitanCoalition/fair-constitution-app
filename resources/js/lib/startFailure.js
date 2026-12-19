/* The page that shows when the app could not start (lane E1): the code of the page did not load,
   so no part of the shell is there and no key is heard. A person with only a remote was held on it.
   This draws the notice with three controls: Go back (focused), Home and Refresh. Back and Escape
   go back. Left and right move between the three controls. */
import { goBack } from './tvInput.js';

const BACK_KEYS = ['Escape', 'BrowserBack', 'GoBack'];
const BACK_CODES = [461, 10009];

/**
 * `notice` is the element that held the loading words. `words` holds failed, back, home and refresh.
 * Returns the three controls, or null when there is no notice.
 */
export function showStartFailure(notice, words, doc = globalThis.document, win = globalThis.window) {
    if (!notice || !doc || !win) return null;
    notice.textContent = words.failed;
    const back = doc.createElement('button');
    back.type = 'button';
    back.textContent = words.back;
    // The app's styles may not be there: the control is set out here.
    back.style.cssText = 'margin-inline-start:.75rem;font:inherit;padding:.2rem .6rem;';
    back.addEventListener('click', () => goBack(win));
    const home = doc.createElement('a');
    home.href = '/';
    home.textContent = words.home;
    const retry = doc.createElement('a');
    retry.href = win.location.href;
    retry.textContent = words.refresh;
    const controls = [back, home, retry];
    notice.append(...controls);
    notice.setAttribute('role', 'alert');
    notice.dataset.startFailed = '1';
    win.addEventListener('keydown', (e) => {
        if (e.defaultPrevented || e.ctrlKey || e.altKey || e.metaKey) return;
        if (BACK_KEYS.includes(e.key) || BACK_CODES.includes(e.keyCode)) {
            e.preventDefault();
            goBack(win);
            return;
        }
        const step = { ArrowLeft: -1, ArrowUp: -1, ArrowRight: 1, ArrowDown: 1 }[e.key];
        if (!step) return;
        e.preventDefault();
        const at = controls.indexOf(doc.activeElement);
        controls[Math.max(0, Math.min(controls.length - 1, at < 0 ? 0 : at + step))].focus();
    });
    back.focus();
    return { back, home, retry };
}
