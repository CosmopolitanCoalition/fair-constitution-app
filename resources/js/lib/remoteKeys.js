/* TV remote on a paired display (kiosk). The one owner of the arrow keys is the spatial engine in
   lib/tvInput.js: this file passes the key to it, so a paired display and the shell move the focus
   by the same rules (left and right never move down a row). Typing fields, players and the
   question card keep their own keys. Backspace goes back here, as a remote with no Back key sends it. */
import { tvKeydown } from './tvInput.js';

export function remoteKeys(e, doc = globalThis.document, win = globalThis.window) {
    if (!e || e.defaultPrevented || e.ctrlKey || e.altKey || e.metaKey) return null;
    const from = doc.activeElement;
    if (from?.closest?.('[data-jarvis-card], input, textarea, select, video, audio, [contenteditable="true"]')) return null;
    if (doc.querySelector('[data-jarvis-card]') && from === doc.body) return null;
    if (e.key === 'Backspace') {
        e.preventDefault();
        win.history.back();
        return 'back';
    }
    return tvKeydown(e, { mode: 'tv', doc, win });
}
