/* TV remote: the arrows move to the nearest control in that direction, Back goes back.
   Typing fields, players and the question card keep their own keys. */
const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])';
const DIRS = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] };

const centre = r => [r.left + r.width / 2, r.top + r.height / 2];

export function remoteKeys(e) {
    if (e.defaultPrevented || e.ctrlKey || e.altKey || e.metaKey) return;
    const from = document.activeElement;
    if (from?.closest?.('[data-jarvis-card], input, textarea, select, video, audio, [contenteditable="true"]')) return;
    if (document.querySelector('[data-jarvis-card]') && from === document.body) return;
    if (e.key === 'BrowserBack' || e.key === 'GoBack' || e.key === 'Backspace') {
        e.preventDefault();
        window.history.back();
        return;
    }
    const dir = DIRS[e.key];
    if (!dir) return;
    const all = [...document.querySelectorAll(FOCUSABLE)].filter(el => el.offsetParent !== null || el.getClientRects().length);
    if (!from || from === document.body) {
        e.preventDefault();
        all.find(el => el.getBoundingClientRect().bottom > 0)?.focus();
        return;
    }
    const [x, y] = centre(from.getBoundingClientRect());
    let best = null, bestScore = Infinity;
    for (const el of all) {
        if (el === from) continue;
        const [x2, y2] = centre(el.getBoundingClientRect());
        const along = (x2 - x) * dir[0] + (y2 - y) * dir[1];
        if (along <= 4) continue;
        const across = Math.abs(dir[0] ? y2 - y : x2 - x);
        const score = along + across * 3;
        if (score < bestScore) { best = el; bestScore = score; }
    }
    if (best) {
        e.preventDefault();
        best.focus();
        best.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }
}
