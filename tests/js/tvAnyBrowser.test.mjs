// node --experimental-vm-modules --test tests/js/tvAnyBrowser.test.mjs
//
// TV INPUT ON A BROWSER THAT IS NOT A PAIRED DISPLAY (work row W-0582). The faults of the real run
// on a box display of 2026-12-22 (scripts/ops/fleet/desk_walk.mjs), one pin for each repair:
//   1. A page with no frame (the sign-in page) had the arrows and no on-screen keyboard: OK on a
//      text field did nothing. The app now keeps one keyboard at its root for those pages, on a
//      television only, and it stays away while a page keyboard is mounted.
//   2. The field stood under the open keyboard, so a person did not see what they typed. The page
//      now moves the field into the part of the screen above the keyboard, and gets room when it has none.
//   3. After OK on Camera or Share screen the focus was lost: the control was switched off while it
//      waited. The call controls now stay on and say they are busy, and for every other control
//      the focus is given back after a press when nothing has it.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { FOCUS_RETURN_MS, resetEnterHold, tvKeydown } from '../../resources/js/lib/tvInput.js';
import { liftAboveKeyboard } from '../../resources/js/lib/displayShell.js';
import { keyboardMounted, pageKeyboards } from '../../resources/js/lib/keyboardHosts.js';

const read = path => readFile(new URL(`../../${path}`, import.meta.url), 'utf8');

/* ---------------------------------------------------------------- 1. the keyboard of a page with no frame */

