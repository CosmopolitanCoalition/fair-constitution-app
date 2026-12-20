// node --experimental-vm-modules --test tests/js/remoteTextField.test.mjs
//
// A TEXT FIELD AND THE REMOTE (W-0582; the operator's report from a box display, 2026-12-20:
// "moving down a page with the remote, the focus reached a text box, the keyboard opened by
// itself and I could not move on").
//
// The real keyboard (Components/Display/OnScreenKeyboard.vue) is mounted on a stand-in page and
// the real key owners get the keys: lib/remoteKeys.js on a paired display, lib/tvInput.js on a
// television that is not paired. Pins, one test for each sentence of the repair:
//   1. an arrow that reaches a text field only gives it the focus and says it is a text field;
//   2. OK (Enter) opens the keyboard;
//   3. Back (Escape) closes the keyboard and the focus is still in the field;
//   4. with the keyboard closed the arrows move on to the next control.
// And what stays as it was: a touch on a text field of a paired display opens the keyboard at
// once (W-0555), and a person types with the keyboard (the done-when of W-0582).
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const READY = englishCatalogue()['c_personal.tvi_field_ready'];
const HINT = englishCatalogue()['c_personal.tvi_kb_hint'];

/* A stand-in page: a button, a text field under it, a button under that. */
async function pageWith({ kiosk }) {
    const listeners = {};
    const doc = {
        body: { tagName: 'BODY' }, documentElement: { tagName: 'HTML', dataset: {} }, activeElement: null, m: null, controls: [],
        addEventListener(name, fn) { (listeners[name] ??= []).push(fn); },
        removeEventListener(name, fn) { listeners[name] = (listeners[name] ?? []).filter(f => f !== fn); },
        // As in a browser: the answer is false when a listener took the message.
        dispatchEvent(ev) { for (const fn of [...(listeners[ev.type] ?? [])]) fn(ev); return !ev.defaultPrevented; },
        querySelector(sel) { return sel === '.osk' ? (keyboardNode() ? {} : null) : null; },
        querySelectorAll(sel) { return sel.startsWith('a[href]') ? doc.controls : []; },
    };
    doc.activeElement = doc.body;
    class Ev { constructor(type, init = {}) { this.type = type; Object.assign(this, init); this.defaultPrevented = false; } preventDefault() { this.defaultPrevented = true; } }
    class FieldBase { get value() { return this._v ?? ''; } set value(v) { this._v = v; } }
    const win = {
        innerWidth: 1920, innerHeight: 1080, scrollX: 0, scrollY: 0, location: { pathname: '/page' }, history: { length: 1, back() { win.wentBack = true; } },
        getComputedStyle: () => ({ visibility: 'visible', display: 'block', overflowY: 'visible', overflowX: 'visible' }),
        CustomEvent: Ev, KeyboardEvent: Ev, Event: Ev, HTMLInputElement: FieldBase, HTMLTextAreaElement: FieldBase,
        setTimeout: (fn, ms) => setTimeout(fn, ms), clearTimeout: id => clearTimeout(id), addEventListener() {}, removeEventListener() {}, dispatchEvent: () => true,
    };
    const control = (name, tagName, top, over = {}) => {
        const el = Object.assign(tagName === 'INPUT' ? new FieldBase() : {}, {
            // Vue keeps a page element as it is. A plain object would be wrapped, so the stand-in says the same.
            __v_skip: true,
            name, tagName, type: tagName === 'INPUT' ? 'text' : 'button', disabled: false, readOnly: false, dataset: {}, isConnected: true, maxLength: -1, events: [],
            getAttribute: () => null, closest: sel => (sel.split(/,\s*/).includes(tagName.toLowerCase()) ? el : null), matches: sel => tagName === 'BUTTON' && sel.includes('button'),
            getBoundingClientRect: () => ({ left: 100, top, right: 500, bottom: top + 50 }),
            scrollIntoView() {},
            focus() {
                if (doc.activeElement === el) return;
                const old = doc.activeElement;
                doc.activeElement = el;
                if (old && old !== doc.body) doc.dispatchEvent(new Ev('focusout', { target: old }));
                doc.dispatchEvent(new Ev('focusin', { target: el }));
            },
            blur() { if (doc.activeElement !== el) return; doc.activeElement = doc.body; doc.dispatchEvent(new Ev('focusout', { target: el })); },
            dispatchEvent(ev) { el.events.push(ev.type); return true; },
            setSelectionRange() {}, click() { el.clicked = (el.clicked ?? 0) + 1; },
            ...over,
        });
        doc.controls.push(el);
        return el;
    };
    const above = control('above', 'BUTTON', 100);
    const field = control('field', 'INPUT', 200);
    const below = control('below', 'BUTTON', 300);

    const stubs = {
        '@inertiajs/vue3': { usePage: () => ({ props: { kiosk } }) },
        '@/i18n/index.js': { LOCALES: [{ code: 'en' }] },
    };
    const loader = createLoader({ globals: { document: doc, window: win, KeyboardEvent: Ev, Event: Ev, CustomEvent: Ev }, stubs });
    const tv = await loader.load('resources/js/lib/tvInput.js', { module: true });
    // The keyboard names the two files with no ".js". It gets the same two modules the key owners use.
    stubs['@/lib/tvInput'] = { ...tv };
    stubs['@/lib/displayShell'] = { ...await loader.load('resources/js/lib/displayShell.js', { module: true }) };
    const { remoteKeys } = await loader.load('resources/js/lib/remoteKeys.js', { module: true });
    const Keyboard = await loader.load('resources/js/Components/Display/OnScreenKeyboard.vue');
    const m = mount(Keyboard);
    doc.m = m;
    function keyboardNode() { return doc.m?.find(n => n.props.class === 'osk')[0] ?? null; }
    await settle();

    /* One real key of the remote. A paired display hears it in remoteKeys, another television in tvKeydown. */
    const press = async (key) => {
        const e = { key, isTrusted: true, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
        const did = kiosk ? remoteKeys(e, doc, win) : tv.tvKeydown(e, { mode: 'tv', doc, win });
        await settle();
        // The keys of the keyboard the component drew: the cursor of the remote reads them.
        const kb = keyboardNode();
        if (kb && !kb.querySelectorAll) {
            kb.querySelectorAll = () => m.find(n => String(n.props.class ?? '').includes('osk-key') || n.props.class?.[0] === 'osk-key').map((n, i) => Object.assign(n, {
                dataset: { oskId: n.props['data-osk-id'] }, click: () => n.props.onClick?.({}),
                getBoundingClientRect: () => ({ left: i * 60, top: 0, right: i * 60 + 50, bottom: 50 }),
            }));
        }
        return { did, taken: e.defaultPrevented };
    };
    const touch = async (el) => {
        el.focus();
        doc.dispatchEvent(new Ev('click', { target: el }));
        await settle();
    };
    return { doc, win, m, above, field, below, press, touch, tv, open: () => !!keyboardNode(), readyLine: () => m.find(n => n.props.class === 'osk-ready').length === 1 };
}

for (const kiosk of [true, false]) {
    const where = kiosk ? 'a paired display' : 'a television that is not paired';

    test(`${where}: an arrow that reaches a text field only gives it the focus, and a line says it is a text field`, async () => {
        const p = await pageWith({ kiosk });
        p.above.focus();
        await settle();
        const out = await p.press('ArrowDown');
        assert.equal(out.did, 'move');
        assert.equal(p.doc.activeElement, p.field, 'the field has the focus');
        assert.equal(p.open(), false, 'the keyboard did not open by itself');
        assert.equal(p.readyLine(), true);
        assert.ok(p.m.text().includes(READY));
        assert.equal(READY, 'Text field. Press OK to type. Use the arrows to move on.');
        assert.equal(p.m.errors.length, 0, String(p.m.errors[0]));
        p.m.unmount();
    });

    test(`${where}: OK opens the keyboard for the field`, async () => {
        const p = await pageWith({ kiosk });
        p.above.focus();
        await p.press('ArrowDown');
        const out = await p.press('Enter');
        assert.equal(out.did, 'keyboard');
        assert.equal(out.taken, true);
        assert.equal(p.open(), true);
        assert.equal(p.doc.activeElement, p.field, 'the focus stays in the field');
        assert.equal(p.readyLine(), false);
        assert.ok(p.m.text().includes(HINT), 'the keyboard says how the remote works it');
        // The arrows now move the cursor of the keyboard, not the focus of the page.
        assert.equal((await p.press('ArrowDown')).did, 'keyboard');
        assert.equal(p.doc.activeElement, p.field);
        assert.equal(p.m.errors.length, 0, String(p.m.errors[0]));
        p.m.unmount();
    });

    test(`${where}: Back closes the keyboard and the focus is still in the field`, async () => {
        const p = await pageWith({ kiosk });
        p.above.focus();
        await p.press('ArrowDown');
        await p.press('Enter');
        const out = await p.press('Escape');
        assert.equal(out.did, 'keyboard');
        assert.equal(out.taken, true);
        assert.equal(p.open(), false);
        assert.equal(p.doc.activeElement, p.field);
        assert.equal(p.readyLine(), true, 'the line is back: OK opens the keyboard again');
        assert.equal(p.win.wentBack, undefined, 'Back closed the keyboard; it did not leave the page');
        assert.equal((await p.press('Enter')).did, 'keyboard');
        assert.equal(p.open(), true);
        assert.equal(p.m.errors.length, 0, String(p.m.errors[0]));
        p.m.unmount();
    });

    test(`${where}: with the keyboard closed the arrows move on to the next control`, async () => {
        const p = await pageWith({ kiosk });
        p.above.focus();
        await p.press('ArrowDown');
        // Straight through the field: down again reaches the control under it.
        const on = await p.press('ArrowDown');
        assert.equal(on.did, 'move');
        assert.equal(p.doc.activeElement, p.below);
        assert.equal(p.open(), false);
        assert.equal(p.readyLine(), false, 'the line goes with the field');
        // Back up into the field, open, close, and leave upward.
        await p.press('ArrowUp');
        assert.equal(p.doc.activeElement, p.field);
        await p.press('Enter');
        await p.press('Escape');
        assert.equal((await p.press('ArrowUp')).did, 'move');
        assert.equal(p.doc.activeElement, p.above);
        assert.equal(p.open(), false);
        assert.equal(p.m.errors.length, 0, String(p.m.errors[0]));
        p.m.unmount();
    });

    test(`${where}: a person opens a text field and types with the on-screen keyboard`, async () => {
        const p = await pageWith({ kiosk });
        p.above.focus();
        await p.press('ArrowDown');
        await p.press('Enter');
        await p.press('Enter'); // the cursor starts on the first key: 1
        await p.press('ArrowRight');
        await p.press('Enter'); // 2
        assert.equal(p.field.value, '12');
        assert.deepEqual(p.field.events, ['input', 'input'], 'the page is told as typing tells it');
        assert.equal(p.m.errors.length, 0, String(p.m.errors[0]));
        p.m.unmount();
    });
}

test('a paired display: a touch on a text field still opens the keyboard at once, and Back closes it', async () => {
    const p = await pageWith({ kiosk: true });
    await p.touch(p.field);
    assert.equal(p.open(), true, 'W-0555: the keyboard shows when a person touches a text field');
    assert.equal(p.readyLine(), false);
    assert.equal((await p.press('Escape')).did, 'keyboard');
    assert.equal(p.open(), false);
    assert.equal(p.doc.activeElement, p.field);
    // The field kept the focus, so no focus message comes with the next touch. The touch opens the keyboard again.
    await p.touch(p.field);
    assert.equal(p.open(), true);
    // The arrows of a remote then leave the field as above.
    await p.press('Escape');
    assert.equal((await p.press('ArrowDown')).did, 'move');
    assert.equal(p.doc.activeElement, p.below);
    assert.equal(p.m.errors.length, 0, String(p.m.errors[0]));
    p.m.unmount();
});

test('a television that is not paired: a focus that no arrow made opens no keyboard and shows no line', async () => {
    const p = await pageWith({ kiosk: false });
    p.field.focus(); // a page that puts the focus in its field
    await settle();
    assert.equal(p.open(), false);
    assert.equal(p.readyLine(), false);
    p.m.unmount();
});

test('focusByRemote is true only during the focus call of an arrow', async () => {
    const p = await pageWith({ kiosk: true });
    const seen = [];
    p.doc.addEventListener('focusin', e => seen.push([e.target.name, p.tv.focusByRemote(e.target)]));
    p.above.focus();
    await p.press('ArrowDown');
    assert.deepEqual(seen, [['above', false], ['field', true]]);
    assert.equal(p.tv.focusByRemote(p.field), false, 'not after the call');
    assert.equal(p.tv.focusByRemote(null), false);
    p.m.unmount();
});

test('on a paired display a form control passes the remote keys to the one owner; Backspace in a field stays a typing key', async () => {
    const p = await pageWith({ kiosk: true });
    p.field.focus();
    await settle();
    const { remoteKeys } = await import('../../resources/js/lib/remoteKeys.js');
    let taken = 0;
    assert.equal(remoteKeys({ key: 'Backspace', preventDefault() { taken++; } }, p.doc, p.win), null);
    assert.equal(taken, 0);
    assert.equal(p.win.wentBack, undefined);
    p.below.focus();
    assert.equal(remoteKeys({ key: 'Backspace', preventDefault() { taken++; } }, p.doc, p.win), 'back', 'on a button Backspace still goes back');
    assert.equal(p.win.wentBack, true);
    const src = await readFile(new URL('../../resources/js/lib/remoteKeys.js', import.meta.url), 'utf8');
    const kept = src.match(/closest\?\.\('(\[data-jarvis-card\][^']*)'\)\) return null/)[1];
    assert.equal(kept, '[data-jarvis-card], video, audio, [contenteditable="true"]', 'a field is not in the list of parts that keep every key');
    p.m.unmount();
});

test('the keyboard asks the remote layer before it opens on a focus', async () => {
    const kb = await readFile(new URL('../../resources/js/Components/Display/OnScreenKeyboard.vue', import.meta.url), 'utf8');
    assert.match(kb, /if \(focusByRemote\(e\.target\)\) \{[\s\S]*?return;\s*\}\s*ready\.value = null;\s*if \(keyboardWanted\(!!page\.props\.kiosk, e\.target\)\) openByTouch/);
    assert.match(kb, /class="osk-ready" role="status"/);
    assert.doesNotMatch(kb, /class="osk osk-ready"|class="osk-ready osk"/, 'the line is not an open keyboard for the TV input layer');
});
