/**
 * The place of the small player. A person drags it to any place of the window. A player that is pushed over a
 * side goes behind that edge and leaves a tab there, and it plays on.
 */
const KEY = 'cga.playerPlace';
const GAP = 8;
/** The part of the player that must be over the edge before it goes behind it. */
const OVER = 0.35;

/** The place after a drag ends: inside the window, or behind a side. box and win are { x, y, w, h } and { w, h }. */
export function settle(box, win) {
    const side = box.x < -box.w * OVER ? 'left' : box.x + box.w > win.w + box.w * OVER ? 'right' : null;
    const inside = (v, size, room) => Math.round(Math.max(GAP, Math.min(v, room - size - GAP)));
    return { x: inside(box.x, box.w, win.w), y: inside(box.y, box.h, win.h), side };
}
/** The side that is nearer, for the button that puts the player away. */
export const nearSide = (box, win) => (box.x + box.w / 2 < win.w / 2 ? 'left' : 'right');

export function readPlace(store = globalThis.localStorage) {
    try {
        const p = JSON.parse(store?.getItem(KEY) || 'null');
        return p && Number.isFinite(p.x) && Number.isFinite(p.y) ? { x: p.x, y: p.y, side: null } : null;
    } catch { return null; }
}
export function keepPlace(place, store = globalThis.localStorage) {
    try { store?.setItem(KEY, JSON.stringify({ x: place.x, y: place.y })); } catch { /* the place holds for this page */ }
}
