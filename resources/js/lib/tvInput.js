/* TV input for any page (W-0582). On a television a person has a remote: four arrows, Enter
   and Back. This file turns those keys into focus moves, activation and "go back", and it opens
   the on-screen keyboard for a text field. It acts only when the device mode is "tv". In the
   other four modes every function here returns at once and touches nothing.

   A TEXT FIELD AND THE REMOTE (the operator's report from a box display, 2026-12-20). An arrow
   that reaches a text field only gives it the focus. The keyboard stays closed, so the next
   arrow moves on. OK (Enter) opens the keyboard. Back (Escape) closes it and the focus is still
   in the field. The keyboard asks focusByRemote() when a field takes the focus.

   The value of a field is never read into a log and never leaves the field. */
import { letSliderGo, pressSlider, sliderHeld } from './sliderHold.js';
import { keyboardWanted } from './displayShell.js';
import { HOLD_MS, askVoice, isVoiceKey } from './voiceKey.js';

export const TV_DIRECTIONS = { ArrowLeft: 'left', ArrowRight: 'right', ArrowUp: 'up', ArrowDown: 'down' };
/* The message the on-screen keyboard listens for. `detail.kind` is open, close, move or press. */
export const TV_KEYBOARD_EVENT = 'cga:tv-keyboard';

const BACK_KEYS = ['Escape', 'BrowserBack', 'GoBack'];
/* Back on a webOS remote and on a Tizen remote. They send a number and no key name. */
const BACK_CODES = [461, 10009];
const EDGE = 1;

/**
 * What one key press means on a television. Returns null in every other device mode, for a key
 * a page already handled, for a key a script made, and for a key with Ctrl, Alt or the system key held.
 * @returns {{kind:'move', dir:string}|{kind:'activate'}|{kind:'back'}|null}
 */
export function tvKeyIntent(mode, e) {
    if (mode !== 'tv' || !e) return null;
    // A key that a script made (the on-screen keyboard's Enter, the Escape passed to a layer) is not a remote.
    if (e.isTrusted === false) return null;
    if (e.defaultPrevented || e.ctrlKey || e.altKey || e.metaKey || e.isComposing) return null;
    const dir = TV_DIRECTIONS[e.key];
    if (dir) return { kind: 'move', dir };
    if (e.key === 'Enter') return { kind: 'activate' };
    if (BACK_KEYS.includes(e.key) || BACK_CODES.includes(e.keyCode)) return { kind: 'back' };
    return null;
}

/* A box read along the direction of travel: `a` runs the way the arrow points, `c` runs across it. */
function along(box, dir) {
    if (dir === 'right') return { a0: box.left, a1: box.right, c0: box.top, c1: box.bottom };
    if (dir === 'left') return { a0: -box.right, a1: -box.left, c0: box.top, c1: box.bottom };
    if (dir === 'down') return { a0: box.top, a1: box.bottom, c0: box.left, c1: box.right };
    return { a0: -box.bottom, a1: -box.top, c0: box.left, c1: box.right };
}

/**
 * The spatial pick. `from` is the box of the control that has the focus. `boxes` are the boxes of
 * the controls a person can reach. Each box is { left, top, right, bottom }. Returns the place in
 * `boxes` of the nearest control in that direction, or -1 when there is none.
 *
 * A control in line with the focused one costs only its distance. A control off to the side
 * also pays twice its sideways gap, so the arrow keeps to rows and columns where it can.
 *
 * LEFT AND RIGHT NEVER MOVE DOWN OR UP A ROW (lane E1). A sideways press takes a control in line
 * with the focused one: the two overlap on the up and down axis. With none in line it takes a
 * control of a part of the page that stands beside the focused one (a sidebar beside the content):
 * `regions[i]` is the box of that part for control i, and that box must be in line and must start
 * past the middle of the focused control. With neither, the pick is nothing and the focus stays.
 * Up and down keep the wider pick, so every control is still reached by rows.
 */
