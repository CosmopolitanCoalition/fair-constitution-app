// node --test tests/js/remoteActs.test.mjs
//
// THE PHONE AS A REMOTE AND A KEYBOARD FOR A TELEVISION (work row W-0923).
// lib/remoteActs.js, lib/tvInput.js (tvRemoteKey, tvRemoteText), Pages/Device/Remote.vue.
// Pins: the act kinds and the keys, the same on the node (ScreenActs.php); the screen runs the
// acts in order and once; each key runs through the TV input layer; text goes into the focused
// field; the phone page sends to the one chosen screen.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { REMOTE_KEYS, REMOTE_KINDS, REMOTE_TEXT_MAX, remoteBody, remoteUrl, runRemoteActs, textParts } from '../../resources/js/lib/remoteActs.js';
import { REMOTE_KEY_NAMES, tvRemoteKey, tvRemoteText } from '../../resources/js/lib/tvInput.js';

const read = rel => readFile(new URL('../../' + rel, import.meta.url), 'utf8');
const box = (left, top, width = 100, height = 40) => ({ left, top, right: left + width, bottom: top + height });

/* A made-up page: controls with a place, one of them focused. */
function pageOf(controls, focused = controls[0]) {
    const heard = [];
    const doc = {
        body: { dispatchEvent(ev) { heard.push(['body', ev.key]); return true; } }, documentElement: {}, activeElement: focused, heard,
        querySelector: () => null,
        querySelectorAll: sel => (sel.startsWith('a[href]') ? controls : []),
        dispatchEvent: () => true, // no on-screen keyboard listens
    };
    for (const c of controls) c.focus = () => { doc.activeElement = c; };
    const win = {
        innerWidth: 1920, innerHeight: 1080, scrollX: 0, scrollY: 0, location: { pathname: '/workspace' },
        getComputedStyle: () => ({ visibility: 'visible', display: 'block', overflowX: 'visible', overflowY: 'visible' }),
        KeyboardEvent: class { constructor(type, init) { this.type = type; Object.assign(this, init); } },
        Event: class { constructor(type, init) { this.type = type; Object.assign(this, init); } },
        CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init.detail; } },
        history: { length: 3, went: 0, back() { this.went++; } },
        setTimeout: fn => fn(),
    };
    return { doc, win };
}
const button = (name, rect) => ({
    name, tagName: 'BUTTON', type: 'button', disabled: false, clicks: 0, keys: [], isConnected: true,
    getAttribute: () => null, closest: () => null, matches: sel => sel.includes('button'), getBoundingClientRect: () => rect,
    scrollIntoView() {}, click() { this.clicks++; }, dispatchEvent(ev) { this.keys.push(ev.key); return true; }, parentElement: null,
});
const field = (value = '', over = {}) => ({
    tagName: 'INPUT', type: 'text', disabled: false, readOnly: false, dataset: {}, value, maxLength: -1, isConnected: true,
    selectionStart: value.length, selectionEnd: value.length, events: [], submits: 0,
    getAttribute: () => null, closest: () => null, matches: () => false, getBoundingClientRect: () => box(500, 300),
    setSelectionRange(a, b) { this.selectionStart = a; this.selectionEnd = b; },
    dispatchEvent(ev) { this.events.push(ev.type === 'keydown' ? 'keydown:' + ev.key : ev.type); return true; },
    form: null, parentElement: null, scrollIntoView() {}, ...over,
});

