// node --test tests/js/touchGestures.test.mjs
//
// TOUCH ON A DISPLAY (lib/touchGestures.js, W-0740, lane display-box). Behavioural pins with
// synthetic pointer events: a swipe from the top edge flips the quick bar, a swipe from the bottom
// edge flips the navigation bar, the edge band follows the screen size and the setting, a drag that
// starts on a text field or a video scrubber never fires, a mouse never fires, and a long press on
// an open app fires once after the set time and swallows the tap that ends it.
import assert from 'node:assert/strict';
import test from 'node:test';
import { TOUCH_DEFAULTS, createEdgeSwipe, createLongPress, edgeAt, edgeBand, keyIntent, ownsDrag, toggleBars, touchSettings } from '../../resources/js/lib/touchGestures.js';

const SCREEN = { width: 1920, height: 1080 };
const el = (tagName = 'DIV', attrs = {}, parentElement = null) => ({ tagName, attrs, parentElement });
const page = el('MAIN');
const p = (over = {}) => ({ pointerId: 1, pointerType: 'touch', isPrimary: true, clientX: 900, clientY: 500, target: page, ...over });

function swipe(settings = {}) {
    const fired = [];
    const s = createEdgeSwipe({ viewport: () => SCREEN, settings: () => settings, onEdge: e => fired.push(e) });
    return { s, fired };
}

test('the settings stay inside their range and fall back to the defaults', () => {
    assert.deepEqual(touchSettings({}), TOUCH_DEFAULTS);
    assert.deepEqual(touchSettings({ edge_pct: 99, long_press_ms: 5 }), { edgePct: 15, longPressMs: 300 });
    assert.deepEqual(touchSettings({ edgePct: 'x', longPressMs: null }), TOUCH_DEFAULTS);
});

test('the edge band is a share of the shorter side and never narrower than a fingertip', () => {
    assert.equal(edgeBand(SCREEN, { edgePct: 4 }), Math.round(1080 * 0.04));
    assert.equal(edgeBand(SCREEN, { edgePct: 10 }), 108);
    // A small screen still gets a band a finger can hit (7 mm at 96 CSS pixels to the inch).
    assert.equal(edgeBand({ width: 320, height: 240 }, { edgePct: 1 }), Math.round(7 * 96 / 25.4));
    assert.equal(edgeAt(5, SCREEN), 'top');
    assert.equal(edgeAt(1075, SCREEN), 'bottom');
    assert.equal(edgeAt(540, SCREEN), null);
});

test('a swipe down from the top edge flips the quick bar', () => {
    const { s, fired } = swipe();
    assert.equal(s.down(p({ clientY: 4 })), 'top');
    s.move(p({ clientY: 80 }));
    assert.equal(s.up(p({ clientY: 200 })), 'top');
    assert.deepEqual(fired, ['top']);
    assert.deepEqual(toggleBars({ quick: true, nav: true }, 'top'), { quick: false, nav: true });
    assert.deepEqual(toggleBars({ quick: false, nav: true }, 'top'), { quick: true, nav: true });
});

test('a swipe up from the bottom edge flips the navigation bar', () => {
    const { s, fired } = swipe();
    assert.equal(s.down(p({ clientY: 1078 })), 'bottom');
    assert.equal(s.up(p({ clientY: 880 })), 'bottom');
    assert.deepEqual(fired, ['bottom']);
    assert.deepEqual(toggleBars({}, 'bottom'), { quick: true, nav: false });
});

test('a short swipe, a sideways swipe, a swipe the wrong way and a swipe from the middle do nothing', () => {
    const { s, fired } = swipe();
    s.down(p({ clientY: 4 })); assert.equal(s.up(p({ clientY: 30 })), null);
    s.down(p({ clientY: 4 })); assert.equal(s.up(p({ clientY: 200, clientX: 1500 })), null);
    s.down(p({ clientY: 1078 })); assert.equal(s.up(p({ clientY: 1079 })), null);
    assert.equal(s.down(p({ clientY: 540 })), null); assert.equal(s.up(p({ clientY: 900 })), null);
    assert.deepEqual(fired, []);
});

test('a mouse, a second finger and a cancelled pointer never fire', () => {
    const { s, fired } = swipe();
    assert.equal(s.down(p({ clientY: 4, pointerType: 'mouse' })), null);
    assert.equal(s.down(p({ clientY: 4, isPrimary: false })), null);
    s.down(p({ clientY: 4 })); s.cancel(); assert.equal(s.up(p({ clientY: 300 })), null);
    s.down(p({ clientY: 4 })); assert.equal(s.up(p({ clientY: 300, pointerId: 2 })), null);
    assert.deepEqual(fired, []);
});