test('the app keeps one on-screen keyboard at its root for a page with no frame, on a television and on the screen of the box', async () => {
    const app = await read('resources/js/app.js');
    assert.match(app, /import RootTvKeyboard from '@\/Components\/Display\/RootTvKeyboard\.vue'/);
    assert.match(app, /render: \(\) => \[h\(NavigationProgress\), h\(App, props\), h\(BoxAway\), h\(VolumeLevel\), h\(PowerMenu\), h\(RootTvKeyboard\)\]/);
    const root = await read('resources/js/Components/Display/RootTvKeyboard.vue');
    assert.match(root, /<OnScreenKeyboard v-if="\(isTenFoot \|\| ownScreen\) && pageKeyboards === 0" root \/>/);
    assert.doesNotMatch(root, /innerWidth|matchMedia|kiosk/, 'it reads the device mode only: paired or not makes no difference');
    const kb = await read('resources/js/Components/Display/OnScreenKeyboard.vue');
    assert.match(kb, /const byTouch = \(\) => !!page\.props\.kiosk \|\| \(ownScreen && finger\)/, 'a finger on the screen of the box opens it, a mouse or a key does not');
    assert.match(kb, /if \(!props\.root\) unmounted = keyboardMounted\(\)/, 'a page keyboard says that it is mounted');
    assert.match(kb, /onBeforeUnmount\(\(\) => \{ unmounted\?\.\(\)/, 'and that it is gone');
    // The frame keeps its two page keyboards as they were.
    assert.match(await read('resources/js/Layouts/AppShellV2.vue'), /<OnScreenKeyboard v-if="page\.props\.kiosk" \/>/);
    assert.match(await read('resources/js/Components/Display/TvInputHost.vue'), /<OnScreenKeyboard v-if="isTenFoot && !page\.props\.kiosk" \/>/);
});

test('the root keyboard stays away while a page keyboard is mounted', () => {
    assert.equal(pageKeyboards.value, 0);
    const frame = keyboardMounted();
    const guest = keyboardMounted();
    assert.equal(pageKeyboards.value, 2);
    frame(); frame(); // a second call changes nothing
    assert.equal(pageKeyboards.value, 1);
    guest();
    assert.equal(pageKeyboards.value, 0, 'the page with no frame has the root keyboard again');
});

/* ---------------------------------------------------------------- 2. the field above the keyboard */

/* A page: the view is 1080 high, the keyboard 495. A scrolling box holds the field. */
function pageWith({ fieldTop, fieldHeight = 84, scrollTop = 0, scrollHeight = 2000, clientHeight = 800, rootScrollHeight = 1080 }) {
    const doc = { body: { tagName: 'BODY' }, documentElement: { tagName: 'HTML', style: {} } };
    const scroller = { tagName: 'DIV', style: { paddingBottom: '' }, scrollTop, scrollHeight, clientHeight, parentElement: doc.body, over: 'auto', pad: 24 };
    const plain = { tagName: 'DIV', style: {}, parentElement: scroller, over: 'visible' };
    const root = { tagName: 'HTML', style: { paddingBottom: '' }, scrollTop: 0, scrollHeight: rootScrollHeight, clientHeight: 1080, over: 'visible', pad: 0 };
    doc.scrollingElement = root;
    const start = scroller.scrollTop;
    const field = {
        parentElement: plain,
        // The field moves up by what its boxes scrolled.
        getBoundingClientRect() { const moved = (scroller.scrollTop - start) + root.scrollTop; return { top: fieldTop - moved, bottom: fieldTop - moved + fieldHeight }; },
    };
    // More room at the lower end of a box lets it scroll further.
    for (const s of [scroller, root]) {
        const base = s.scrollHeight;
        Object.defineProperty(s.style, 'paddingBottom', { get() { return this._p ?? ''; }, set(v) { this._p = v; s.scrollHeight = base + Math.max(0, (parseFloat(v) || 0) - s.pad); } });
    }
    const win = { innerHeight: 1080, document: doc, getComputedStyle: el => ({ overflowY: el.over ?? 'visible', paddingBottom: `${el.pad ?? 0}px` }) };
    return { doc, win, field, scroller, root };
}
const KEYBOARD = 495, FREE = 1080 - KEYBOARD;

test('a field under the keyboard is moved into the part of the screen above it', () => {
    // As on the box display: the field at 587, the keyboard from 585 down.
    const p = pageWith({ fieldTop: 587 });
    const undo = liftAboveKeyboard(p.field, KEYBOARD, p.win);
    const box = p.field.getBoundingClientRect();
    assert.ok(box.top >= 0 && box.bottom <= FREE, `the field stands above the keyboard (${box.top} to ${box.bottom}, free ${FREE})`);
    assert.equal(p.scroller.style.paddingBottom, '', 'the box had room: nothing was added');
    undo();
});

test('a field that already stands above the keyboard is left where it is', () => {
    const p = pageWith({ fieldTop: 200 });
    liftAboveKeyboard(p.field, KEYBOARD, p.win);
    assert.equal(p.scroller.scrollTop, 0);
    assert.equal(p.root.scrollTop, 0);
});

test('a page with no room to move gets the room for as long as the keyboard is open', () => {
    // The box is at its end already: it cannot scroll.
    const p = pageWith({ fieldTop: 700, scrollTop: 1200, scrollHeight: 2000, clientHeight: 800 });
    const undo = liftAboveKeyboard(p.field, KEYBOARD, p.win);
    assert.equal(p.scroller.style.paddingBottom, `${24 + KEYBOARD}px`, 'its own lower room plus the height of the keyboard');
    const box = p.field.getBoundingClientRect();
    assert.ok(box.top >= 0 && box.bottom <= FREE, `the field stands above the keyboard (${box.top} to ${box.bottom})`);
    undo();
    assert.equal(p.scroller.style.paddingBottom, '', 'the room goes when the keyboard closes');
});

test('the keyboard places the field when it opens and gives the room back when it closes', async () => {
    const kb = await read('resources/js/Components/Display/OnScreenKeyboard.vue');
    assert.match(kb, /watch\(field, settleField, \{ flush: 'post' \}\)/);
    assert.match(kb, /lower = liftAboveKeyboard\(el, root\.value\.getBoundingClientRect\(\)\.height, window\)/);
    assert.match(kb, /lower\?\.\(\); lower = null;\n    if \(!el\) return;/, 'a closed keyboard takes the room away');
    assert.doesNotMatch(kb, /scrollIntoView\?\.\(\{ block: 'center'/, 'the middle of the whole screen is under the keyboard: that way is gone');
    assert.equal(liftAboveKeyboard(null, KEYBOARD, {}) instanceof Function, true);
    assert.doesNotThrow(() => liftAboveKeyboard({ getBoundingClientRect: () => ({ top: 900, bottom: 950 }) }, 0, { document: {}, innerHeight: 1080 })());
});

/* ---------------------------------------------------------------- 3. the focus after OK */

function tvPage(controls) {
    const timers = [];
    const listeners = new Map();
    const body = { tagName: 'BODY' };
    const doc = { body, documentElement: { tagName: 'HTML' }, activeElement: body, querySelector: () => null,
        querySelectorAll: sel => (sel.startsWith('a[href]') ? controls : []), dispatchEvent: () => true };
    const win = {
        innerWidth: 1920, innerHeight: 1080, scrollX: 0, scrollY: 0, location: { pathname: '/civic/rooms/one' },
        getComputedStyle: () => ({ visibility: 'visible', display: 'block' }),
        setTimeout(fn, ms) { timers.push({ fn, ms, on: true }); return timers.length; },
        clearTimeout(id) { if (timers[id - 1]) timers[id - 1].on = false; },
        addEventListener(type, fn) { listeners.set(type, fn); },
        removeEventListener(type, fn) { if (listeners.get(type) === fn) listeners.delete(type); },
    };
    for (const c of controls) Object.assign(c, { focus() { doc.activeElement = c; c.focused = (c.focused ?? 0) + 1; } });
    return {
        doc, win, timers,
        ok() {
            const e = { key: 'Enter', isTrusted: true, preventDefault() {} };
            const did = tvKeydown(e, { mode: 'tv', doc, win });
            listeners.get('keyup')?.({ key: 'Enter' });
            return did;
        },
        /* The next timer that is still set runs. Returns its wait. */
        tick() { const t = timers.shift(); if (t?.on) t.fn(); return t?.ms; },
    };
}
const control = (name, top, over = {}) => ({
    name, tagName: 'BUTTON', type: 'button', disabled: false, isConnected: true, clicks: 0,
    getAttribute: () => null, closest: () => null, matches: sel => sel.split(',').some(s => s.trim() === 'button'),
    getBoundingClientRect: () => ({ left: 10, top, right: 210, bottom: top + 50 }), click() { this.clicks++; this.onClick?.(); },
    ...over,
});

test('a control that is switched off for a moment after OK gets the focus back', () => {
    resetEnterHold();
    const mic = control('mic', 100), camera = control('camera', 200);
    const page = tvPage([mic, camera]);
    // The page switches the control off while it waits, as a page may. The browser drops the focus.
    camera.onClick = () => { camera.disabled = true; page.doc.activeElement = page.doc.body; };
    page.doc.activeElement = camera;
    page.ok();
    assert.equal(camera.clicks, 1);
    // The hold timer of this press was cleared; the next timers are the focus checks.
    while (page.timers.length && !page.timers[0].on) page.timers.shift();
    assert.equal(page.tick(), FOCUS_RETURN_MS[0]);
    assert.equal(page.doc.activeElement, page.doc.body, 'still switched off: no other control takes the focus yet');
    camera.disabled = false; // the camera started
    page.tick();
    assert.equal(page.doc.activeElement, camera, 'the same control has the focus again');
    assert.equal(mic.focused ?? 0, 0);
    assert.equal(page.timers.filter(t => t.on).length, 0, 'the watch ended');
});

test('a control that goes away after OK: the control nearest to its place gets the focus after a second', () => {
    resetEnterHold();
    const join = control('join', 200), far = control('far', 900);
    const controls = [join, far];
    const page = tvPage(controls);
    const mic = control('mic', 210);
    join.onClick = () => { join.isConnected = false; controls.splice(0, 1, Object.assign(mic, { focus() { page.doc.activeElement = mic; } })); page.doc.activeElement = page.doc.body; };
    page.doc.activeElement = join;
    page.ok();
    while (page.timers.length && !page.timers[0].on) page.timers.shift();
    page.tick(); page.tick();
    assert.equal(page.doc.activeElement, page.doc.body, 'the first checks wait for the same control');
    page.tick();
    assert.equal(page.doc.activeElement, mic, 'the nearest control, not the far one');
});

test('a focus that the page or the person set after OK is never taken away', () => {
    resetEnterHold();
    const open = control('open', 200), inDialog = control('in the dialog', 500);
    const page = tvPage([open, inDialog]);
    open.onClick = () => { page.doc.activeElement = inDialog; }; // the page opened a layer and gave it the focus
    page.doc.activeElement = open;
    page.ok();
    while (page.timers.length && !page.timers[0].on) page.timers.shift();
    page.tick();
    assert.equal(page.doc.activeElement, inDialog);
    assert.equal(open.focused ?? 0, 0);
    assert.equal(page.timers.filter(t => t.on).length, 0, 'the watch ended at once');
});

test('the call controls stay on while they wait: they say busy and take no second press', async () => {
    const file = await read('resources/js/Components/Civic/Room/VoiceControls.vue');
    // The row of the call controls. The device pickers under it are not pressed controls.
    const from = file.indexOf('<template v-if="connected(connectionState)">');
    const vc = file.slice(from, file.indexOf('</template>', from));
    assert.ok(from > 0 && vc.includes('toggle-camera'));
    for (const [key, act] of [['mic', 'toggle-mic'], ['camera', 'toggle-camera'], ['screen', 'toggle-screen']]) {
        assert.doesNotMatch(vc, new RegExp(`:disabled="[^"]*mediaPending\\.${key}`), `${key}: not switched off while it waits`);
        assert.match(vc, new RegExp(`:aria-busy="mediaPending\\.${key} \\? 'true' : undefined"`));
        assert.match(vc, new RegExp(`@click="mediaPending\\.${key} \\|\\| emit\\('${act}'\\)"`));
    }
});

/* ---------------------------------------------------------------- 4. the lowest row of keys */

test('the keyboard stands above every bar at the bottom of a page', async () => {
    // Seen on the screen of Vinculum (2026-12-23): the Learn bar of the sign-in page covered Signs, Space and Hide.
    const level = css => [...css.matchAll(/position: fixed; inset-inline: 0; inset-block-end: [^;]+; z-index: (\d+)/g)].map(m => Number(m[1]));
    const bars = [...level(await read('resources/css/cga/components-v2.css')), ...level(await read('resources/css/cga/device-modes.css'))];
    assert.ok(bars.length >= 2, 'the bars are read');
    const kb = await read('resources/js/Components/Display/OnScreenKeyboard.vue');
    for (const name of ['osk', 'osk-ready']) {
        const mine = Number(new RegExp(`\\.${name} \\{[^}]*z-index: (\\d+)`).exec(kb)[1]);
        assert.ok(mine > Math.max(...bars), `.${name} is above the bars`);
    }
});
