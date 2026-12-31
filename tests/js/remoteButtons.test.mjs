/* The remote of a television box and the player (operator, 2026-12-31). */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { metaAlone, remoteButton } from '../../resources/js/lib/remoteButtons.js';

const read = p => readFileSync(new URL(`../../${p}`, import.meta.url), 'utf8');
const k = (key, held = {}) => ({ type: 'keydown', key, ...held });

test('a Windows shortcut of the remote gets the part of Statecraft that does the same job', () => {
    const meta = { metaKey: true };
    assert.equal(remoteButton(k('D', meta)), 'home');
    assert.equal(remoteButton(k('s', meta)), 'search');
    assert.equal(remoteButton(k('i', meta)), 'settings');
    assert.equal(remoteButton(k('Tab', meta)), 'tasks');
    assert.equal(remoteButton(k('F4', { altKey: true })), 'close');
    assert.equal(remoteButton(k('Escape', { ctrlKey: true, shiftKey: true })), 'health');
});
test('plain typing, volume and copy keys are left alone', () => {
    for (const e of [k('d'), k('Escape'), k('Tab'), k('AudioVolumeUp'), k('c', { ctrlKey: true }), { ...k('d', { metaKey: true }), defaultPrevented: true }]) assert.equal(remoteButton(e), null);
});
test('the menu button is the Windows key with no other key', () => {
    const a = metaAlone();
    a(k('Meta', { metaKey: true })); assert.equal(a({ type: 'keyup', key: 'Meta' }), 'menu');
    a(k('Meta', { metaKey: true })); a(k('d', { metaKey: true })); a({ type: 'keyup', key: 'd' });
    assert.equal(a({ type: 'keyup', key: 'Meta' }), null);
});
test('the buttons work on the screen of a box only', () => {
    assert.match(read('resources/js/Layouts/AppShellV2.vue'), /<RemoteButtons v-if="boxScreen\(\) !== null" \/>/);
});
test('a film opens over the whole screen, and the next one shows no controls', () => {
    assert.match(read('resources/js/lib/player.js'), /player\.full = item\?\.kind === 'video' \|\| item\?\.kind === 'audio';/);
    const p = read('resources/js/Components/Jarvis/Player.vue');
    assert.match(p, /between = true; if \(tracked\(next\)\) player\.startAt = \{ path: next\.path, at: 0 \}; player\.item = next;/);
    assert.match(p, /else if \(!between && !el\.value\?\.ended\) stir\(\);/);
});
