/* The player position follows the person (W-0594).
   The rules for when the player saves a position and when it offers to resume.
   No imports: plain functions, so they run the same in the browser and in a test.
   The node uses the same numbers (App\Services\Media\PlayPositions). */

/** While an item plays, the player saves at most once in this many milliseconds. */
export const SAVE_EVERY_MS = 15000;
/** An item shorter than this many seconds is not kept: nobody resumes a short song. */
export const MIN_LENGTH = 300;
/** A position before this many seconds is not offered: the person only just began. */
export const MIN_OFFER = 10;
/** An item is finished when this share of it has played. */
export const FINISHED_SHARE = 0.95;
/** The most items a device with no person signed in keeps. */
export const MAX_LOCAL = 50;
/** The events of a save. "tick" is the save while the item plays. The others are final saves. */
export const FINAL_EVENTS = ['pause', 'stop', 'leave', 'ended'];

const LOCAL_KEY = 'plf_positions';
const whole = n => Math.max(0, Math.floor(Number(n) || 0));

/** Does the player keep a position for this item at all? A film or a sound file, never a picture. */
// Lane box-files (W-0741): a file played from a USB drive carries its own address (src). Its place is not kept, because the drive leaves.
export const tracked = item => !!item && !item.dir && !item.src && (item.kind === 'video' || item.kind === 'audio') && typeof item.path === 'string' && item.path !== '';

/** Is the item finished at this position? */
export function isFinished(position, length) {
    const all = whole(length);
    return all > 0 && whole(position) >= Math.floor(all * FINISHED_SHARE);
}

/** The time as a person reads it: 5:07 or 1:05:07. */
export function clockText(seconds) {
    const n = whole(seconds);
    const two = v => String(v).padStart(2, '0');
    return n >= 3600 ? `${Math.floor(n / 3600)}:${two(Math.floor(n / 60) % 60)}:${two(n % 60)}` : `${Math.floor(n / 60)}:${two(n % 60)}`;
}

/**
 * The resume offer for a kept record, or null when there is nothing to resume: no record, a
 * finished item, a position at the very beginning, or a position in the last part of the item.
 * `record` is { position, length, finished }. `length` is the length the player knows now, if any.
 */
export function resumeOffer(record, length = null) {
    if (!record || record.finished) return null;
    const position = whole(record.position);
    const all = whole(length) || whole(record.length);
    if (position < MIN_OFFER || (all > 0 && isFinished(position, all))) return null;
    return { position, length: all || null, text: clockText(position) };
}

/**
 * The save rate of the player. `wanted(event, position, at)` answers whether this save goes out:
 *   - a "tick" goes out at most once in SAVE_EVERY_MS, and the first one waits that long too
 *   - a final save (pause, stop, leave, ended) always goes out, unless the same position
 *     was already saved by a final save
 * `sent(event, position, at)` records a save that went out.
 */
export function saveGate(startedAt = 0) {
    let last = Number(startedAt) || 0;
    let lastFinal = null;
    return {
        wanted(event, position, at) {
            if (FINAL_EVENTS.includes(event)) return lastFinal !== whole(position) || event === 'ended';
            return Number(at) - last >= SAVE_EVERY_MS;
        },
        sent(event, position, at) {
            last = Number(at) || 0;
            lastFinal = FINAL_EVENTS.includes(event) ? whole(position) : null;
        },
    };
}

/** The body of one save, or null when this item or this length is not kept. Only these fields leave the player. */
export function saveBody(item, position, length, event) {
    if (!tracked(item)) return null;
    const all = whole(length);
    if (all > 0 && all < MIN_LENGTH) return null;
    return { path: item.path, kind: item.kind, name: String(item.name || '').slice(0, 255), position: whole(position), length: all || null, event };
}

/* A device with no person signed in (a shared TV) keeps positions in its own browser only. */

function readAll(storage) {
    try {
        const list = JSON.parse(storage?.getItem(LOCAL_KEY) || '[]');
        return Array.isArray(list) ? list.filter(r => r && typeof r.path === 'string') : [];
    } catch { return []; }
}
function writeAll(storage, list) {
    try { storage?.setItem(LOCAL_KEY, JSON.stringify(list.slice(0, MAX_LOCAL))); } catch { /* private mode: nothing is kept */ }
}

/** Keeps one save on this device. The latest item is first, and the list stays short. */
export function keepLocal(storage, body, at = 0) {
    if (!body) return;
    const finished = body.event === 'ended' || isFinished(body.position, body.length);
    const rest = readAll(storage).filter(r => r.path !== body.path);
    writeAll(storage, [{ path: body.path, kind: body.kind, name: body.name, position: finished ? 0 : body.position, length: body.length, finished, at: Number(at) || 0 }, ...rest]);
}
/** The record this device keeps for one item, or null. */
export const readLocal = (storage, path) => readAll(storage).find(r => r.path === path) || null;
/** Takes one item off this device. */
export const dropLocal = (storage, path) => writeAll(storage, readAll(storage).filter(r => r.path !== path));
/** The items this device began and did not finish, the latest first. */
export const localContinue = storage => readAll(storage).filter(r => resumeOffer(r) !== null);
