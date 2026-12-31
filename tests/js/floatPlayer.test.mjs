/* The small player that a person drags, and the queue of the Music page in the one player (operator, 2026-12-31). */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { keepPlace, nearSide, readPlace, settle } from '../../resources/js/lib/floatPlayer.js';
import { queueCommand, queueItems } from '../../resources/js/lib/musicQueue.js';

const win = { w: 1280, h: 720 };
test('a dragged player stays where it is put, inside the window', () => {
    assert.deepEqual(settle({ x: 300, y: 200, w: 384, h: 300 }, win), { x: 300, y: 200, side: null });
    assert.deepEqual(settle({ x: -40, y: 900, w: 384, h: 300 }, win), { x: 8, y: 412, side: null });
});
test('pushed over a side it goes behind that edge', () => {
    assert.equal(settle({ x: -200, y: 200, w: 384, h: 300 }, win).side, 'left');
    assert.deepEqual(settle({ x: 1100, y: 200, w: 384, h: 300 }, win), { x: 888, y: 200, side: 'right' });
    assert.equal(nearSide({ x: 100, w: 384 }, win), 'left');
});
test('the place is kept, and the player never starts behind an edge', () => {
    const m = new Map(), store = { getItem: k => m.get(k) ?? null, setItem: (k, v) => m.set(k, v) };
    keepPlace({ x: 5, y: 6, side: 'left' }, store);
    assert.deepEqual(readPlace(store), { x: 5, y: 6, side: null });
    m.set([...m.keys()][0], '{"x":"a"}');
    assert.equal(readPlace(store), null);
});
test('the queue of the Music page: hidden songs stay out, and a version is a command only after the page read it once', () => {
    const items = queueItems([{ id: 'a', src: '/a', title: 'A' }, { hidden: true }, { id: 'c', src: '/c', title: 'C' }]);
    assert.deepEqual(items.map(i => [i.path, i.place, i.here]), [['music:0:a', 0, true], ['music:2:c', 2, true]]);
    const next = { state: 'playing', volume: null, position: 2 };
    assert.deepEqual(queueCommand(null, next, null, items), { act: null, volume: null });
    assert.deepEqual(queueCommand({ volume: null }, next, items[0], items), { act: 'start', volume: null });
    assert.deepEqual(queueCommand({ volume: null }, next, items[1], items), { act: 'resume', volume: null });
    assert.deepEqual(queueCommand({ volume: null }, { ...next, state: 'paused' }, items[1], items), { act: 'pause', volume: null });
    assert.deepEqual(queueCommand({ volume: 40 }, { ...next, volume: 50 }, items[0], items), { act: null, volume: 50 });
});
test('the player and the remote share one volume on the screen of a box', () => {
    const read = p => readFileSync(new URL(`../../resources/js/${p}`, import.meta.url), 'utf8');
    assert.match(read('Components/Jarvis/Player.vue'), /if \(ofBox\.value\) \{ setBoxVolume\(to \* 100, false\); return; \}/);
    assert.match(read('Components/Shell/VolumeLevel.vue'), /takeLevel\(j\)/);
});
