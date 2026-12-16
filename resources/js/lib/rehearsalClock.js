/* Setup flow wave V1 (W-0769, design R5): the sample clock of the setup rehearsal.
 *
 * A pure function from elapsed seconds and a speed to the same answer shape a long-task card
 * polls: { label, done, total, percent, elapsed_s, eta_s, state }. No job, no queue and no
 * server timer: the rehearsal page counts seconds in the browser and asks this function what the
 * card shows. The sizes are samples; the card says so.
 *
 * This file has no imports, so node --test loads it. */

/** The states a long task can show. */
export const CLOCK_STATES = ['running', 'halted', 'connection_lost', 'disk_full', 'needs_review', 'done'];

/** The speeds: real time, 60 times, 600 times. */
export const CLOCK_SPEEDS = [1, 60, 600];

/** The jumps, as a share of the task. */
export const CLOCK_JUMPS = { start: 0, half: 0.5, almost: 0.95, done: 1 };

/** The sample size of the community data download, in bytes (6 GiB). */
export const SAMPLE_TOTAL_BYTES = 6 * 1024 * 1024 * 1024;

/** The sample rate at real time, in bytes per second (4 MiB/s). */
export const SAMPLE_BYTES_PER_SECOND = 4 * 1024 * 1024;

/** The catalogue key of the sample task name. */
export const SAMPLE_LABEL = 'c_rehearsal.clk_task';

/** A speed from the list, else 1. */
export function clockSpeed(speed) {
    const n = Number(speed);
    return CLOCK_SPEEDS.includes(n) ? n : 1;
}

/** A state from the list, else running. */
export function clockState(state) {
    return CLOCK_STATES.includes(state) ? state : 'running';
}

/**
 * What the long-task card shows after elapsedSeconds of wall time at a speed.
 *   running          progress grows; at the end the state becomes done
 *   halted, connection_lost, disk_full
 *                    progress as far as the clock got; no estimate
 *   needs_review     the data is all here and waits for a check; estimate 0
 *   done             the data is all here; estimate 0
 */
export function taskAt({ elapsedSeconds = 0, speed = 1, state = 'running', totalBytes = SAMPLE_TOTAL_BYTES, label = SAMPLE_LABEL } = {}) {
    const total = Math.max(0, Math.round(Number(totalBytes) || 0));
    const pace = clockSpeed(speed);
    const simulated = Math.max(0, Number(elapsedSeconds) || 0) * pace;
    let shown = clockState(state);
    let done = Math.min(total, Math.round(simulated * SAMPLE_BYTES_PER_SECOND));
    if (shown === 'done' || shown === 'needs_review') done = total;
    if (shown === 'running' && done >= total) shown = 'done';
    const percent = total > 0 ? Math.round((done / total) * 1000) / 10 : 100;
    let eta = null;
    if (shown === 'running') eta = Math.ceil((total - done) / SAMPLE_BYTES_PER_SECOND);
    else if (shown === 'done' || shown === 'needs_review') eta = 0;
    return {
        label,
        done,
        total,
        percent,
        elapsed_s: Math.round(simulated),
        eta_s: eta,
        state: shown,
    };
}

/** The wall seconds at a speed after which the task stands at a jump (start, half, almost, done). */
export function jumpTo(jump, { speed = 1, totalBytes = SAMPLE_TOTAL_BYTES } = {}) {
    const share = CLOCK_JUMPS[jump] ?? 0;
    const total = Math.max(0, Number(totalBytes) || 0);
    return (share * total) / SAMPLE_BYTES_PER_SECOND / clockSpeed(speed);
}