export function pickInDirection(from, boxes, dir, regions = null) {
    if (!from || !Array.isArray(boxes) || !Object.values(TV_DIRECTIONS).includes(dir)) return -1;
    const f = along(from, dir);
    const fMid = (f.a0 + f.a1) / 2, fAcross = (f.c0 + f.c1) / 2;
    const sideways = dir === 'left' || dir === 'right';
    let best = -1, bestCost = Infinity, bestOff = Infinity;
    for (let i = 0; i < boxes.length; i++) {
        if (!boxes[i]) continue;
        const c = along(boxes[i], dir);
        if (!(c.a1 > c.a0) || !(c.c1 > c.c0)) continue; // a control with no size cannot be seen
        if ((c.a0 + c.a1) / 2 <= fMid + EDGE) continue; // not in that direction
        const inside = c.a0 >= f.a0 && c.a1 <= f.a1 && c.c0 >= f.c0 && c.c1 <= f.c1;
        const around = c.a0 <= f.a0 && c.a1 >= f.a1 && c.c0 <= f.c0 && c.c1 >= f.c1;
        if (around && !inside) continue; // a box that holds the focused control is not "next to" it
        const inLine = Math.min(c.c1, f.c1) - Math.max(c.c0, f.c0) > EDGE;
        // In line: it must reach past the focused control, or sit inside it. Off to the side: it must start past the middle.
        if (inLine ? !(c.a1 > f.a1 + EDGE || inside) : c.a0 < fMid) continue;
        if (sideways && !inLine) {
            // Another row. It counts only as a control of a part of the page that stands beside the focused control.
            const part = regions?.[i] ? along(regions[i], dir) : null;
            if (!part || part.a0 < fMid || !(Math.min(part.c1, f.c1) - Math.max(part.c0, f.c0) > EDGE)) continue;
        }
        const gap = Math.max(0, c.a0 - f.a1);
        const side = inLine ? 0 : Math.max(0, c.c0 - f.c1, f.c0 - c.c1);
        // A control in line always wins a sideways press over a control of a part beside.
        const cost = gap + side * 2 + (sideways && !inLine ? 1e6 : 0);
        const off = Math.abs((c.c0 + c.c1) / 2 - fAcross);
        if (cost < bestCost || (cost === bestCost && off < bestOff)) { best = i; bestCost = cost; bestOff = off; }
    }
    return best;
}

/**
 * Which controls can the arrows not reach? `boxes` are the controls of one layout. The walk starts
 * at `start` and presses every arrow from every control it reaches. Returns the places in `boxes`
 * that were never reached. Used by the reach tests of page layouts.
 */
export function unreachedByArrows(boxes, start = 0, regions = null) {
    if (!Array.isArray(boxes) || !boxes.length) return [];
    const seen = new Set([start]);
    const queue = [start];
    while (queue.length) {
        const at = queue.shift();
        const others = [], map = [];
        boxes.forEach((b, i) => { if (i !== at) { others.push(b); map.push(i); } });
        const parts = regions ? map.map(i => regions[i]) : null;
        for (const dir of Object.values(TV_DIRECTIONS)) {
            const p = pickInDirection(boxes[at], others, dir, parts);
            if (p >= 0 && !seen.has(map[p])) { seen.add(map[p]); queue.push(map[p]); }
        }
    }
    return boxes.map((_, i) => i).filter(i => !seen.has(i));
}

/* ------------------------------------------------------------------ the page */

const FOCUSABLE = 'a[href], button, input, select, textarea, summary, [tabindex], [contenteditable="true"]';
/* A control under one of these cannot be reached: hidden parts, switched-off parts, and the
   on-screen keyboard, which has a cursor of its own. */
const UNREACHABLE = '[hidden], [inert], [aria-hidden="true"], [data-tv-input="off"], .osk';
/* An open layer that keeps the focus inside it until it closes. */
const LAYERS = 'dialog[open], [aria-modal="true"], [data-tv-layer]';
/* Parts that keep their own arrow keys: the assistant's question card, and any part a page marks. */
const OWN_KEYS = '[data-jarvis-card], [data-tv-keys="own"]';

const plainBox = r => ({ left: r.left, top: r.top, right: r.right, bottom: r.bottom });
const tagOf = el => String(el?.tagName || '').toUpperCase();
const typeOf = el => String(el?.type || '').toLowerCase();

/* One stop for Tab, the arrows for the rest: the choices of a radio group, the tabs of a tab list. The
   ones that are not the Tab stop carry tabindex -1. The arrows of a remote still reach them (W-1110). */
const ROVING = ['radio', 'checkbox', 'tab'];

/** Can the arrows land on this control? Not when it is disabled, hidden, or has no size. */
export function canFocus(el, win = null) {
    if (!el || el.disabled) return false;
    if (el.getAttribute?.('aria-disabled') === 'true') return false;
    if (el.getAttribute?.('tabindex') === '-1' && !(['BUTTON', 'A'].includes(tagOf(el)) && ROVING.includes(el.getAttribute?.('role')))) return false;
    if (tagOf(el) === 'INPUT' && typeOf(el) === 'hidden') return false;
    if (el.closest?.(UNREACHABLE)) return false;
    const r = el.getBoundingClientRect?.();
    if (!r || !(r.right > r.left) || !(r.bottom > r.top)) return false;
    // A control of a closed menu (a closed <details>) keeps a box with a size, but the browser does
    // not draw it and gives it no focus. Seen on a box display, 2026-12-20: 92 of the 140 controls of
    // the home page were of this kind, the arrows picked them, and the focus did not move.
    if (typeof el.checkVisibility === 'function' && !el.checkVisibility()) return false;
    const style = win?.getComputedStyle?.(el);
    return !(style && (style.visibility === 'hidden' || style.visibility === 'collapse' || style.display === 'none'));
}

