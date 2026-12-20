/* Nearest box (W-0500). The node gives the signed-in person a list of their boxes, nearest first:
   this box, then the boxes of the home mesh, then the boxes up the community tree. The browser
   keeps that list, measures how fast each box answers, uses the best one, and moves to the next
   when a box does not answer. Sign-in data goes only to a box on the person's own list.

   This file holds the rules with no browser parts in it. The storage, the clock and the network
   call are passed in, so the rules run the same in a test. */

/** The nearness groups, nearest first. The node sets the group of each box. */
export const TIERS = ['this_box', 'home', 'tree'];

/** The path of the public signed document every box serves. Reading it needs no sign-in. */
export const WELL_KNOWN_PATH = '/.well-known/cga-reach';

/** Headers that carry a sign-in. They are removed from a request to a box that is not on the list. */
const SIGN_IN_HEADERS = ['authorization', 'cookie', 'x-xsrf-token', 'x-csrf-token'];

/** The browser storage key for one person's list. */
export function storageKey(personId) {
    return `wos.boxes.${personId || 'guest'}`;
}

/** Keeps the boxes that have an id and a known group. One box per id. */
export function cleanBoxes(list) {
    const seen = new Set();
    const out = [];
    for (const b of Array.isArray(list) ? list : []) {
        if (!b || typeof b.server_id !== 'string' || !TIERS.includes(b.tier) || seen.has(b.server_id)) continue;
        seen.add(b.server_id);
        out.push({
            server_id: b.server_id,
            name: typeof b.name === 'string' ? b.name : null,
            tier: b.tier,
            depth: Number.isFinite(b.depth) ? b.depth : 0,
            url: typeof b.url === 'string' && /^https?:\/\//i.test(b.url) ? b.url.replace(/\/+$/, '') : null,
            datastores: Array.isArray(b.datastores) ? b.datastores.filter(s => typeof s === 'string') : [],
        });
    }
    return out;
}

const tierRank = b => TIERS.indexOf(b.tier);
const failed = (timings, b) => timings?.[b.server_id]?.failed === true;
const speed = (timings, b) => {
    const ms = timings?.[b.server_id]?.ms;
    return Number.isFinite(ms) ? ms : Infinity;
};

/**
 * The order the client uses.
 * 1. A box that answers comes before a box that does not.
 * 2. The box the person picked comes first, while it answers.
 * 3. A nearer group comes before a farther group. Data stays as close as it can.
 * 4. In one group, the lower place in the tree comes first.
 * 5. At the same place, the fastest answer comes first. A box not yet measured comes after a measured one.
 * 6. Then the box id, so the order never changes by chance.
 */
export function orderBoxes(boxes, timings = {}, pick = null) {
    return [...cleanBoxes(boxes)].sort((a, b) =>
        (failed(timings, a) - failed(timings, b))
        || ((b.server_id === pick) - (a.server_id === pick))
        || (tierRank(a) - tierRank(b))
        || (b.depth - a.depth)
        || compareNumbers(speed(timings, a), speed(timings, b))
        || (a.server_id < b.server_id ? -1 : a.server_id > b.server_id ? 1 : 0));
}

function compareNumbers(a, b) {
    return a === b ? 0 : a < b ? -1 : 1;
}

/** The boxes that offer a datastore, in the same shape. With no datastore, every box. */
export function offering(boxes, store = null) {
    const list = cleanBoxes(boxes);
    return store ? list.filter(b => b.datastores.includes(store)) : list;
}

/** The box in use: the first box in the order that answers. Null when none answers. */
export function currentBox(boxes, timings = {}, pick = null) {
    return orderBoxes(boxes, timings, pick).find(b => !failed(timings, b)) || null;
}

/** The box to use after the given one stopped answering. Null when no other box answers. */
export function nextBox(boxes, timings = {}, pick = null, afterId = null) {
    const marked = { ...timings, ...(afterId ? { [afterId]: { ms: null, failed: true } } : {}) };
    return currentBox(boxes, marked, pick);
}

