import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createBoxAway } from '../../resources/js/lib/boxAway.js';

function box(answers) {
    const waits = [], opened = [], seen = [];
    let clock = 1000;
    const away = createBoxAway(v => seen.push(v), { ask: async () => answers.shift() ?? true, open: u => opened.push(u), wait: fn => waits.push(fn), now: () => clock });
    return { away, opened, seen, step: async () => { await waits.shift()?.(); }, pass: ms => { clock += ms; }, waits };
}

test('a page that got a 502 opens by itself when the box answers', async () => {
    const b = box([false, true]);
    assert.equal(b.away.take({ status: 502, url: '/workspace' }), true);
    await b.step(); assert.deepEqual(b.opened, []);
    await b.step(); assert.deepEqual(b.opened, ['/workspace']);
    assert.deepEqual(b.seen, ['wait', null]);
});
test('the same page that fails again at once is not asked for without end', async () => {
    const b = box([true]);
    b.away.take({ status: 503, url: '/x' }); await b.step();
    b.away.take({ status: 503, url: '/x' });
    assert.equal(b.away.state(), 'failed'); assert.equal(b.waits.length, 0);
    b.pass(61000); b.away.take({ status: 503, url: '/x' }); assert.equal(b.away.state(), 'wait');
});
test('something that was sent is never sent again by itself', async () => {
    const b = box([true]);
    b.away.take({ status: 502, method: 'post', url: '/tasks' }); await b.step();
    assert.deepEqual(b.opened, []); assert.equal(b.away.state(), 'back');
});
test('closing the line stops the wait', async () => {
    const b = box([true]);
    b.away.take({ status: 502, url: '/x' }); b.away.close(); await b.step();
    assert.deepEqual(b.opened, []); assert.equal(b.away.state(), null);
});
test('a failure of the app shows a line, other answers are left alone, a prefetch is silent', () => {
    const b = box([]);
    assert.equal(b.away.take({ status: 419 }), false);
    assert.equal(b.away.take({ status: 502, prefetch: true }), true); assert.equal(b.away.state(), null);
    b.away.take({ status: 500, url: '/x' }); assert.equal(b.away.state(), 'failed');
});
test('the web server shows the page that goes on by itself', () => {
    const conf = readFileSync('docker/nginx/default.conf', 'utf8');
    assert.match(conf, /error_page 502 504 \/box-starting\.html;/);
    assert.match(readFileSync('public/box-starting.html', 'utf8'), /fetch\('\/up'/);
});
