// node --test tests/js/postKinds.test.mjs
// Lane post-kinds (W-0751): the keys, swipes and steps of the short video view.
import assert from 'node:assert/strict';
import test from 'node:test';
import { POST_VIEWS, fileOf, picturesOf, shortKeyIntent, stepIndex, swipeIntent, videoFacts } from '../../resources/js/lib/postKinds.js';

test('the views are in the order of the switch', () => {
    assert.deepEqual(POST_VIEWS, ['all', 'short', 'pictures', 'text', 'long', 'live']);
});

test('arrow, page and remote keys move; back keys close; m turns the sound', () => {
    assert.equal(shortKeyIntent({ key: 'ArrowDown' }), 'next');
    assert.equal(shortKeyIntent({ key: 'PageDown' }), 'next');
    assert.equal(shortKeyIntent({ key: 'MediaTrackNext' }), 'next');
    assert.equal(shortKeyIntent({ key: 'ArrowUp' }), 'prev');
    assert.equal(shortKeyIntent({ key: 'PageUp' }), 'prev');
    assert.equal(shortKeyIntent({ key: 'Escape' }), 'close');
    assert.equal(shortKeyIntent({ key: 'Unidentified', keyCode: 461 }), 'close');
    assert.equal(shortKeyIntent({ key: 'Unidentified', keyCode: 10009 }), 'close');
    assert.equal(shortKeyIntent({ key: 'm' }), 'sound');
    assert.equal(shortKeyIntent({ key: 'Enter' }), null);
});

test('a handled key, a key with a modifier and a key typed in a field mean nothing', () => {
    assert.equal(shortKeyIntent({ key: 'ArrowDown', defaultPrevented: true }), null);
    assert.equal(shortKeyIntent({ key: 'ArrowDown', ctrlKey: true }), null);
    assert.equal(shortKeyIntent({ key: 'm', target: { tagName: 'input' } }), null);
    assert.equal(shortKeyIntent(null), null);
});

test('a swipe up shows the next video, down the one before; short or sideways moves mean nothing', () => {
    assert.equal(swipeIntent({ x: 100, y: 500 }, { x: 105, y: 200 }), 'next');
    assert.equal(swipeIntent({ x: 100, y: 200 }, { x: 90, y: 500 }), 'prev');
    assert.equal(swipeIntent({ x: 100, y: 200 }, { x: 100, y: 230 }), null);
    assert.equal(swipeIntent({ x: 100, y: 200 }, { x: 400, y: 300 }), null);
    assert.equal(swipeIntent(null, { x: 0, y: 0 }), null);
});

test('a step stays inside the list', () => {
    assert.equal(stepIndex(0, 'prev', 3), 0);
    assert.equal(stepIndex(0, 'next', 3), 1);
    assert.equal(stepIndex(2, 'next', 3), 2);
    assert.equal(stepIndex(5, null, 3), 2);
    assert.equal(stepIndex(1, 'next', 0), 0);
});

test('files of a post are found by kind', () => {
    const post = { files: [{ id: 'a', kind: 'picture' }, { id: 'b', kind: 'video' }, { id: 'c', kind: 'picture' }] };
    assert.equal(fileOf(post, 'video').id, 'b');
    assert.equal(fileOf({}, 'video'), null);
    assert.deepEqual(picturesOf(post).map(f => f.id), ['a', 'c']);
});

test('a file that is not a video has no video facts', async () => {
    assert.equal(await videoFacts({ type: 'image/png' }, { doc: {} }), null);
    assert.equal(await videoFacts(null, { doc: {} }), null);
});