test('the act kinds and the keys are pinned, and the node holds the same lists', async () => {
    assert.deepEqual(REMOTE_KINDS, ['key', 'text']);
    assert.deepEqual(REMOTE_KEYS, ['up', 'down', 'left', 'right', 'enter', 'back', 'delete']);
    assert.equal(REMOTE_TEXT_MAX, 200);
    const php = await read('app/Services/Devices/ScreenActs.php');
    const list = name => JSON.parse(php.match(new RegExp(`const ${name} = (\\[[^\\]]*\\]);`))[1].replace(/'/g, '"'));
    assert.deepEqual(list('REMOTE_KINDS'), REMOTE_KINDS);
    assert.deepEqual(list('REMOTE_KEYS'), REMOTE_KEYS);
    assert.equal(Number(php.match(/const REMOTE_TEXT_MAX = (\d+);/)[1]), REMOTE_TEXT_MAX);
    // Every key but delete stands for one key of a television remote.
    assert.deepEqual(Object.keys(REMOTE_KEY_NAMES).sort(), REMOTE_KEYS.filter(k => k !== 'delete').sort());
});

test('the phone builds only the acts a remote sends', () => {
    assert.deepEqual(remoteBody('key', 'up'), { kind: 'key', value: 'up' });
    assert.deepEqual(remoteBody('text', 'hello'), { kind: 'text', value: 'hello' });
    for (const [kind, value] of [['key', 'F5'], ['key', ''], ['text', ''], ['text', 'x'.repeat(201)], ['navigate', '/workspace'], ['text', 7]]) {
        assert.equal(remoteBody(kind, value), null, `${kind} ${value}`);
    }
    assert.equal(remoteUrl('abc'), '/remote/abc');
    const parts = textParts('y'.repeat(450));
    assert.deepEqual(parts.map(p => p.length), [200, 200, 50]);
    assert.deepEqual(textParts(''), []);
});

test('the screen runs the acts in order, each once', () => {
    const did = [];
    const how = { ran: new Set(), key: k => { did.push('key:' + k); return 'move'; }, text: t => { did.push('text:' + t); return 'text'; } };
    const acts = [{ n: 'a', kind: 'key', key: 'down' }, { n: 'b', kind: 'text', text: 'milk' }, { n: 'c', kind: 'key', key: 'enter' }];
    assert.deepEqual(runRemoteActs(acts, how).map(r => r.n), ['a', 'b', 'c']);
    assert.deepEqual(did, ['key:down', 'text:milk', 'key:enter']);
    // The same acts arrive again. Nothing runs.
    assert.deepEqual(runRemoteActs(acts, how), []);
    // An act of another kind, an unknown key and an act with no name do nothing.
    assert.deepEqual(runRemoteActs([{ n: 'd', kind: 'navigate', href: '/x' }, { n: 'e', kind: 'key', key: 'F5' }, { kind: 'key', key: 'up' }, null], how), []);
    assert.deepEqual(runRemoteActs(null, how), []);
    assert.equal(did.length, 3);
});

test('an arrow from the phone moves the focus by the rules of the TV input layer', () => {
    const a = button('a', box(500, 300)), b = button('b', box(700, 300)), c = button('c', box(500, 400));
    const { doc, win } = pageOf([a, b, c]);
    assert.equal(tvRemoteKey('right', { doc, win }), 'move');
    assert.equal(doc.activeElement, b);
    assert.equal(tvRemoteKey('left', { doc, win }), 'move');
    assert.equal(doc.activeElement, a);
    assert.equal(tvRemoteKey('down', { doc, win }), 'move');
    assert.equal(doc.activeElement, c);
    // The whole run through the act reader: the same result.
    runRemoteActs([{ n: '1', kind: 'key', key: 'up' }], { doc, win });
    assert.equal(doc.activeElement, a);
    assert.equal(tvRemoteKey('F5', { doc, win }), null);
});

test('OK from the phone presses the focused control, and the page hears the key first', () => {
    const a = button('a', box(500, 300));
    const { doc, win } = pageOf([a]);
    assert.equal(tvRemoteKey('enter', { doc, win }), 'activate');
    assert.equal(a.clicks, 1);
    assert.deepEqual(a.keys, ['Enter']);
    // A page that takes the key keeps it: the control is not pressed a second time.
    a.dispatchEvent = () => false;
    assert.equal(tvRemoteKey('enter', { doc, win }), 'page');
    assert.equal(a.clicks, 1);
});

test('Back from the phone goes to the page before', () => {
    const a = button('a', box(500, 300));
    const { doc, win } = pageOf([a]);
    assert.equal(tvRemoteKey('back', { doc, win }), 'back');
    assert.equal(win.history.went, 1);
});

test('text from the phone goes into the focused field, and OK sends its form', () => {
    const f = field('mi');
    const { doc, win } = pageOf([f]);
    assert.equal(tvRemoteText('lk', { doc, win }), 'text');
    assert.equal(f.value, 'milk');
    assert.deepEqual(f.events, ['input'], 'the page is told as typing tells it');
    assert.equal(f.selectionStart, 4);
    // Delete removes the character before the caret.
    assert.equal(tvRemoteKey('delete', { doc, win }), 'text');
    assert.equal(f.value, 'mil');
    // The field keeps its own length limit.
    f.maxLength = 5;
    tvRemoteText('kshake', { doc, win });
    assert.equal(f.value, 'milks');
    // OK in a text field sends the form, as the Enter of a keyboard does.
    f.form = { requestSubmit() { f.submits++; } };
    assert.equal(tvRemoteKey('enter', { doc, win }), 'submit');
    assert.equal(f.submits, 1);
    assert.ok(f.events.includes('keydown:Enter'));
});

test('with no text field in focus the text goes nowhere', () => {
    const a = button('a', box(500, 300));
    const { doc, win } = pageOf([a]);
    assert.equal(tvRemoteText('hello', { doc, win }), null);
    assert.equal(tvRemoteKey('delete', { doc, win }), null);
    // A field that is read only takes no text.
    const locked = field('x', { readOnly: true });
    const p = pageOf([locked]);
    assert.equal(tvRemoteText('hello', p), null);
    assert.equal(locked.value, 'x');
});

test('the display takes the acts on its poll, and the phone page sends to the chosen screen', async () => {
    const overlay = await read('resources/js/Components/Jarvis/JarvisOverlay.vue');
    assert.match(overlay, /runRemoteActs\(j\.screen_keys, \{ doc: document, win: window, ran: ranRemote \}\)/);
    const node = await read('app/Http/Controllers/Personal/OverlayController.php');
    assert.match(node, /'screen_keys' => rescue\(fn \(\) => app\(\\App\\Services\\Devices\\ScreenActs::class\)->remoteNext\(\$r\), \[\], false\)/);
    const page = await read('resources/js/Pages/Device/Remote.vue');
    assert.match(page, /csrfFetch\(remoteUrl\(to\)/);
    assert.match(page, /@click="send\('key', k\)"/);
    assert.match(page, /send\('text', part\)/);
    assert.doesNotMatch(page, /type="password"/);
    for (const text of [page, await read('resources/js/lib/remoteActs.js')]) assert.doesNotMatch(text, /console\./, 'what a person types is never logged');
});
