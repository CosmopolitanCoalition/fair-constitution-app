// node --test tests/js/tvInput.test.mjs
//
// TV INPUT ON ANY PAGE (lib/tvInput.js, Components/Display/TvInputHost.vue, W-0582). Pins: the
// spatial pick finds the nearest control in each of the four directions and finds none when
// there is none, a control with no size or a disabled one is skipped, a remote key means
// something in tv mode only, and in the other four modes nothing is read and nothing is changed.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { DEVICE_MODES } from '../../resources/js/lib/deviceMode.js';
import { canFocus, pickInDirection, tvClick, tvKeydown, tvKeyIntent } from '../../resources/js/lib/tvInput.js';

const box = (left, top, width = 100, height = 40) => ({ left, top, right: left + width, bottom: top + height });

// A made-up screen: one control in the middle, one on each side, one far corner.
const middle = box(500, 300);
const around = {
    left: box(300, 300),
    right: box(700, 300),
    up: box(500, 200),
    down: box(500, 400),
    corner: box(1500, 900),
};
const names = Object.keys(around);
const pick = (from, dir, set = around) => {
    const keys = Object.keys(set);
    const at = pickInDirection(from, keys.map(k => set[k]), dir);
    return at < 0 ? null : keys[at];
};

test('the arrow goes to the nearest control in that direction', () => {
    assert.equal(pick(middle, 'right'), 'right');
    assert.equal(pick(middle, 'left'), 'left');
    assert.equal(pick(middle, 'up'), 'up');
    assert.equal(pick(middle, 'down'), 'down');
    assert.equal(names.length, 5);
});

test('with no control in that direction the pick is nothing', () => {
    assert.equal(pick(around.corner, 'right'), null);
    assert.equal(pick(around.corner, 'down'), null);
    assert.equal(pick(around.left, 'left'), null);
    assert.equal(pick(around.up, 'up'), null);
    assert.equal(pickInDirection(middle, [], 'right'), -1);
    assert.equal(pickInDirection(middle, [middle], 'right'), -1, 'the focused control is not its own neighbour');
    assert.equal(pickInDirection(middle, Object.values(around), 'sideways'), -1);
});

test('a control in line wins over a nearer one that starts beside the focused control', () => {
    // Two buttons in one bar, the second a little taller. Down goes to the row below, not sideways.
    const bar = { tall: { left: 610, top: 300, right: 710, bottom: 350 }, below: box(500, 420) };
    assert.equal(pick(middle, 'down', bar), 'below');
    // A control off to the side is still reached when nothing is in line.
    assert.equal(pick(middle, 'down', { aside: box(900, 500) }), 'aside');
});

test('of two controls in line the closer one is picked, and a tie goes to the better aligned one', () => {
    assert.equal(pick(middle, 'right', { far: box(1100, 300), near: box(700, 300) }), 'near');
    assert.equal(pick(middle, 'down', { offLeft: box(430, 400), straight: box(500, 400) }), 'straight');
});

test('a control inside the focused box is reached, the box around it is not', () => {
    const card = { left: 0, top: 0, right: 600, bottom: 400 };
    const inner = box(400, 300);
    assert.equal(pickInDirection(card, [inner], 'right'), 0);
    assert.equal(pickInDirection(inner, [card], 'left'), -1);
});

test('a control with no size is skipped', () => {
    const flat = { left: 700, top: 300, right: 700, bottom: 300 };
    assert.equal(pickInDirection(middle, [flat, around.corner], 'down'), 1);
    assert.equal(pickInDirection(middle, [flat, around.corner], 'right'), -1, 'right never goes down a row (lane E1)');
});

