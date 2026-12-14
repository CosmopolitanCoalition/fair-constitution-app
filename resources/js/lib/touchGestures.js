/* Touch on a display (W-0740, lane display-box). A swipe from the top edge shows or hides the
   quick bar. A swipe from the bottom edge shows or hides the navigation bar. A long press on an
   open app opens a small menu with Close. Everything runs in the page with pointer events.

   No imports: plain functions, so they run the same in the browser and in a test.

   Sizes come from the screen and a setting. The edge band is a share of the shorter side of the
   screen, and never narrower than a fingertip. The swipe must travel twice the band. The press
   time is a setting. A pointer that starts on a text field, a slider, a video or an audio player
   is left alone for its whole life, so dragging a text selection or a video scrubber never fires.
   The TV remote and the keyboard keep their own keys for the same actions (see keyIntent). */

/* The setting values a node starts with, and the range a setting may take. */
export const TOUCH_DEFAULTS = { edgePct: 4, longPressMs: 600 };
export const TOUCH_LIMITS = { edgePct: [1, 15], longPressMs: [300, 2000] };

/* CSS pixels in one millimetre (96 CSS pixels to the inch). A fingertip is about 7 millimetres wide. */
const PX_PER_MM = 96 / 25.4;
const FINGER_MM = 7;

/* The parts of a page that handle a drag themselves. A gesture never starts on one of them. */
const OWN_DRAG_TAGS = ['INPUT', 'TEXTAREA', 'SELECT', 'VIDEO', 'AUDIO'];
const OWN_DRAG_ROLES = ['slider', 'scrollbar', 'textbox'];

const clamp = (v, [lo, hi], fallback) => {
    const n = Number(v);
    return Number.isFinite(n) ? Math.max(lo, Math.min(hi, n)) : fallback;
};

/** The settings as numbers inside their range. A missing or wrong value takes the default. */
export function touchSettings(raw = {}) {
    return {
        edgePct: clamp(raw?.edgePct ?? raw?.edge_pct, TOUCH_LIMITS.edgePct, TOUCH_DEFAULTS.edgePct),
        longPressMs: Math.round(clamp(raw?.longPressMs ?? raw?.long_press_ms, TOUCH_LIMITS.longPressMs, TOUCH_DEFAULTS.longPressMs)),
    };
}

/** The edge band in CSS pixels: a share of the shorter side of the screen, never under a fingertip. */
export function edgeBand(viewport, settings = {}) {
    const s = touchSettings(settings);
    const shorter = Math.max(0, Math.min(Number(viewport?.width) || 0, Number(viewport?.height) || 0));
    return Math.round(Math.max(FINGER_MM * PX_PER_MM, (shorter * s.edgePct) / 100));
}

/** How far a finger may move before a press stops being a press: half the edge band. */
export function pressTolerance(viewport, settings = {}) {
    return Math.round(edgeBand(viewport, settings) / 2);
}

/** Which edge a point is in: "top", "bottom" or null. */
export function edgeAt(y, viewport, settings = {}) {
    const band = edgeBand(viewport, settings);
    const h = Number(viewport?.height) || 0;
    if (h <= band * 2) return null; // a screen this short has no room for an edge band
    if (y <= band) return 'top';
    if (y >= h - band) return 'bottom';
    return null;
}

/* The attribute of an element, for a real element and for a plain test object. */
const attr = (el, name) => (typeof el?.getAttribute === 'function' ? el.getAttribute(name) : (el?.attrs?.[name] ?? null));

/**
 * True when the pointer started on a part that handles its own drag: a text field, a slider,
 * a list box, a video or audio player, an editable area, or a part marked data-gesture="off".
 * The element and its parents are read.
 */
export function ownsDrag(el) {
    for (let node = el, depth = 0; node && depth < 40; node = node.parentElement, depth++) {
        const tag = String(node.tagName || '').toUpperCase();
        if (OWN_DRAG_TAGS.includes(tag)) return true;
        if (OWN_DRAG_ROLES.includes(String(attr(node, 'role') || ''))) return true;
        if (attr(node, 'contenteditable') === 'true' || node.isContentEditable === true) return true;
        if (attr(node, 'data-gesture') === 'off') return true;
    }
    return false;
}

/* Only a finger or a pen makes a gesture. A mouse keeps its ordinary clicks. */
const isTouch = e => e && (e.pointerType === 'touch' || e.pointerType === 'pen') && e.isPrimary !== false;

/**
 * The edge swipe. Feed it pointer events. `viewport()` returns { width, height } of the screen.
 * `onEdge(edge)` is called with "top" or "bottom" when a swipe from that edge ends.
 * Each of down, move, up and cancel returns what it decided, for a test to read.
 */
