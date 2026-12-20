/* The wait before the next read of the room device state (W-0994).
   A read that is refused (401, 403, 404) is final: this browser is not the box's own display, so it
   never asks again. A read that failed waits longer each time, from the time the server names
   (retry_seconds) up to MAX_MS. A good read asks again after BASE_MS. One read runs at a time: the
   next one is planned only when the last one ended. */
export const BASE_MS = 6000;
export const MAX_MS = 120000;

/** @returns {number|null} milliseconds to the next read, or null for "never ask again". */
export function nextDelay(status, failures, retrySeconds) {
    if (status === 401 || status === 403 || status === 404) return null;
    if (status >= 200 && status < 300) return BASE_MS;
    const named = Number.isFinite(retrySeconds) && retrySeconds > 0 ? retrySeconds * 1000 : BASE_MS;
    return Math.min(MAX_MS, Math.max(BASE_MS, named) * 2 ** Math.max(0, Math.min(failures, 8) - 1));
}

/**
 * Runs the reads. `read` resolves to { status, body }. `schedule`/`cancel` default to the timers of the page.
 * Returns { start, stop, now }: `now()` reads at once (after an action), `stop()` ends for good.
 */
export function devicePoller({ read, onState, onError, onRefused, schedule = setTimeout, cancel = clearTimeout }) {
    let timer = null, failures = 0, stopped = false, busy = false;
    async function tick() {
        if (stopped || busy) return;
        busy = true;
        let status = 0, body = null;
        try { ({ status, body } = await read()); } catch { status = 0; }
        busy = false;
        if (stopped) return;
        if (status >= 200 && status < 300) { failures = 0; onState(body); } else { failures += 1; }
        const wait = nextDelay(status, failures, Number(body?.retry_seconds));
        if (wait === null) { stopped = true; onRefused?.(); return; }
        if (failures > 0) onError?.(status);
        timer = schedule(tick, wait);
    }
    return {
        start: tick,
        now() { cancel(timer); return tick(); },
        stop() { stopped = true; cancel(timer); },
    };
}