test('hidden and disabled controls cannot take the focus', () => {
    const el = (over = {}) => ({
        tagName: 'BUTTON', type: 'button', disabled: false, attrs: {}, under: null,
        getAttribute(name) { return this.attrs[name] ?? null; },
        closest() { return this.under; },
        getBoundingClientRect() { return box(10, 10); },
        ...over,
    });
    const win = { getComputedStyle: e => e.style || { visibility: 'visible', display: 'block' } };
    assert.equal(canFocus(el(), win), true);
    assert.equal(canFocus(el({ disabled: true }), win), false);
    assert.equal(canFocus(el({ attrs: { 'aria-disabled': 'true' } }), win), false);
    assert.equal(canFocus(el({ attrs: { tabindex: '-1' } }), win), false);
    assert.equal(canFocus(el({ under: {} }), win), false, 'inside a hidden or switched-off part');
    assert.equal(canFocus(el({ getBoundingClientRect: () => ({ left: 0, top: 0, right: 0, bottom: 0 }) }), win), false);
    assert.equal(canFocus(el({ style: { visibility: 'hidden', display: 'block' } }), win), false);
    assert.equal(canFocus(el({ tagName: 'INPUT', type: 'hidden' }), win), false);
    assert.equal(canFocus(null, win), false);
    // A control of a closed menu has a box with a size, but the browser does not draw it (box display, 2026-12-20).
    assert.equal(canFocus(el({ checkVisibility: () => false }), win), false, 'a control the browser does not draw');
    assert.equal(canFocus(el({ checkVisibility: () => true }), win), true);
});

test('a remote key means something in tv mode', () => {
    assert.deepEqual(tvKeyIntent('tv', { key: 'ArrowRight' }), { kind: 'move', dir: 'right' });
    assert.deepEqual(tvKeyIntent('tv', { key: 'ArrowUp' }), { kind: 'move', dir: 'up' });
    assert.deepEqual(tvKeyIntent('tv', { key: 'Enter' }), { kind: 'activate' });
    assert.deepEqual(tvKeyIntent('tv', { key: 'Escape' }), { kind: 'back' });
    assert.deepEqual(tvKeyIntent('tv', { key: 'GoBack' }), { kind: 'back' });
    assert.deepEqual(tvKeyIntent('tv', { key: 'Unidentified', keyCode: 461 }), { kind: 'back' });
    assert.equal(tvKeyIntent('tv', { key: 'a' }), null);
    assert.equal(tvKeyIntent('tv', { key: 'ArrowRight', defaultPrevented: true }), null, 'a page that handled the key keeps it');
    assert.equal(tvKeyIntent('tv', { key: 'ArrowRight', ctrlKey: true }), null);
    assert.equal(tvKeyIntent('tv', { key: 'Enter', isTrusted: false }), null, 'a key made by a script is not a remote');
});

test('it does nothing outside tv mode', () => {
    // The event and the page throw when touched. No page is given to node, so a read of it would throw too.
    const untouchable = new Proxy({}, { get(_, name) { throw new Error(`the page was read: ${String(name)}`); } });
    const key = name => ({ key: name, preventDefault() { throw new Error('the key was taken'); }, target: untouchable });
    for (const mode of DEVICE_MODES.filter(m => m !== 'tv').concat([undefined, null, ''])) {
        for (const name of ['ArrowRight', 'ArrowLeft', 'ArrowUp', 'ArrowDown', 'Enter', 'Escape', 'GoBack']) {
            assert.equal(tvKeyIntent(mode, key(name)), null);
            assert.equal(tvKeydown(key(name), { mode, doc: untouchable, win: untouchable }), null);
        }
        assert.equal(tvClick({ target: untouchable }, { mode, doc: untouchable, win: untouchable }), false);
    }
    assert.equal(tvKeydown({ key: 'ArrowRight' }), null, 'no mode given is not tv mode');
});

test('in tv mode the arrow moves the focus and takes the key', () => {
    const made = (name, rect) => ({
        name, tagName: 'BUTTON', type: 'button', disabled: false, focused: false,
        getAttribute: () => null, closest: () => null, getBoundingClientRect: () => rect,
        focus() { this.focused = true; }, scrollIntoView() { this.shown = true; },
    });
    const a = made('a', middle), b = made('b', around.right), c = made('c', around.down);
    const doc = {
        body: {}, documentElement: {}, activeElement: a,
        querySelector: () => null,
        querySelectorAll: sel => (sel.startsWith('a[href]') ? [a, b, c] : []),
    };
    const win = { innerWidth: 1920, innerHeight: 1080, getComputedStyle: () => ({ visibility: 'visible', display: 'block' }) };
    let taken = 0;
    const out = tvKeydown({ key: 'ArrowRight', preventDefault() { taken++; } }, { mode: 'tv', doc, win });
    assert.equal(out, 'move');
    assert.equal(b.focused, true);
    assert.equal(b.shown, true, 'the control is scrolled into view');
    assert.equal(c.focused, false);
    assert.equal(taken, 1);
    // Nothing to the left: the key is left to the browser.
    assert.equal(tvKeydown({ key: 'ArrowLeft', preventDefault() { taken++; } }, { mode: 'tv', doc, win }), null);
    assert.equal(taken, 1);
});

