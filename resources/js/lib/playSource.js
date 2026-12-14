/*
 * Lane player-gaps (W-0745). Where the player reads a video from.
 *
 * A file the browser plays is read directly. A file the browser cannot decode (an AVI or a WMV
 * file, or a film with AC3 sound) plays from a copy that the media worker of the node makes.
 * The player asks the node once when it opens a video, and again while the copy is being made.
 * This file imports nothing, so a test reads it directly.
 */

/** The fastest and the slowest pace of the question while a copy is being made, in ms. */
export const POLL_MIN_MS = 3000;
export const POLL_MAX_MS = 30000;

/**
 * Asks the node how one file plays. Returns the answer, or null when the node cannot be reached.
 * send is the fetch of the page with the CSRF header (csrfFetch).
 */
export async function askPlay(send, path, again = false) {
    try {
        const r = await send('/workspace/media/play', {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify(again ? { path, again: true } : { path }),
        });
        const j = await r.json().catch(() => null);
        return j && typeof j.mode === 'string' ? j : null;
    } catch { return null; }
}

/**
 * What the player does with an answer.
 *   src    the address to play, or '' when nothing plays yet
 *   state  what the player shows instead: { mode, message, progress }, or null
 *   poll   the time until the next question, in ms, or 0 for no question
 * With no answer the file is tried directly, as before.
 */
export function playChoice(out, item, direct) {
    if (!out || out.mode === 'direct') return { src: direct(item), state: null, poll: 0 };
    if (out.mode === 'copy' && out.src) return { src: out.src, state: null, poll: 0 };
    if (out.mode === 'wait') {
        const progress = out.job?.progress || null;
        const step = Number(progress?.step_seconds) * 1000 / 2;
        const poll = Number.isFinite(step) && step > 0 ? Math.min(POLL_MAX_MS, Math.max(POLL_MIN_MS, Math.round(step))) : POLL_MIN_MS;
        return { src: '', state: { mode: 'wait', jobState: out.job?.state || 'queued', message: '', progress }, poll };
    }
    return { src: '', state: { mode: out.mode, message: out.message || '', progress: null }, poll: 0 };
}

/** True when the list already says the file plays directly, so the player asks nothing. */
export const knownDirect = item => item?.play === 'direct';
