/* TV remote on a paired display (kiosk). The one owner of the arrow keys is the spatial engine in
   lib/tvInput.js: this file passes the key to it, so a paired display and the shell move the focus
   by the same rules (left and right never move down a row). Players and the question card keep
   their own keys. Backspace goes back here, as a remote with no Back key sends it.

   A form control passes its remote keys to the engine too (the operator's report from a box
   display, 2026-12-20: the focus reached a text box and could not leave it). The arrows move on
   from a field, OK opens the on-screen keyboard for a text field, and Back closes it. Backspace in
   a field stays a typing key. */
import { tvKeydown } from './tvInput.js';

export function remoteKeys(e, doc = globalThis.document, win = globalThis.window) {
    if (!e || e.defaultPrevented || e.ctrlKey || e.altKey || e.metaKey) return null;
    const from = doc.activeElement;
    if (from?.closest?.('[data-jarvis-card], video, audio, [contenteditable="true"]')) return null;
    if (doc.querySelector('[data-jarvis-card]') && from === doc.body) return null;
    if (e.key === 'Backspace') {
        if (from?.closest?.('input, textarea, select')) return null;
        e.preventDefault();
        win.history.back();
        return 'back';
    }
    return tvKeydown(e, { mode: 'tv', doc, win });
}