function visible(el) {
    const r = el?.getBoundingClientRect?.();
    return !!r && r.right > r.left && r.bottom > r.top;
}

/* The open layer on top, or null. The last one in the page is the one opened last. */
function topLayer(doc) {
    const open = [...doc.querySelectorAll(LAYERS)].filter(visible);
    return open.length ? open[open.length - 1] : null;
}

function keyboardOpen(doc) {
    return !!doc.querySelector('.osk');
}

/* Returns true when a keyboard heard the message and took it. With no keyboard on the page it returns false. */
function tellKeyboard(doc, win, detail) {
    return !doc.dispatchEvent(new win.CustomEvent(TV_KEYBOARD_EVENT, { detail, cancelable: true }));
}

/* A person who asked for less motion gets no glide. */
const glide = win => (win.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches ? 'auto' : 'smooth');

/* TEXT IS NEVER JUMPED OVER (W-1110). The scrolling box around the focused control that still has something
   to show in the direction of an Up or Down press, when the next control stands outside that box or more
   than half a box away. The press then scrolls, and a later press moves the focus. Without this, a person
   with a remote could not read the words after the last control of a page. Null: the focus moves now. */
const FAR = 0.5;
function readFirst(active, target, dir, win) {
    if (dir !== 'up' && dir !== 'down') return null;
    if (typeof win.getComputedStyle !== 'function') return null;
    const field = ['INPUT', 'SELECT', 'TEXTAREA'].includes(tagOf(active));
    for (let box = field ? active.parentElement : active; box && !['BODY', 'HTML'].includes(tagOf(box)); box = box.parentElement) {
        if (!/(auto|scroll)/.test(win.getComputedStyle(box)?.overflowY || '')) continue;
        const room = dir === 'down' ? box.scrollHeight - box.clientHeight - box.scrollTop : box.scrollTop;
        if (!(room > 1)) continue;
        if (!box.contains(target)) return box;
        const b = box.getBoundingClientRect(), t = target.getBoundingClientRect();
        const away = dir === 'down' ? t.top - b.bottom : b.top - t.bottom;
        return away > box.clientHeight * FAR ? box : null;
    }
    return null;
}

/* Scroll the nearest part of the page that can still move in that direction. */
function scrollToward(el, dir, doc, win) {
    const dx = dir === 'left' ? -1 : dir === 'right' ? 1 : 0;
    const dy = dir === 'up' ? -1 : dir === 'down' ? 1 : 0;
    const root = doc.scrollingElement || doc.documentElement;
    for (let node = el && el !== doc.body ? el.parentElement : doc.querySelector('main'); node; node = node.parentElement) {
        const last = node === root || node === doc.body || node === doc.documentElement;
        const box = last ? root : node;
        const style = last ? null : win.getComputedStyle(box);
        const scrolls = last || /(auto|scroll)/.test(dy ? style.overflowY : style.overflowX);
        const room = dy
            ? (dy > 0 ? box.scrollHeight - box.clientHeight - box.scrollTop : box.scrollTop)
            : (dx > 0 ? box.scrollWidth - box.clientWidth - Math.abs(box.scrollLeft) : Math.abs(box.scrollLeft));
        if (scrolls && room > 1) {
            box.scrollBy({ left: dx * box.clientWidth * 0.4, top: dy * box.clientHeight * 0.4, behavior: glide(win) });
            return true;
        }
        if (last) break;
    }
    return false;
}

/* The place of the last control a key was pressed on, for each page (lane F29-W2). A press of OK
   often removes the pressed control: an Add button becomes a mark, a vote row closes. The focus then
   falls to the body. The next arrow goes on from that place, not from the top of the page. */
const lastPlace = new WeakMap();
const pathOf = win => { try { return String(win.location?.pathname ?? ''); } catch { return ''; } };
const scrollOf = win => ({ x: Number(win.scrollX) || 0, y: Number(win.scrollY) || 0 });