test('a drag on a text field or a video scrubber is never a gesture', () => {
    const scrubber = el('INPUT', { type: 'range' }, el('DIV', {}, el('VIDEO')));
    const slider = el('SPAN', {}, el('DIV', { role: 'slider' }));
    const editable = el('P', {}, el('DIV', { contenteditable: 'true' }));
    const opted = el('SPAN', {}, el('SECTION', { 'data-gesture': 'off' }));
    for (const target of [el('INPUT'), el('TEXTAREA'), scrubber, slider, editable, opted, el('SPAN', {}, el('VIDEO'))]) {
        assert.equal(ownsDrag(target), true);
        const { s, fired } = swipe();
        assert.equal(s.down(p({ clientY: 4, target })), null);
        assert.equal(s.up(p({ clientY: 300, target })), null);
        assert.deepEqual(fired, []);
    }
    assert.equal(ownsDrag(el('BUTTON', {}, page)), false);
});

test('the edge band follows the setting', () => {
    const { s } = swipe({ edgePct: 10 });
    assert.equal(s.down(p({ clientY: 100 })), 'top'); // inside a band of 108 pixels
    const { s: narrow } = swipe({ edgePct: 2 });
    assert.equal(narrow.down(p({ clientY: 100 })), null); // outside a band of 26 pixels
});

/* A clock a test turns by hand. */
function clock() {
    let now = 0, seq = 0;
    const jobs = new Map();
    return {
        timers: { set: (fn, ms) => { jobs.set(++seq, { fn, at: now + ms }); return seq; }, clear: id => jobs.delete(id) },
        tick(ms) {
            now += ms;
            for (const [id, j] of [...jobs]) if (j.at <= now) { jobs.delete(id); j.fn(); }
        },
    };
}

function press(settings = {}) {
    const c = clock();
    const fired = [];
    const lp = createLongPress({ viewport: () => SCREEN, settings: () => settings, timers: c.timers, onLongPress: (item, at) => fired.push([item, at]) });
    return { lp, c, fired };
}

test('a long press on an open app opens its menu once, after the set time', () => {
    const { lp, c, fired } = press({ longPressMs: 800 });
    assert.equal(lp.down(p({ clientX: 300, clientY: 60 }), 'tab:/workspace/calendar'), true);
    c.tick(700);
    assert.deepEqual(fired, []);
    c.tick(100);
    assert.deepEqual(fired, [['tab:/workspace/calendar', { x: 300, y: 60 }]]);
    assert.equal(lp.up(), true);
    // The tap that ended the press does not also open the app. The next tap does.
    assert.equal(lp.swallowClick(), true);
    assert.equal(lp.swallowClick(), false);
});

test('a short tap, a moving finger, a cancel and a mouse open no menu', () => {
    const { lp, c, fired } = press();
    lp.down(p(), 'a'); c.tick(200); assert.equal(lp.up(), false); c.tick(2000);
    lp.down(p(), 'b'); lp.move(p({ clientX: 960 })); c.tick(2000);
    lp.down(p(), 'c'); lp.cancel(); c.tick(2000);
    assert.equal(lp.down(p({ pointerType: 'mouse' }), 'd'), false); c.tick(2000);
    assert.equal(lp.down(p({ target: el('INPUT') }), 'e'), false); c.tick(2000);
    assert.deepEqual(fired, []);
    assert.equal(lp.swallowClick(), false);
});

test('a small finger wobble stays a press', () => {
    const { lp, c, fired } = press();
    lp.down(p(), 'a');
    assert.equal(lp.move(p({ clientX: 905, clientY: 503 })), true);
    c.tick(TOUCH_DEFAULTS.longPressMs);
    assert.equal(fired.length, 1);
});

test('the keyboard and the remote keep their own keys for the same actions', () => {
    const k = (over = {}) => ({ key: '', altKey: false, ctrlKey: false, metaKey: false, shiftKey: false, repeat: false, defaultPrevented: false, target: page, ...over });
    assert.equal(keyIntent(k({ key: 'ArrowDown', altKey: true })), 'top');
    assert.equal(keyIntent(k({ key: 'ArrowUp', altKey: true })), 'bottom');
    // A plain arrow belongs to the TV input path.
    assert.equal(keyIntent(k({ key: 'ArrowDown' })), null);
    assert.equal(keyIntent(k({ key: 'ContextMenu' }), { onOpenApp: true }), 'menu');
    assert.equal(keyIntent(k({ key: 'F10', shiftKey: true }), { onOpenApp: true }), 'menu');
    assert.equal(keyIntent(k({ key: 'Enter' }), { onOpenApp: true }), null);
    assert.equal(keyIntent(k({ key: 'ContextMenu' })), null);
    assert.equal(keyIntent(k({ key: 'ArrowDown', altKey: true, target: el('TEXTAREA') })), null);
    assert.equal(keyIntent(k({ key: 'ArrowDown', altKey: true, defaultPrevented: true })), null);
});