test('down into the row of Back and Next goes to Next, and to Back while Next is off', () => {
    const made = (rect, next = false, off = null) => ({
        tagName: 'BUTTON', type: 'button', disabled: false, focused: false, matches: s => next && s === '[data-tv-next]',
        getAttribute: n => (n === 'aria-disabled' ? off : null), closest: () => null, getBoundingClientRect: () => rect,
        focus() { this.focused = true; }, scrollIntoView() {},
    });
    const box = (left, top, width, height) => ({ left, top, width, height, right: left + width, bottom: top + height });
    const win = { innerWidth: 1920, innerHeight: 1080, getComputedStyle: () => ({ visibility: 'visible', display: 'block' }) };
    for (const off of [null, 'true']) {
        const row = made(box(630, 820, 1240, 90)), back = made(box(636, 978, 190, 76)), next = made(box(1668, 978, 190, 76), true, off);
        const doc = { body: {}, documentElement: {}, activeElement: row, querySelector: () => null, querySelectorAll: s => (s.startsWith('a[href]') ? [row, back, next] : []) };
        tvKeydown({ key: 'ArrowDown', preventDefault() {} }, { mode: 'tv', doc, win });
        assert.deepEqual([back.focused, next.focused], off ? [true, false] : [false, true]);
    }
});

test('the host listens in tv mode only and mounts the shared keyboard', async () => {
    const host = await readFile(new URL('../../resources/js/Components/Display/TvInputHost.vue', import.meta.url), 'utf8');
    assert.match(host, /import \{ useDeviceMode \} from '@\/lib\/deviceMode'/);
    assert.match(host, /watch\(isTenFoot, on => bind\(!!on\), \{ immediate: true \}\)/);
    assert.match(host, /<OnScreenKeyboard v-if="isTenFoot && !page\.props\.kiosk" \/>/);
    assert.match(host, /html\[data-device="tv"\] :focus/);
    assert.doesNotMatch(host, /innerWidth|matchMedia/, 'the host does not read the window size itself');
    const lib = await readFile(new URL('../../resources/js/lib/tvInput.js', import.meta.url), 'utf8');
    const kb = await readFile(new URL('../../resources/js/Components/Display/OnScreenKeyboard.vue', import.meta.url), 'utf8');
    for (const text of [host, lib, kb]) {
        assert.doesNotMatch(text, /console\./, 'what a person types is never logged');
        assert.doesNotMatch(text, /type="password"/);
    }
});

test('Enter on a text field takes the key only when an on-screen keyboard opened', () => {
    const field = { tagName: 'INPUT', type: 'text', disabled: false, readOnly: false, dataset: {}, getAttribute: () => null, closest: () => null };
    const page = heard => {
        const sent = [];
        const doc = {
            body: {}, documentElement: {}, activeElement: field, sent,
            querySelector: () => null, querySelectorAll: () => [],
            // dispatchEvent answers false when a listener took the message, as the browser does.
            dispatchEvent(ev) { sent.push(ev.detail); return !heard; },
        };
        const win = { CustomEvent: class { constructor(name, init) { this.type = name; this.detail = init.detail; this.cancelable = init.cancelable; } } };
        return { doc, win };
    };
    let taken = 0;
    const key = () => ({ key: 'Enter', preventDefault() { taken++; } });
    const withKeyboard = page(true);
    assert.equal(tvKeydown(key(), { mode: 'tv', ...withKeyboard }), 'keyboard');
    assert.equal(taken, 1);
    assert.deepEqual(withKeyboard.doc.sent, [{ kind: 'open', field }]);
    const noKeyboard = page(false);
    assert.equal(tvKeydown(key(), { mode: 'tv', ...noKeyboard }), null, 'the page keeps its own Enter');
    assert.equal(taken, 1);
    assert.equal(tvClick({ target: field }, { mode: 'tv', ...noKeyboard }), false);
    assert.equal(tvClick({ target: field }, { mode: 'tv', ...withKeyboard }), true);
});
