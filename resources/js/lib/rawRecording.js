/**
 * Lane raw-recording (W-0635). Small helpers of the raw recording panel on a content project.
 */

/** The stages of one recording, in the order "Prepare this recording" runs them. */
export const RRC_STAGES = ['transcript', 'takes', 'trim', 'audio', 'captions', 'thumbnails'];

/** The item kinds a raw recording may be. */
export const RRC_SOURCES = ['recording', 'cut'];

/** The items of a project that can be prepared. */
export function rrcRecordings(items) {
    return (items || []).filter(i => RRC_SOURCES.includes(i.kind));
}

/** A time on a recording as minutes and seconds, for example 1:02.5. Hours are added when needed. */
export function rrcStamp(seconds) {
    const total = Math.max(0, Number(seconds) || 0);
    const h = Math.floor(total / 3600);
    const m = Math.floor((total % 3600) / 60);
    const s = (total % 60).toFixed(1).padStart(4, '0');
    return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${s}` : `${m}:${s}`;
}

/**
 * The line numbers to remove after the owner changed one line: on adds it, off takes it away.
 * The result is sorted and has each number once.
 */
export function rrcToggle(removals, line, on) {
    const set = new Set((removals || []).map(Number));
    if (on) set.add(Number(line)); else set.delete(Number(line));
    return [...set].sort((a, b) => a - b);
}