function notePlace(doc, win) {
    const el = doc.activeElement;
    if (!el || el === doc.body || el === doc.documentElement || !visible(el)) return;
    lastPlace.set(doc, { box: plainBox(el.getBoundingClientRect()), scroll: scrollOf(win), path: pathOf(win) });
}

/* The remembered box in the view as it is now, or null on another page. */
function placeNow(doc, win) {
    const p = lastPlace.get(doc);
    if (!p || p.path !== pathOf(win)) return null;
    const now = scrollOf(win), dx = p.scroll.x - now.x, dy = p.scroll.y - now.y;
    return { left: p.box.left + dx, right: p.box.right + dx, top: p.box.top + dy, bottom: p.box.bottom + dy };
}

/** The control whose middle is nearest to the middle of `box`, or null. Exported for tests. */
export function nearestTo(box, boxes) {
    if (!box || !Array.isArray(boxes)) return -1;
    const mx = (box.left + box.right) / 2, my = (box.top + box.bottom) / 2;
    let best = -1, bestD = Infinity;
    for (let i = 0; i < boxes.length; i++) {
        const b = boxes[i];
        if (!b) continue;
        const d = Math.hypot((b.left + b.right) / 2 - mx, (b.top + b.bottom) / 2 - my);
        if (d < bestD) { best = i; bestD = d; }
    }
    return best;
}

/* The part of the page that holds `el` and does not hold the focused control: the largest box
   around `el` that stands apart from it. A sidebar is such a part for a control of the content.
   Null when `el` has no such part (the two are direct neighbours in one row or one grid). */
function partBeside(el, active, layer) {
    let part = null;
    for (let node = el.parentElement; node && node !== layer && !node.contains(active); node = node.parentElement) part = node;
    const r = part?.getBoundingClientRect?.();
    return r && r.right > r.left && r.bottom > r.top ? plainBox(r) : null;
}

/* The box of a control for a press to the side: only the part its scrolling boxes show (W-1110). A control
   that is scrolled out of sight stands in no row: Right from Back went to a choice behind the button bar,
   and Next could not be reached. Null when nothing of the control shows. */
function shownBox(el, active) {
    const r = plainBox(el.getBoundingClientRect());
    for (let node = el.parentElement; node && !node.contains(active); node = node.parentElement) {
        if (!(node.scrollHeight > node.clientHeight + 1)) continue;
        const b = node.getBoundingClientRect();
        // A box that lets its content stand out (overflow visible) hides nothing.
        if (!/(auto|scroll|hidden|clip)/.test(node.ownerDocument?.defaultView?.getComputedStyle(node)?.overflowY || '')) continue;
        r.top = Math.max(r.top, b.top);
        r.bottom = Math.min(r.bottom, b.bottom);
        if (!(r.bottom > r.top)) return null;
    }
    return r;
}

/* Where an Up or Down press starts (W-1110). The words scroll before the focus moves on, so the focused control
   can stand out of sight. The press then starts from the edge of the scrolling box it went behind. Without
   this, Up from a choice behind the button bar went down to Back. */
function pressFrom(active, dir, win) {
    const r = plainBox(active.getBoundingClientRect());
    if (dir !== 'up' && dir !== 'down') return r;
    for (let node = active.parentElement; node && !['BODY', 'HTML'].includes(tagOf(node)); node = node.parentElement) {
        if (!(node.scrollHeight > node.clientHeight + 1) || !/(auto|scroll)/.test(win.getComputedStyle?.(node)?.overflowY || '')) continue;
        const b = node.getBoundingClientRect();
        if (r.top >= b.bottom) return { ...r, top: b.bottom - 1, bottom: b.bottom };
        if (r.bottom <= b.top) return { ...r, top: b.top, bottom: b.top + 1 };
    }
    return r;
}

/* The control an arrow is giving the focus to right now. It is set only for the time of that one
   focus call, so a focus by touch, by a page or by the Tab key is never taken for the remote. */
let arriving = null;

/** True while an arrow of the remote gives the focus to `el`. The on-screen keyboard stays closed then. */
export function focusByRemote(el) {
    return !!el && arriving === el;
}

const canPress = el => !el.disabled && el.getAttribute?.('aria-disabled') !== 'true';
const sameRow = (a, b) => Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > EDGE;

