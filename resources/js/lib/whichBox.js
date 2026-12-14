/* Lane which-box (W-0500, W-0550). The rules of the small "which box" indicator in the shell.
   The list of boxes, the order, the fallback and the saved pick are in lib/nearestBox.js. This
   file adds what the indicator shows, when it asks the node for a fresh list, and the address
   that opens the same page on another box. No browser parts are in it, so it runs in a test. */
import { currentBox, orderBoxes } from './nearestBox.js';

/** A saved list older than this is asked for again when the person opens the indicator. */
export const LIST_MAX_AGE_MS = 10 * 60 * 1000;

/** True when the saved list is empty or old. */
export function needsRefresh(state, now = Date.now()) {
    if (!state || !Array.isArray(state.boxes) || state.boxes.length === 0) return true;
    return typeof state.at !== 'number' || now - state.at > LIST_MAX_AGE_MS;
}

/** The linked node a page read its data from, or null when the page read this box. */
export function dataSource(pageSource) {
    if (!pageSource || pageSource.state !== 'linked') return null;
    const answered = (pageSource.answers || []).find(a => a && a.ok);
    const node = answered || (pageSource.nodes || [])[0];
    return node && typeof node.name === 'string' ? { server_id: node.server_id, name: node.name } : null;
}

/**
 * What the indicator shows. `box` is the box in use: the person's pick while it answers, else
 * the nearest box that answers. `thisBox` is the box that served this page. `missing` is true
 * when the page needs a part that no box the person can use runs.
 */
export function indicator(state, pageSource = null) {
    const boxes = state?.boxes || [];
    const timings = state?.timings || {};
    const pick = state?.pick || null;
    const box = currentBox(boxes, timings, pick);
    const thisBox = boxes.find(b => b.tier === 'this_box') || null;
    return {
        box,
        thisBox,
        ordered: orderBoxes(boxes, timings, pick),
        picked: pick !== null && box !== null && box.server_id === pick,
        // The pick stopped answering, so another box is in use until it answers again.
        pickFailed: pick !== null && timings[pick]?.failed === true,
        onThisBox: box === null || box.tier === 'this_box',
        source: dataSource(pageSource),
        missing: pageSource?.state === 'none',
    };
}

/**
 * The address of this page on another box, or null when the box is this box or has no web
 * address. Only the path and the query are carried over. A sign-in is never part of it.
 */
export function openHref(box, location) {
    if (!box || box.tier === 'this_box' || typeof box.url !== 'string' || !/^https?:\/\//i.test(box.url)) return null;
    const path = typeof location?.pathname === 'string' && location.pathname.startsWith('/') ? location.pathname : '/';
    const search = typeof location?.search === 'string' && location.search.startsWith('?') ? location.search : '';
    return box.url.replace(/\/+$/, '') + path + search;
}
