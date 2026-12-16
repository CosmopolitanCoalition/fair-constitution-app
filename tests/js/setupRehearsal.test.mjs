// Setup flow wave V1 (W-0767, W-0769, design R4, R6, R7): the browser state of the setup
// rehearsal, the feedback block, and the page-only overrides of the secure address and the layout.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    ANSWERS_KEY, CLOCK_KEY, NOTES_KEY, PREFIX, START_URL, clearNotes, feedbackBlock, getAnswers, getNotes,
    listenAnswers, noteCount, rehearsalKeys, rehearsalUrl, reset, setClock, setNote,
} from '../../resources/js/lib/setupRehearsal.js';

/** A storage like window.localStorage that counts its writes. */
function fakeStorage(initial = {}) {
    const map = new Map(Object.entries(initial));
    const s = {
        writes: 0,
        get length() { return map.size; },
        key: (i) => [...map.keys()][i] ?? null,
        getItem: (k) => (map.has(k) ? map.get(k) : null),
        setItem: (k, v) => { s.writes++; map.set(k, String(v)); },
        removeItem: (k) => { s.writes++; map.delete(k); },
        clear: () => { s.writes++; map.clear(); },
        keys: () => [...map.keys()],
    };
    return s;
}

test('every key carries the one prefix', () => {
    assert.equal(PREFIX, 'setup.rehearsal.');
    for (const k of [NOTES_KEY, ANSWERS_KEY, CLOCK_KEY]) assert.ok(k.startsWith(PREFIX), k);
});

test('reset removes every key of the prefix and keeps the notes', () => {
    const s = fakeStorage({ 'cga.deviceMode': 'phone', 'other.key': 'x', [PREFIX + 'something']: '1' });
    setNote({ step: 'S1.2', title: 'What kind of box is this', variant: 'satellite', device: 'phone', state: null, verdict: 'change', text: 'Shorter words' }, s);
    setClock(120, s);
    const target = new EventTarget();
    const stop = listenAnswers(target, s);
    target.dispatchEvent(Object.assign(new Event('setup:answered'), { detail: { step: 'S1.3', body: { name: 'Sam' } } }));
    stop();
    assert.deepEqual(getAnswers(s), { 'S1.3': { name: 'Sam' } });
    assert.equal(rehearsalKeys(s).length, 4);

    assert.equal(reset(s), START_URL);
    assert.deepEqual(rehearsalKeys(s), [NOTES_KEY]);
    assert.equal(noteCount(s), 1);
    assert.equal(s.getItem('cga.deviceMode'), 'phone');
    assert.equal(s.getItem('other.key'), 'x');
    assert.deepEqual(getAnswers(s), {});
});

test('clear notes asks once and keeps the notes on a no', () => {
    const s = fakeStorage();
    setNote({ step: 'S1.1', variant: 'owner_full', device: 'tv', verdict: 'good', text: '' }, s);
    let asked = 0;
    assert.equal(clearNotes(s, () => { asked++; return false; }), false);
    assert.equal(asked, 1);
    assert.equal(noteCount(s), 1);
    assert.equal(clearNotes(s, () => { asked++; return true; }), true);
    assert.equal(asked, 2);
    assert.equal(noteCount(s), 0);
});