function move(e, dir, doc, win) {
    const active = doc.activeElement;
    const tag = tagOf(active), type = typeOf(active);
    const sideways = dir === 'left' || dir === 'right';
    // A player uses left and right itself, and a slider does so after OK (lib/sliderHold.js).
    if (sideways && (sliderHeld(active) || tag === 'VIDEO' || tag === 'AUDIO')) return null;
    letSliderGo(active);
    const layer = topLayer(doc);
    const scope = layer || doc;
    const all = [...scope.querySelectorAll(FOCUSABLE)].filter(el => canFocus(el, win));
    const held = active && active !== doc.body && active !== doc.documentElement && visible(active) && (!layer || layer.contains(active));
    let target = null;
    if (held) {
        const others = all.filter(el => el !== active);
        const at = pickInDirection(pressFrom(active, dir, win), others.map(el => (sideways ? shownBox(el, active) : plainBox(el.getBoundingClientRect()))), dir,
            sideways ? others.map(el => partBeside(el, active, layer)) : null);
        target = at >= 0 ? others[at] : null;
        // Down from a choice into the row of Back and Next goes to Next. The nearest one was Back, so a person who
        // chose a language and pressed Down and OK went back to the start (Discovery, 2026-12-31).
        if (dir === 'down' && target && !target.matches?.('[data-tv-next]')) {
            const r = target.getBoundingClientRect();
            target = others.find(el => el.matches?.('[data-tv-next]') && canPress(el) && sameRow(el.getBoundingClientRect(), r)) || target;
        }
        // Nothing on the screen on that side: then a control that is scrolled out of sight in a column of its own.
        // Say it again under a long line of the assistant had no other way in (W-1110).
        if (!target && sideways) {
            const from = plainBox(active.getBoundingClientRect()), mid = (from.left + from.right) / 2;
            const beside = others.filter(el => { const p = partBeside(el, active, layer); return p && (dir === 'left' ? p.right <= mid : p.left >= mid); });
            const next = pickInDirection(from, beside.map(el => plainBox(el.getBoundingClientRect())), dir, beside.map(el => partBeside(el, active, layer)));
            target = next >= 0 ? beside[next] : null;
        }
    } else {
        // Nothing has the focus yet: start at the first control on the screen, in the page body when it has one.
        const onScreen = all.filter(el => {
            const r = el.getBoundingClientRect();
            return r.bottom > 0 && r.right > 0 && r.top < win.innerHeight && r.left < win.innerWidth;
        });
        // The focused control went away: go on from its place. Else the first control of the page body.
        const place = placeNow(doc, win);
        const near = place ? nearestTo(place, onScreen.map(el => plainBox(el.getBoundingClientRect()))) : -1;
        target = (near >= 0 ? onScreen[near] : null) || onScreen.find(el => el.closest('main, [role="main"]')) || onScreen[0] || null;
    }
    const box = held && target ? readFirst(active, target, dir, win) : null;
    if (box) {
        e.preventDefault();
        box.scrollBy?.({ left: 0, top: (dir === 'down' ? 1 : -1) * box.clientHeight * 0.6, behavior: glide(win) });
        return 'scroll';
    }
    if (target) {
        e.preventDefault();
        arriving = target;
        try { target.focus({ preventScroll: true }); } finally { arriving = null; }
        // This also scrolls every scrolling box around the control, so the control is in view.
        target.scrollIntoView?.({ block: 'nearest', inline: 'nearest' });
        return 'move';
    }
    // No control that way. A form control must not change its value on an arrow, so the page is scrolled here.
    if (held && ['INPUT', 'SELECT', 'TEXTAREA'].includes(tag)) {
        e.preventDefault();
        scrollToward(active, dir, doc, win);
        return 'scroll';
    }
    return null; // the browser scrolls the page
}

/* ---- A long press of Enter is the voice key of a remote that has none (work row W-0924).
   Enter on a link or a button is held here: the control is pressed when the key comes up, and
   the assistant opens when the key stays down for HOLD_MS. Enter with nothing in focus is held
   the same way and presses nothing. Every other Enter acts at once, as before.
   A device that sends no key-up message would never press a control. Two presses in a row with
   no key-up between them show such a device: from then on Enter is left to the browser again. */
const HELD_BY_ENTER = 'a[href], button, summary';
let hold = null;      // { el, win, timer, fired, onUp } while Enter is down
let noKeyUp = false;  // true on a device that sends no key-up message

function endHold() {
    if (!hold) return;
    hold.win.clearTimeout(hold.timer);
    hold.win.removeEventListener?.('keyup', hold.onUp, true);
    hold = null;
}

