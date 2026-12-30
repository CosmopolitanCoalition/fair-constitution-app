/* The box's own screen, a TV remote with an air mouse, and the sound of the first start (a real box, 2026-12-30). */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { BOX_SCREEN_KEY, boxScreen } from '../../resources/js/lib/boxScreen.js';
import { detectDeviceMode } from '../../resources/js/lib/deviceMode.js';
import { loudness, preload, speak } from '../../resources/js/firstStart/sound.js';

const win = (search, kept = {}) => ({ location: { search }, localStorage: { getItem: (k) => kept[k] ?? null, setItem: (k, v) => { kept[k] = v; } } });

test('the box says what its screen is, and the browser keeps it', () => {
    const kept = {};
    assert.equal(boxScreen(win('?name=box&kind=tv&screen=tv', kept)), 'tv');
    assert.equal(kept[BOX_SCREEN_KEY], 'tv');
    assert.equal(boxScreen(win('', kept)), 'tv');
    assert.equal(boxScreen(win('?screen=own', kept)), 'own');
    assert.equal(boxScreen(win('?screen=other')), null);
    assert.equal(boxScreen(win('')), null);
});

test('a TV with an air mouse is a TV when the box says so, and a computer when nobody does', () => {
    const facts = { width: 1920, height: 1080, coarse: false, fine: true, hover: true };
    assert.equal(detectDeviceMode(facts), 'desktop');
    assert.equal(detectDeviceMode({ ...facts, tv: true }), 'tv');
});

test('Quieter and Louder are heard: about half, and over the full level', () => {
    assert.deepEqual(loudness(100), { element: 1, gain: 1 });
    assert.ok(loudness(75).element <= 0.55);
    assert.equal(loudness(130).element, 1);
    assert.ok(loudness(130).gain >= 1.7);
});

test('a line made ahead is not made again when it is said', async () => {
    globalThis.document = { cookie: '', querySelector: () => null };
    let calls = 0;
    globalThis.fetch = async () => { calls++; return { ok: true, status: 200, blob: async () => ({}) }; };
    globalThis.URL.createObjectURL = () => 'blob:x';
    globalThis.URL.revokeObjectURL = () => {};
    globalThis.Audio = class { play() { this.played = true; return Promise.resolve(); } pause() {} };
    assert.equal(await preload('Where is this box?', { lang: 'en' }), 'ready');
    await speak('Where is this box?', { lang: 'en' });
    await speak('Where is this box?', { lang: 'en', volume: 130 });
    assert.equal(calls, 1);
});

test('the start program of the screen sends the kind of the screen', () => {
    const sh = readFileSync(new URL('../../scripts/install-kiosk-display.sh', import.meta.url), 'utf8');
    assert.match(sh, /kind=tv&screen=\$\(screen_kind\)/);
});