test('the feedback block has one line per note with the seven fields', () => {
    const s = fakeStorage();
    setNote({ step: 'S1.2', title: 'What kind of box is this', variant: 'satellite', device: 'phone', state: null, verdict: 'change', text: 'Say box,\nnot node | please' }, s);
    setNote({ step: 'S4.1', title: 'Get the community data', variant: 'owner_full', device: 'desktop', state: 'halted', verdict: 'broken', text: 'Halt did not stop' }, s);
    setNote({ step: 'S1.1', title: 'Language', variant: 'owner_full', device: null, state: null, verdict: 'good', text: '' }, s);
    // An empty note is not kept.
    setNote({ step: 'S2.1', variant: 'owner_full', device: null, verdict: null, text: '   ' }, s);
    const block = feedbackBlock(getNotes(s));
    const lines = block.split('\n');
    assert.equal(lines.length, 3);
    for (const line of lines) assert.equal(line.split(' | ').length, 7, line);
    assert.deepEqual(lines[0].split(' | '), ['S1.2', 'What kind of box is this', 'satellite', 'phone', 'none', 'change', 'Say box, not node / please']);
    assert.deepEqual(lines[1].split(' | '), ['S4.1', 'Get the community data', 'owner_full', 'desktop', 'halted', 'broken', 'Halt did not stop']);
    assert.deepEqual(lines[2].split(' | '), ['S1.1', 'Language', 'owner_full', 'any', 'none', 'good', '']);
});

test('a rehearsal address holds the step and every choice', () => {
    assert.equal(rehearsalUrl('S1.2', { variant: 'satellite', device: 'phone' }), '/setup/rehearsal/S1.2?variant=satellite&device=phone');
    assert.equal(rehearsalUrl('S4.1', { variant: 'owner_full', secure: false, online: '1', state: 'halted', speed: '600', freeze: '1', view: null }),
        '/setup/rehearsal/S4.1?variant=owner_full&secure=0&online=1&state=halted&speed=600&freeze=1');
    assert.equal(rehearsalUrl(null, {}), '/setup/rehearsal');
});

test('the overrides of installedApp.js and deviceMode.js never write storage (source check)', () => {
    const body = (src, name) => {
        const at = src.indexOf(`export function ${name}(`);
        assert.ok(at >= 0, name + ' is missing');
        const end = src.indexOf('\n}\n', at);
        return src.slice(at, end);
    };
    const app = readFileSync(new URL('../../resources/js/lib/installedApp.js', import.meta.url), 'utf8');
    const device = readFileSync(new URL('../../resources/js/lib/deviceMode.js', import.meta.url), 'utf8');
    for (const [src, name] of [[app, 'secureAddress'], [app, 'setSecureAddressOverride'], [device, 'setDeviceModeOverride']]) {
        assert.doesNotMatch(body(src, name), /localStorage|sessionStorage|setItem|removeItem/, name);
    }
    // registerAppWorker keeps reading the real browser value.
    assert.match(body(app, 'registerAppWorker'), /window\.isSecureContext/);
    assert.doesNotMatch(body(app, 'registerAppWorker'), /secureAddress\(/);
});

test('the overrides change the value for this page and never write storage (fake storage)', async () => {
    const storage = fakeStorage({ 'cga.deviceMode': 'desktop' });
    const listeners = {};
    globalThis.window = {
        isSecureContext: false,
        localStorage: storage,
        navigator: { standalone: false, userAgent: 'node' },
        innerWidth: 1440,
        innerHeight: 900,
        matchMedia: () => ({ matches: false }),
        addEventListener: (name, fn) => { listeners[name] = fn; },
    };
    const app = await import('../../resources/js/lib/installedApp.js');
    assert.equal(app.secureAddress(), false);
    app.setSecureAddressOverride(true);
    assert.equal(app.secureAddress(), true);
    app.setSecureAddressOverride(null);
    assert.equal(app.secureAddress(), false);

    const dm = await import('../../resources/js/lib/deviceMode.js');
    dm.startDeviceMode();
    const before = storage.writes;
    const { mode } = dm.useDeviceMode();
    assert.equal(mode.value, 'desktop');
    dm.setDeviceModeOverride('tv');
    assert.equal(mode.value, 'tv');
    dm.setDeviceModeOverride('car');
    assert.equal(mode.value, 'car');
    dm.setDeviceModeOverride(null);
    assert.equal(mode.value, 'desktop');
    assert.equal(storage.writes, before);
    assert.equal(storage.getItem('cga.deviceMode'), 'desktop');
});
