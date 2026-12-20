// Pin (W-0994): the room device controls ask one read at a time, stop for good when the server
// refuses this browser, and wait longer after each read that failed.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { BASE_MS, MAX_MS, devicePoller, nextDelay } from '../../resources/js/lib/devicePoll.js';

test('a refused read is final, a good read asks again, a failed read waits longer each time', () => {
    for (const s of [401, 403, 404]) assert.equal(nextDelay(s, 1), null);
    assert.equal(nextDelay(200, 0), BASE_MS);
    assert.equal(nextDelay(503, 1, 15), 15000);
    assert.equal(nextDelay(503, 2, 15), 30000);
    assert.equal(nextDelay(503, 3, 15), 60000);
    assert.equal(nextDelay(503, 9, 15), MAX_MS);
    assert.equal(nextDelay(502, 1), BASE_MS);
    assert.equal(nextDelay(0, 1, NaN), BASE_MS);
});

function rig(answers) {
    const planned = [], seen = { states: [], errors: 0, refused: 0, reads: 0 };
    const poll = devicePoller({
        read: async () => { seen.reads += 1; const a = answers.shift(); if (a instanceof Error) throw a; return a; },
        onState: s => seen.states.push(s), onError: () => { seen.errors += 1; }, onRefused: () => { seen.refused += 1; },
        schedule: (fn, ms) => { planned.push({ fn, ms }); return planned.length; }, cancel: () => {},
    });
    return { poll, planned, seen };
}

test('a browser the server refuses reads once and never again', async () => {
    const { poll, planned, seen } = rig([{ status: 403, body: { message: 'Only the local display can use these controls.' } }]);
    await poll.start();
    assert.deepEqual([seen.reads, seen.refused, seen.errors, planned.length], [1, 1, 0, 0]);
    await poll.now();
    assert.equal(seen.reads, 1);
});

test('the next read is planned only when the last one ended, with the wait the server names', async () => {
    const { poll, planned, seen } = rig([
        { status: 200, body: { speaker: { volume: 45 } } },
        { status: 503, body: { retry_seconds: 15 } },
        new Error('network'),
        { status: 200, body: { speaker: { volume: 50 } } },
    ]);
    await poll.start();
    assert.deepEqual(planned.map(p => p.ms), [BASE_MS]);
    await planned[0].fn();
    await planned[1].fn();
    await planned[2].fn();
    assert.deepEqual(planned.map(p => p.ms), [BASE_MS, 15000, BASE_MS * 2, BASE_MS]);
    assert.deepEqual([seen.reads, seen.errors, seen.states.length], [4, 2, 2]);
    poll.stop();
    await planned[3].fn();
    assert.equal(seen.reads, 4);
});

test('the controls are drawn only for the display of the box and use the poller', () => {
    const src = p => readFileSync(new URL('../../resources/js/' + p, import.meta.url), 'utf8');
    for (const f of ['Components/Jarvis/JarvisBar.vue', 'Layouts/AppShellV2.vue']) {
        assert.match(src(f), /<DeviceControls v-if="page\.props\.roomControls" \/>/);
    }
    const c = src('Components/Jarvis/DeviceControls.vue');
    assert.match(c, /devicePoller\(/);
    assert.doesNotMatch(c, /setInterval/);
});