export function createEdgeSwipe({ viewport, settings = () => ({}), onEdge = () => {} }) {
    let track = null;
    return {
        down(e) {
            track = null;
            if (!isTouch(e) || ownsDrag(e.target)) return null;
            const edge = edgeAt(e.clientY, viewport(), settings());
            if (!edge) return null;
            track = { id: e.pointerId, edge, x: e.clientX, y: e.clientY };
            return edge;
        },
        move(e) {
            if (!track || e.pointerId !== track.id) return null;
            // A finger that turns sideways is scrolling a row of tiles, not swiping a bar.
            const dx = Math.abs(e.clientX - track.x), dy = Math.abs(e.clientY - track.y);
            if (dx > dy && dx > edgeBand(viewport(), settings())) track = null;
            return track ? track.edge : null;
        },
        up(e) {
            if (!track || e.pointerId !== track.id) return null;
            const t = track;
            track = null;
            const travel = edgeBand(viewport(), settings()) * 2;
            const dy = e.clientY - t.y, dx = Math.abs(e.clientX - t.x);
            const inward = t.edge === 'top' ? dy : -dy;
            if (inward < travel || dx >= Math.abs(dy)) return null;
            onEdge(t.edge);
            return t.edge;
        },
        cancel() {
            track = null;
            return null;
        },
        get tracking() { return track ? track.edge : null; },
        /* The pointer of the swipe in progress. The browser may take a finger for a scroll and
           cancel its pointer: the page then ends the same swipe from the touch events. */
        get trackId() { return track ? track.id : null; },
    };
}

/**
 * The long press on an open app. `down(e, item)` starts the timer for that item. The press fires
 * `onLongPress(item, point)` after the set time when the finger stayed still. `timers` is
 * { set, clear }, the browser's setTimeout and clearTimeout unless a test passes its own.
 * After a press fired, `swallowClick()` returns true once, so the tap that ends the press does
 * not also open the app.
 */
export function createLongPress({ viewport, settings = () => ({}), onLongPress = () => {}, timers = null }) {
    const set = timers?.set ?? ((fn, ms) => setTimeout(fn, ms));
    const clear = timers?.clear ?? (id => clearTimeout(id));
    let press = null;
    let fired = false;
    const stop = () => { if (press) clear(press.timer); press = null; };
    return {
        down(e, item) {
            stop();
            fired = false;
            if (!isTouch(e) || ownsDrag(e.target)) return false;
            const point = { x: e.clientX, y: e.clientY };
            const ms = touchSettings(settings()).longPressMs;
            press = { id: e.pointerId, point, timer: set(() => { press = null; fired = true; onLongPress(item, point); }, ms) };
            return true;
        },
        move(e) {
            if (!press || e.pointerId !== press.id) return false;
            const tol = pressTolerance(viewport(), settings());
            if (Math.abs(e.clientX - press.point.x) > tol || Math.abs(e.clientY - press.point.y) > tol) stop();
            return !!press;
        },
        up() { stop(); return fired; },
        cancel() { stop(); fired = false; return false; },
        swallowClick() {
            const was = fired;
            fired = false;
            return was;
        },
        get pressing() { return !!press; },
    };
}

/** The bars after a swipe: the edge's bar flips between shown and hidden. */
export function toggleBars(bars, edge) {
    const next = { quick: bars?.quick !== false, nav: bars?.nav !== false };
    if (edge === 'top') next.quick = !next.quick;
    if (edge === 'bottom') next.nav = !next.nav;
    return next;
}

/**
 * The keys for the same actions. Alt with the down arrow shows or hides the quick bar. Alt with
 * the up arrow shows or hides the navigation bar. The menu key, or Shift with F10, opens the menu
 * of the open app that has the focus. A remote reaches the same Close through the menu key.
 * A key a page already handled, and a key typed into a text field, are left alone.
 * @returns {'top'|'bottom'|'menu'|null}
 */
export function keyIntent(e, { onOpenApp = false } = {}) {
    if (!e || e.defaultPrevented || e.isComposing || ownsDrag(e.target)) return null;
    if (e.altKey && !e.ctrlKey && !e.metaKey) {
        if (e.key === 'ArrowDown') return 'top';
        if (e.key === 'ArrowUp') return 'bottom';
        return null;
    }
    if (!onOpenApp || e.ctrlKey || e.metaKey || e.altKey) return null;
    if (e.key === 'ContextMenu' || (e.shiftKey && e.key === 'F10')) return 'menu';
    return null;
}