function holdEnter(e, el, win, doc = null) {
    if (hold) {
        if (e.repeat) { e.preventDefault(); return 'hold'; }
        // A second press with no key-up before it: this device sends none.
        endHold();
        noKeyUp = true;
    }
    if (noKeyUp || e.repeat || typeof win.setTimeout !== 'function' || typeof win.addEventListener !== 'function') return null;
    e.preventDefault();
    const mine = { el, win, fired: false };
    mine.onUp = up => {
        if (up.key !== 'Enter' || hold !== mine) return;
        endHold();
        // A short press: the control is pressed now. After a long press the assistant already opened.
        if (!mine.fired && mine.el && mine.el.isConnected !== false && !mine.el.disabled) {
            mine.el.click();
            if (doc) keepFocusAfterPress(mine.el, doc, win);
        }
    };
    mine.timer = win.setTimeout(() => {
        if (hold !== mine) return;
        mine.fired = true;
        askVoice(win);
    }, HOLD_MS);
    win.addEventListener('keyup', mine.onUp, true);
    hold = mine;
    return 'hold';
}

/* ---- The focus after OK (W-0582; seen on a box display: "after OK on Camera the focus is lost").
   A press of OK often switches the pressed control off for a moment, or takes it away: Join room
   becomes the call controls, a button waits for the camera. The browser then gives the focus to the
   page body, and a person with a remote sees no place on the page. For a short time after a press
   the focus is given back when nothing has it: to the same control as soon as it can take it again,
   and after a second to the control nearest to its place. A focus that a page, a layer or the
   person set in that time is never taken away. */
export const FOCUS_RETURN_MS = [150, 450, 1000, 1800, 3200];
const NEAREST_FROM = 2; // from this check on, the nearest control may take the focus
let focusWatch = null;

function keepFocusAfterPress(el, doc, win) {
    if (!el || el === doc.body || el === doc.documentElement) return;
    if (typeof win.setTimeout !== 'function' || !el.matches?.(HELD_BY_ENTER)) return;
    const mine = { path: pathOf(win) };
    focusWatch = mine;
    const check = i => {
        if (focusWatch !== mine || pathOf(win) !== mine.path) return;
        const now = doc.activeElement;
        // Something has the focus: the page, a layer or the person chose it. The watch ends.
        if (now && now !== doc.body && now !== doc.documentElement) { focusWatch = null; return; }
        if (!keyboardOpen(doc)) {
            const layer = topLayer(doc);
            let target = el.isConnected !== false && (!layer || layer.contains(el)) && canFocus(el, win) ? el : null;
            if (!target && i >= NEAREST_FROM) {
                const place = placeNow(doc, win);
                const all = place ? [...(layer || doc).querySelectorAll(FOCUSABLE)].filter(c => canFocus(c, win)) : [];
                const near = place ? nearestTo(place, all.map(c => plainBox(c.getBoundingClientRect()))) : -1;
                target = near >= 0 ? all[near] : null;
            }
            if (target) {
                focusWatch = null;
                arriving = target;
                try { target.focus({ preventScroll: true }); } finally { arriving = null; }
                return;
            }
        }
        if (i + 1 < FOCUS_RETURN_MS.length) win.setTimeout(() => check(i + 1), FOCUS_RETURN_MS[i + 1] - FOCUS_RETURN_MS[i]);
        else focusWatch = null;
    };
    win.setTimeout(() => check(0), FOCUS_RETURN_MS[0]);
}

/** For tests: forget a held Enter and what was learned about the device. */
export function resetEnterHold() { endHold(); noKeyUp = false; focusWatch = null; }

function activate(e, doc, win) {
    const el = doc.activeElement;
    if (!el || el === doc.body) return holdEnter(e, null, win);
    const tag = tagOf(el), type = typeOf(el);
    if (keyboardWanted(true, el)) {
        // A page with no on-screen keyboard keeps its own Enter: the key is taken only when a keyboard opened.
        if (!tellKeyboard(doc, win, { kind: 'open', field: el })) return null;
        e.preventDefault();
        return 'keyboard';
    }
    if (pressSlider(el)) { e.preventDefault(); return 'activate'; }
    if (tag === 'INPUT' && (type === 'checkbox' || type === 'radio')) {
        e.preventDefault();
        el.click();
        return 'activate';
    }
    if (tag === 'SELECT' || (tag === 'INPUT' && ['date', 'time', 'datetime-local', 'month', 'week', 'color', 'file'].includes(type))) {
        e.preventDefault();
        try { if (typeof el.showPicker === 'function') el.showPicker(); else el.click(); } catch { el.click(); }
        return 'activate';
    }
    // A link and a button are pressed when the key comes up. Other controls act on Enter by themselves.
    return el.matches?.(HELD_BY_ENTER) ? holdEnter(e, el, win, doc) : null;
}

/** The page above this one: the address with its last part removed. Null on the home page. */
export function parentPath(path) {
    const parts = String(path || '').split('/').filter(Boolean);
    if (!parts.length) return null;
    return '/' + parts.slice(0, -1).join('/');
}

