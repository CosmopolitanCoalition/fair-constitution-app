/* ============================================================================
   CGA — lib/pollBackoff.js
   How long a poll waits before it asks again. A poll that gets a new answer
   quickly keeps its normal pace. A poll whose answer did not change waits a
   little longer each time. A poll whose answer was slow, or that got no answer,
   waits much longer, so a slow server is not asked again while it is busy.
   ============================================================================ */

/** An answer that takes longer than this is slow. */
export const SLOW_MS = 2000;
/** The longest wait after answers that did not change. */
export const MAX_QUIET_MS = 30000;
/** The longest wait after a slow answer or no answer. */
export const MAX_SLOW_MS = 60000;

/**
 * The next wait, in milliseconds.
 *
 * @param {number} baseMs    the normal pace of this poll
 * @param {number} lastMs    the wait that was used before this answer
 * @param {{ ok: boolean, changed: boolean, tookMs: number }} answer
 */
export function nextPollDelay(baseMs, lastMs, answer) {
    const last = Math.max(baseMs, Number(lastMs) || baseMs);
    const took = Math.max(0, Number(answer?.tookMs) || 0);
    if (!answer?.ok || took > SLOW_MS) {
        return Math.min(Math.max(MAX_SLOW_MS, baseMs), Math.max(last * 2, took * 4));
    }
    if (!answer.changed) {
        return Math.min(Math.max(MAX_QUIET_MS, baseMs), Math.round(last * 1.5));
    }
    return baseMs;
}
