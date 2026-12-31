// The pictures of the media library never stand in the way of a film (operator, 2026-12-31).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { pictureQueue, scrollerOf } from '../../resources/js/lib/pictureQueue.js';

const read = f => readFileSync(new URL('../../resources/js/' + f, import.meta.url), 'utf8');
const setup = () => { const made = [], got = []; const q = pictureQueue({ make: () => { const i = {}; made.push(i); return i; }, most: 2 }); return { q, made, got, ask: n => q.want('/' + n, ok => got.push([n, ok])) }; };

test('two pictures are read at a time, in order, and a broken one does not stop the line', () => {
    const { q, made, got, ask } = setup();
    [1, 2, 3, 4].forEach(ask);
    assert.deepEqual(q.count(), { waiting: 2, running: 2 });
    made[0].onload(); made[1].onerror();
    assert.deepEqual(got, [[1, true], [2, false]]);
    assert.deepEqual(made.map(i => i.src), ['/1', '/2', '/3', '/4']);
});
test('a picture that left the sight is called off, waiting or not', () => {
    const { q, made, ask } = setup();
    const off = [1, 2, 3].map(ask);
    off[2](); off[0]();
    assert.equal(made[0].src, '');
    assert.deepEqual(q.count(), { waiting: 0, running: 1 });
});
test('a film on the whole screen stops the reading, and it goes on after', () => {
    const { q, made, got, ask } = setup();
    [1, 2, 3].forEach(ask);
    q.hold(true);
    assert.deepEqual([made[0].src, made[1].src, q.count().running], ['', '', 0]);
    q.hold(false);
    assert.equal(q.count().running, 2);
    assert.deepEqual([made[2].src, made[3].src], ['/1', '/2'], 'the same two, in the same order');
    made[2].onload(); made[3].onload(); made[4].onload();
    assert.deepEqual(got.map(g => g[0]), [1, 2, 3]);
});
test('the look ahead counts from the part that scrolls', () => {
    const html = { overflowY: 'hidden' }, main = { overflowY: 'auto', parentElement: html }, list = { overflowY: 'visible', parentElement: main };
    assert.equal(scrollerOf({ parentElement: list }, n => n), main);
    assert.equal(scrollerOf({ parentElement: html }, n => n), null);
});
test('the media page draws small pictures and a part of the list at a time', () => {
    const page = read('Pages/Personal/Media.vue');
    assert.doesNotMatch(page, /<img/);
    assert.equal(page.match(/v-for="\(it, n\) in drawn"/g).length, 2);
    assert.match(page, /jv_media_moving'\) === '1'/, 'moving pictures are off until the person turns them on');
    assert.match(read('Components/Personal/MediaPicture.vue'), /line\.hold\(on\)/);
});