/**
 * THE ONE OWNER OF "GO BACK" (lane E1). The page before this one, when the browser holds one.
 * With no page before (the address was opened directly), the page above this one. Returns 'back',
 * 'up', or null on the home page with no page before. The Back key of a remote, Escape on a
 * television, the Go back control of the error page and of the start-failure notice all call this.
 */
export function goBack(win = globalThis.window) {
    if (!win) return null;
    if (win.history?.length > 1) {
        win.history.back();
        return 'back';
    }
    const up = parentPath(win.location?.pathname);
    if (up === null) return null;
    win.location.assign(up);
    return 'up';
}

function back(e, doc, win) {
    // Back lets go of a slider first.
    if (doc.activeElement?.dataset?.held !== undefined) { e.preventDefault(); letSliderGo(doc.activeElement); return 'slider'; }
    const layer = topLayer(doc) || [...doc.querySelectorAll('details.popover[open]')].pop() || null;
    if (!layer) {
        const went = goBack(win);
        if (went) e.preventDefault();
        return went;
    }
    // The page closes its own layer on Escape. A remote's Back key is passed on as Escape.
    if (e.key !== 'Escape') {
        e.preventDefault();
        (doc.activeElement || doc.body).dispatchEvent(new win.KeyboardEvent('keydown', { key: 'Escape', code: 'Escape', bubbles: true, cancelable: true }));
    }
    // A layer of the browser's own kind that is still open after that is closed here.
    win.setTimeout(() => {
        if (!layer.isConnected) return;
        if (tagOf(layer) === 'DIALOG' && layer.open) {
            if (layer.dispatchEvent(new win.Event('cancel', { cancelable: true }))) layer.close();
        } else if (tagOf(layer) === 'DETAILS' && layer.open) {
            layer.removeAttribute('open');
            layer.querySelector('summary')?.focus();
        }
    }, 0);
    return 'layer';
}

/**
 * One key press on a television. `ctx.mode` is the device mode. Returns what was done, or null
 * when the key was left to the page and the browser. Outside the "tv" mode it returns null
 * before it looks at the page.
 */
export function tvKeydown(e, ctx = {}) {
    // Work row W-0924: the voice or assistant key of a remote opens the assistant drawer, and it listens.
    if (ctx.mode === 'tv' && isVoiceKey(e)) {
        if (!askVoice(ctx.win || window)) return null;
        e.preventDefault?.();
        return 'voice';
    }
    const intent = tvKeyIntent(ctx.mode, e);
    if (!intent) return null;
    const doc = ctx.doc || document, win = ctx.win || window;
    const active = doc.activeElement;
    if (active?.closest?.(OWN_KEYS)) return null;
    if ((!active || active === doc.body) && doc.querySelector('[data-jarvis-card]')) return null;
    if (keyboardOpen(doc)) {
        // The keyboard is up: the arrows move its cursor, Enter presses the key, Back puts it away.
        e.preventDefault();
        tellKeyboard(doc, win, intent.kind === 'move' ? { kind: 'move', dir: intent.dir } : { kind: intent.kind === 'activate' ? 'press' : 'close' });
        return 'keyboard';
    }
    notePlace(doc, win);
    if (intent.kind === 'move') return move(e, intent.dir, doc, win);
    if (intent.kind === 'activate') {
        const did = activate(e, doc, win);
        // Enter that the browser itself acts on (a device with no key-up message). A held Enter is watched when the key comes up.
        if (did === null) keepFocusAfterPress(active, doc, win);
        return did;
    }
    return back(e, doc, win);
}

/**
 * A click or a touch on a text field on a television opens the on-screen keyboard for it.
 * Outside the "tv" mode it returns false before it looks at the page.
 */
export function tvClick(e, ctx = {}) {
    if (ctx.mode !== 'tv' || !e) return false;
    const doc = ctx.doc || document, win = ctx.win || window;
    if (!keyboardWanted(true, e.target) || e.target.closest?.(UNREACHABLE)) return false;
    return tellKeyboard(doc, win, { kind: 'open', field: e.target });
}

/* ------------------------------------------------------------------ the phone as a remote (W-0923) */

/* The keys a phone sends as a remote, and the key of a television remote each one stands for. */
export const REMOTE_KEY_NAMES = { up: 'ArrowUp', down: 'ArrowDown', left: 'ArrowLeft', right: 'ArrowRight', enter: 'Enter', back: 'BrowserBack' };
const PRESSED_BY_ENTER = 'a[href], button, summary, [role="button"], [role="link"], [role="tab"], [role="menuitem"], [role="option"]';

