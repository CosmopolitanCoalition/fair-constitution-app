// W-0616: the data of a flow step is asked again when the box stopped for a moment.
import test from 'node:test';
import assert from 'node:assert/strict';
import { createRunClient } from '../../resources/js/flows/runClient.js';

const answer = (status, body = {}) => ({ ok: status < 400, status, json: async () => body });
function client(list) {
    const seen = [], waits = [];
    const c = createRunClient({ flow: 'first-start', fetcher: async (url, o) => {
        seen.push(o.method + ' ' + url);
        const a = list.shift();
        if (a instanceof Error) throw a;
        return a;
    }, wait: async (ms) => { waits.push(ms); } });
    return { c, seen, waits };
}

test('a step read goes on after a pause of the box', async () => {
    const { c, seen, waits } = client([answer(409), new TypeError('network'), answer(502), answer(200, { locales: [1] })]);
    assert.deepEqual(await c.read('language'), { locales: [1] });
    assert.equal(seen.length, 4);
    assert.deepEqual(waits, [2000, 4000, 8000]);
});

test('a refusal is final, and a pause without end gives its message', async () => {
    const no = client([answer(403, { message: 'Sign in first.' })]);
    await assert.rejects(no.c.read('who'), /Sign in first/);
    assert.equal(no.seen.length, 1);
    const off = client([answer(503), answer(503), answer(503), answer(503, { message: 'off' })]);
    await assert.rejects(off.c.read('who'), /off/);
});

test('a change is never sent twice', async () => {
    const { c, seen } = client([answer(502)]);
    await assert.rejects(c.next('language'));
    assert.equal(seen.length, 1);
});