/**
 * Measures every box once. `ping(box)` must resolve when the box answers and reject when it does
 * not. A box that does not answer is marked failed. Returns the timings by box id.
 */
export async function measure(boxes, ping, now = () => Date.now()) {
    const timings = {};
    await Promise.all(cleanBoxes(boxes).map(async box => {
        const start = now();
        try {
            await ping(box);
            timings[box.server_id] = { ms: Math.max(0, now() - start), failed: false };
        } catch {
            timings[box.server_id] = { ms: null, failed: true };
        }
    }));
    return timings;
}

/**
 * Runs `attempt(box)` on each box in order until one answers. A box that throws is marked failed
 * and the next one is tried. Returns the box that answered, its value, and the ids that failed.
 */
export async function tryBoxes(ordered, attempt) {
    const failedIds = [];
    for (const box of ordered) {
        try {
            return { box, value: await attempt(box), failed: failedIds };
        } catch {
            failedIds.push(box.server_id);
        }
    }
    return { box: null, value: null, failed: failedIds };
}

function originOf(url, here) {
    try { return new URL(url, here).origin; } catch { return null; }
}

/**
 * The web origins on the person's own list. `here` is the origin of the page, where the person is
 * signed in. It counts only while the list holds this box.
 */
export function listOrigins(boxes, here) {
    const out = new Set();
    for (const b of cleanBoxes(boxes)) {
        if (b.tier === 'this_box' && here) out.add(originOf(here, here));
        else if (b.url) out.add(originOf(b.url, here));
    }
    out.delete(null);
    return out;
}

/** True when the address is on a box of the person's own list. */
export function onList(url, boxes, here) {
    const origin = originOf(url, here);
    return origin !== null && listOrigins(boxes, here).has(origin);
}

/**
 * The fetch options for a request. A request to a box on the list keeps its options. A request to
 * any other address is sent with no cookies and no sign-in headers.
 */
export function fetchOptionsFor(url, boxes, here, options = {}) {
    if (onList(url, boxes, here)) return { ...options };
    const headers = {};
    for (const [name, value] of Object.entries(options.headers || {})) {
        if (!SIGN_IN_HEADERS.includes(name.toLowerCase())) headers[name] = value;
    }
    return { ...options, headers, credentials: 'omit' };
}

/** The address a request to this box starts with. This box is the page's own origin. */
export function baseOf(box) {
    return box.tier === 'this_box' ? '' : (box.url || null);
}

const EMPTY = () => ({ boxes: [], pick: null, timings: {}, chain: null, at: null });

/** Reads one person's saved list. Broken or missing data reads as an empty list. */
export function readStore(storage, personId) {
    try {
        const raw = JSON.parse(storage.getItem(storageKey(personId)) || 'null');
        if (!raw || typeof raw !== 'object') return EMPTY();
        const boxes = cleanBoxes(raw.boxes);
        return {
            boxes,
            pick: boxes.some(b => b.server_id === raw.pick) ? raw.pick : null,
            timings: raw.timings && typeof raw.timings === 'object' ? raw.timings : {},
            chain: typeof raw.chain === 'string' ? raw.chain : null,
            at: typeof raw.at === 'number' ? raw.at : null,
        };
    } catch {
        return EMPTY();
    }
}

/** Saves one person's list. A full or closed storage is not an error: the list stays in memory. */
export function writeStore(storage, personId, state) {
    try { storage.setItem(storageKey(personId), JSON.stringify(state)); } catch { /* The list stays in memory. */ }
}

/**
 * Puts a fresh list from the node into the saved state. The pick is kept while the picked box is
 * still on the list. Timings of boxes that left the list are dropped.
 */
export function mergeList(state, fresh, now = Date.now()) {
    const boxes = cleanBoxes(fresh?.boxes);
    const ids = new Set(boxes.map(b => b.server_id));
    const timings = {};
    for (const [id, t] of Object.entries(state?.timings || {})) if (ids.has(id)) timings[id] = t;
    return {
        boxes,
        pick: ids.has(state?.pick) ? state.pick : null,
        timings,
        chain: typeof fresh?.chain === 'string' ? fresh.chain : null,
        at: now,
    };
}
