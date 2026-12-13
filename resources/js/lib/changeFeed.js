/* ============================================================================
   CGA — lib/changeFeed.js
   The change feed of the signed-in person (W-0590). A save on one screen
   writes a small row on the node: a kind, an item id and an act. This file
   asks the node "what changed since number N" while the page is visible, and
   tells the page which ids changed. The page then loads those rows again.
   The feed carries ids and kinds only, never content.
   The poll slows down when nothing changes and when the node is slow
   (lib/pollBackoff.js). It stops while the page is hidden.
   ============================================================================ */

import { SLOW_MS, nextPollDelay } from './pollBackoff.js';

/** The normal wait between two reads. */
export const FEED_BASE_MS = 3000;
/** The longest wait while the node answers well, so a change shows within a few seconds. */
export const FEED_QUIET_MS = 8000;
/** A read that takes longer than this is given up. */
export const FEED_TIMEOUT_MS = 5000;

/**
 * Sorts feed rows into what a page needs.
 *
 * @param {Array<{ kind: string, id: ?string, act: string }>} rows
 * @param {boolean} all  true when the page must load its whole list
 * @returns {{ ids: string[], removed: string[], byKind: Record<string, string[]>, all: boolean }}
 */
export function summarize(rows, all = false) {
    const ids = new Set(), removed = new Set(), byKind = {};
    let whole = all;
    for (const row of rows || []) {
        if (!row || !row.kind) continue;
        byKind[row.kind] = byKind[row.kind] || [];
        // A row with no id says that many items of this kind changed at once.
        if (!row.id) { whole = true; continue; }
        if (!byKind[row.kind].includes(row.id)) byKind[row.kind].push(row.id);
        ids.add(row.id);
        if (row.act === 'removed') removed.add(row.id); else removed.delete(row.id);
    }
    return { ids: [...ids], removed: [...removed], byKind, all: whole };
}

/** One read of the feed from the node. Gives up after FEED_TIMEOUT_MS. */
export async function readChanges(since, kinds) {
    const q = new URLSearchParams();
    if (since !== null && since !== undefined) q.set('since', String(since));
    if (kinds.length) q.set('kinds', kinds.join(','));
    const stop = typeof AbortController === 'function' ? new AbortController() : null;
    const timer = stop ? setTimeout(() => stop.abort(), FEED_TIMEOUT_MS) : null;
    try {
        const response = await fetch(`/workspace/changes?${q}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: stop?.signal });
        if (!response.ok) throw new Error(String(response.status));
        return await response.json();
    } finally {
        if (timer) clearTimeout(timer);
    }
}

/**
 * The poll loop, with no tie to a browser or to Vue, so it can be tested.
 *
 * @param {object}   o
 * @param {string[]} o.kinds     the kinds this page shows: task, note, event, contact
 * @param {Function} o.onChange  called with summarize(...) when rows of those kinds arrive
 * @param {Function} o.read      (since, kinds) => Promise<{ latest, rows, more, reset }>
 * @param {Function} o.visible   () => boolean, true while the page is shown
 * @param {Function} [o.setTimer]    (fn, ms) => handle
 * @param {Function} [o.clearTimer]  (handle) => void
 * @param {Function} [o.now]         () => milliseconds
 * @param {number}   [o.baseMs]
 */
export function createChangeFeed({ kinds, onChange, read, visible, setTimer = setTimeout, clearTimer = clearTimeout, now = Date.now, baseMs = FEED_BASE_MS }) {
    const wanted = [...new Set(kinds || [])];
    let running = false, busy = false, timer = null;
    let cursor = null; // the last sequence number this page has seen; null before the first answer
    let delay = baseMs;

    function plan(ms) {
        if (timer !== null) clearTimer(timer);
        timer = null;
        if (!running || !visible()) return;
        timer = setTimer(() => { timer = null; tick(); }, ms);
    }

    async function tick() {
        if (!running || busy || !visible()) return;
        busy = true;
        const started = now();
        let ok = true, changed = false;
        try {
            const answer = await read(cursor, wanted);
            const first = cursor === null;
            const latest = Number(answer?.latest);
            if (Number.isFinite(latest)) cursor = first ? latest : Math.max(cursor, latest);
            else ok = false;
            // The first answer only sets the starting number. The page has just loaded its own data.
            if (ok && !first) {
                const rows = (answer.rows || []).filter(r => !wanted.length || wanted.includes(r.kind));
                const all = Boolean(answer.more || answer.reset);
                changed = rows.length > 0 || all;
                if (changed && running) {
                    try { onChange(summarize(rows, all)); } catch { /* a page error must not stop the feed */ }
                }
            }
        } catch {
            ok = false;
        }
        busy = false;
        const tookMs = now() - started;
        delay = nextPollDelay(baseMs, delay, { ok, changed, tookMs });
        // While the node answers well the wait stays short, so a change shows within a few seconds.
        if (ok && tookMs <= SLOW_MS) delay = Math.min(delay, Math.max(FEED_QUIET_MS, baseMs));
        plan(delay);
    }

    return {
        /** Starts the feed. It reads at once when the page is visible. */
        start() { if (running) return; running = true; delay = baseMs; plan(0); },
        /** Stops the feed and drops the waiting read. */
        stop() { running = false; if (timer !== null) clearTimer(timer); timer = null; },
        /** Call when the page is shown or hidden. Hidden: no read waits. Shown: one read at once. */
        visibilityChanged() {
            if (!running) return;
            if (!visible()) { if (timer !== null) clearTimer(timer); timer = null; return; }
            if (!busy) plan(0);
        },
        /** For tests and for a page that wants to know the state. */
        state: () => ({ running, cursor, delay, waiting: timer !== null }),
    };
}
