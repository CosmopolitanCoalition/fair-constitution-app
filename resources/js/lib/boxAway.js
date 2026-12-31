/**
 * The box gave no page: its app starts again (502, 503, 504, or the same from a tunnel), or it failed (500).
 * Inertia shows such an answer as a window over the page, with the raw text of the web server in it, and
 * the window stays until a person closes it. This module takes that answer and keeps one plain fact:
 *   wait    a page was asked for and the box is away. The box is asked every 3 seconds. The page opens
 *           by itself when the box answers.
 *   back    something was sent and the box was away. The box answers again. Nothing is sent a second time
 *           by itself, because the first send may have arrived.
 *   failed  the box is there and the page still fails, or the app failed. A person can close this.
 */
const AWAY = [502, 503, 504, 520, 521, 522, 523, 524, 530];
const AGAIN_MS = 60000;

export const isAway = (status) => AWAY.includes(Number(status));

export function createBoxAway(notify, { ask, open, wait = (fn, ms) => setTimeout(fn, ms), now = () => Date.now(), everyMs = 3000 } = {}) {
    let turn = 0;
    let last = { url: null, at: 0 };
    let state = null;
    const show = (value) => { state = value; notify(value); };

    async function look(mine, url, read) {
        if (mine !== turn) return;
        let there = false;
        try { there = await ask(); } catch { /* the box is still away */ }
        if (mine !== turn) return;
        if (!there) { wait(() => look(mine, url, read), everyMs); return; }
        if (!read) { show('back'); return; }
        last = { url, at: now() };
        show(null);
        open(url);
    }

    return {
        state: () => state,
        /** Takes one answer that is no page. True when it is shown here, so that no window opens. */
        take({ status, method = 'get', url = '', prefetch = false }) {
            const code = Number(status);
            if (code < 500) return false;
            if (prefetch) return true;
            const mine = ++turn;
            const read = String(method).toLowerCase() === 'get';
            const second = read && last.url === url && now() - last.at < AGAIN_MS;
            if (!isAway(code) || second) { show('failed'); return true; }
            show('wait');
            wait(() => look(mine, url, read), everyMs);
            return true;
        },
        close() { turn += 1; show(null); },
    };
}
