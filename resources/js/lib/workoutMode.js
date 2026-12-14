/* ============================================================================
   CGA — lib/workoutMode.js
   Lane workout-mode (W-0628, W-0630). The parts of workout mode that need no
   browser, so they can be tested:
     - the remote keys of a display and the workout step each one means;
     - the seconds of rest left, counted from the node's end time;
     - the points of a small line chart of progress.
   The live workout itself is kept on the node. A screen never keeps its own
   state of it: it reads the node and sends steps.
   ============================================================================ */

/** The steps a screen sends. The node checks the same list. */
export const STEPS = ['done', 'next', 'back', 'pause', 'resume', 'toggle', 'end'];

/** The key of a remote (or a keyboard) and the step it means. */
export const KEY_STEPS = {
    Enter: 'done', Select: 'done', Accept: 'done',
    ArrowRight: 'next', MediaTrackNext: 'next', MediaFastForward: 'next',
    ArrowLeft: 'back', MediaTrackPrevious: 'back', MediaRewind: 'back',
    MediaPlayPause: 'toggle', MediaPlay: 'resume', MediaPause: 'pause', MediaStop: 'pause',
};

/**
 * The step a key press means on the workout mode page, or null.
 * A key with ctrl, alt or the system key is not a remote key. Keys typed into a field stay there.
 * Enter on another button or link belongs to that control, so "End" and "Back" still work.
 *
 * @param {{ key: string, defaultPrevented?: boolean, ctrlKey?: boolean, altKey?: boolean, metaKey?: boolean }} e
 * @param {{ typing?: boolean, onOtherControl?: boolean }} where
 */
export function keyStep(e, { typing = false, onOtherControl = false } = {}) {
    if (!e || e.defaultPrevented || e.ctrlKey || e.altKey || e.metaKey || typing) return null;
    const step = KEY_STEPS[e.key] ?? null;
    if (step === 'done' && onOtherControl) return null;
    return step;
}

/** Whole seconds of rest left at this moment of the screen's clock. A paused rest keeps its seconds. */
export function restLeft(rest, nowMs, offset = 0) {
    if (!rest) return 0;
    if (rest.paused) return Math.max(0, Math.floor(Number(rest.seconds_left) || 0));
    const end = Date.parse(rest.ends_at || '');
    if (!Number.isFinite(end)) return 0;
    return Math.max(0, Math.ceil((end - (nowMs + offset)) / 1000));
}

/** The sets of one exercise already done in this workout. */
export function setsOf(live) {
    const name = live?.current?.name;
    if (!name) return [];
    return (live.session?.sets || []).filter(s => s.name === name);
}

/**
 * The points of a line chart, in the box of width w and height h with an inner margin.
 * Empty values are left out. One value sits in the middle. Equal values sit on one line.
 *
 * @param {Array<number|null>} values
 * @returns {{ points: Array<{ x: number, y: number, i: number, v: number }>, min: number, max: number }}
 */
export function chartPoints(values, w = 320, h = 120, pad = 12) {
    const list = (values || []).map((v, i) => ({ v: v === null || v === undefined || v === '' ? NaN : Number(v), i })).filter(p => Number.isFinite(p.v));
    if (!list.length) return { points: [], min: 0, max: 0 };
    const min = Math.min(...list.map(p => p.v)), max = Math.max(...list.map(p => p.v));
    const n = (values || []).length;
    const x = i => (n <= 1 ? w / 2 : pad + (i * (w - 2 * pad)) / (n - 1));
    const y = v => (max === min ? h / 2 : h - pad - ((v - min) * (h - 2 * pad)) / (max - min));
    return { points: list.map(p => ({ x: Math.round(x(p.i) * 10) / 10, y: Math.round(y(p.v) * 10) / 10, i: p.i, v: p.v })), min, max };
}
