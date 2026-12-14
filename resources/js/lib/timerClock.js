/* ============================================================================
   CGA — lib/timerClock.js
   Lane timers (W-0623). The count down of a timer on any screen.

   The node stores the end time of each timer. A screen never trusts its own
   clock alone: it reads the node's clock with each answer and keeps the
   difference, then counts down from the node's end time. So the TV and the
   phone show the same seconds, even when one of them has a wrong clock.
   ============================================================================ */

/* The difference between the node's clock and this screen's clock, in milliseconds.
   The answer left the node between "sentAt" and "receivedAt", so the middle is taken. */
export function clockOffset(serverNow, sentAt, receivedAt) {
    const server = Date.parse(serverNow || '');
    if (!Number.isFinite(server)) return 0;
    const middle = Number.isFinite(sentAt) ? (sentAt + receivedAt) / 2 : receivedAt;
    return server - middle;
}

/* Whole seconds left on a timer at this moment of the screen's clock. */
export function secondsLeft(timer, nowMs, offset = 0) {
    if (!timer) return 0;
    if (timer.status === 'paused') return Math.max(0, Number(timer.remaining_seconds) || 0);
    if (timer.status !== 'running') return 0;
    const end = Date.parse(timer.ends_at || '');
    if (!Number.isFinite(end)) return 0;
    return Math.max(0, Math.ceil((end - (nowMs + offset)) / 1000));
}

/* "1:05:09" with hours, "4:07" without. */
export function formatLeft(seconds) {
    const s = Math.max(0, Math.floor(Number(seconds) || 0));
    const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), r = s % 60;
    const two = n => String(n).padStart(2, '0');
    return h > 0 ? `${h}:${two(m)}:${two(r)}` : `${m}:${two(r)}`;
}

/* True when the timer rings now: the node says so, or its time ran out on this screen. */
export function isRinging(timer, nowMs, offset = 0) {
    if (!timer) return false;
    if (timer.status === 'ringing') return true;
    return timer.status === 'running' && secondsLeft(timer, nowMs, offset) === 0;
}

/* The wait before the next read of the node, in milliseconds. A screen reads soon after
   a timer ends, so the ring the node made shows at once, and reads often while one rings. */
export function nextRead(timers, nowMs, offset = 0, idleMs = 15000) {
    let wait = idleMs;
    for (const t of timers || []) {
        if (isRinging(t, nowMs, offset)) return 4000;
        if (t.status === 'running') {
            const end = Date.parse(t.ends_at || '');
            if (Number.isFinite(end)) wait = Math.min(wait, Math.max(1000, end - (nowMs + offset) + 1500));
        }
    }
    return Math.max(1000, wait);
}