/* Write into a field the way typing does, so the page sees the change. */
function writeField(el, value, caret, win) {
    const proto = tagOf(el) === 'TEXTAREA' ? win.HTMLTextAreaElement?.prototype : win.HTMLInputElement?.prototype;
    const set = proto ? Object.getOwnPropertyDescriptor(proto, 'value')?.set : null;
    if (set) set.call(el, value); else el.value = value;
    el.dispatchEvent(new win.Event('input', { bubbles: true }));
    try { el.setSelectionRange(caret, caret); } catch { /* A number field has no caret to set. */ }
}

/* The text field that has the focus, or null. */
function focusedField(doc) {
    const el = doc.activeElement;
    return el && keyboardWanted(true, el) && !el.closest?.('.osk') ? el : null;
}

function caretOf(el) {
    const end = String(el.value ?? '').length;
    try { return [el.selectionStart ?? end, el.selectionEnd ?? end]; } catch { return [end, end]; }
}

/**
 * Typed text from a phone goes into the text field that has the focus on the television, at the
 * place of the caret. The field keeps its own length limit. Returns 'text', or null when no text
 * field has the focus. The text is not read into a log and is kept nowhere but in the field.
 */
export function tvRemoteText(text, ctx = {}) {
    const doc = ctx.doc || document, win = ctx.win || window;
    const el = focusedField(doc);
    if (!el || typeof text !== 'string' || !text) return null;
    const [start, end] = caretOf(el);
    const now = String(el.value ?? '');
    const room = el.maxLength > 0 ? Math.max(0, el.maxLength - (now.length - (end - start))) : Infinity;
    const add = tagOf(el) === 'TEXTAREA' ? text : text.replace(/[\r\n]+/g, ' ');
    const put = room === Infinity ? add : add.slice(0, room);
    writeField(el, now.slice(0, start) + put + now.slice(end), start + put.length, win);
    return 'text';
}

/**
 * One key a phone sent as a remote. The key runs through tvKeydown, the one owner of the remote
 * keys, as a key of a television remote does. Three things differ, because no real key was pressed:
 *  - Enter on a link or a button presses it here (a real Enter is pressed by the browser).
 *  - Enter in a text field sends its form, as the Enter of the phone keyboard does.
 *  - An arrow with no control in that direction scrolls the page here.
 * A part of the page that keeps its own keys hears the key as a keydown message.
 * `delete` removes the character before the caret of the focused text field.
 * Returns what was done, or null.
 */
export function tvRemoteKey(name, ctx = {}) {
    const doc = ctx.doc || document, win = ctx.win || window;
    if (name === 'delete') {
        const el = focusedField(doc);
        if (!el) return null;
        const [start, end] = caretOf(el);
        const now = String(el.value ?? '');
        if (start === end && start === 0) return null;
        const from = start === end ? start - 1 : start;
        writeField(el, now.slice(0, from) + now.slice(end), from, win);
        return 'text';
    }
    const key = REMOTE_KEY_NAMES[name];
    if (!key) return null;
    const active = doc.activeElement;
    if (name === 'enter' && focusedField(doc) && !keyboardOpen(doc)) {
        const heard = active.dispatchEvent(new win.KeyboardEvent('keydown', { key: 'Enter', code: 'Enter', bubbles: true, cancelable: true }));
        if (heard && active.form) active.form.requestSubmit?.();
        return 'submit';
    }
    const e = { key, isTrusted: true, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
    let did = tvKeydown(e, { mode: 'tv', doc, win });
    // A key from a phone is a whole press, never a long one: a held Enter is let go at once.
    if (did === 'hold') { endHold(); did = null; }
    if (did !== null) return did;
    // The engine left the key to the page and the browser. No browser pressed a key, so the rest is done here.
    const target = active && active.isConnected !== false ? active : doc.body;
    const heard = target.dispatchEvent(new win.KeyboardEvent('keydown', { key: key === 'BrowserBack' ? 'Escape' : key, code: key === 'BrowserBack' ? 'Escape' : key, bubbles: true, cancelable: true }));
    if (!heard) return 'page';
    if (name === 'enter') {
        if (active && active !== doc.body && active.matches?.(PRESSED_BY_ENTER) && canFocus(active, win)) {
            active.click();
            return 'activate';
        }
        return null;
    }
    if (TV_DIRECTIONS[key] && !active?.closest?.(OWN_KEYS)) {
        return scrollToward(active && active !== doc.body ? active : null, TV_DIRECTIONS[key], doc, win) ? 'scroll' : null;
    }
    return null;
}
