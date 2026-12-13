// node --test tests/js/pollBackoff.test.mjs
//
// The dock poll backs off (lib/pollBackoff.js): a slow or missing answer doubles the wait, an
// answer that did not change lengthens it a little, and a fresh quick answer restores the pace.
// Plus structural pins that the messenger store uses it for both of its polls.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { nextPollDelay, SLOW_MS, MAX_QUIET_MS, MAX_SLOW_MS } from '../../resources/js/lib/pollBackoff.js';

const BASE = 5000;

test('a quick answer with new messages keeps the normal pace', () => {
    assert.equal(nextPollDelay(BASE, BASE, { ok: true, changed: true, tookMs: 80 }), BASE);
    assert.equal(nextPollDelay(BASE, 40000, { ok: true, changed: true, tookMs: 80 }), BASE);
});

test('an answer that did not change lengthens the wait step by step up to the quiet limit', () => {
    let delay = BASE;
    const seen = [];
    for (let i = 0; i < 8; i++) {
        delay = nextPollDelay(BASE, delay, { ok: true, changed: false, tookMs: 50 });
        seen.push(delay);
    }
    assert.deepEqual(seen.slice(0, 3), [7500, 11250, 16875]);
    assert.equal(seen.at(-1), MAX_QUIET_MS);
    assert.ok(seen.every((d, i) => i === 0 || d >= seen[i - 1]));
});

test('a slow answer waits at least four times as long as the answer took', () => {
    const delay = nextPollDelay(BASE, BASE, { ok: true, changed: true, tookMs: 4000 });
    assert.equal(delay, 16000);
    assert.ok(SLOW_MS < 4000);
});

test('no answer doubles the wait up to the slow limit and never passes it', () => {
    let delay = BASE;
    for (let i = 0; i < 10; i++) delay = nextPollDelay(BASE, delay, { ok: false, changed: false, tookMs: 100 });
    assert.equal(delay, MAX_SLOW_MS);
    assert.equal(nextPollDelay(BASE, BASE, { ok: true, changed: true, tookMs: 17000 }), MAX_SLOW_MS);
});

test('the messenger store uses the back-off for the list poll and the thread poll', async () => {
    const source = await readFile(new URL('../../resources/js/lib/messengerStore.js', import.meta.url), 'utf8');
    assert.match(source, /import \{ nextPollDelay \} from '@\/lib\/pollBackoff\.js'/);
    assert.match(source, /threadDelay = nextPollDelay\(THREAD_MS, threadDelay, answer\)/);
    assert.match(source, /listDelay = nextPollDelay\(listBase\(\), listDelay, answer\)/);
    // One read per conversation at a time.
    assert.match(source, /threadBusy\.has\(key\)/);
    // No fixed-pace thread timer is left.
    assert.doesNotMatch(source, /setTimeout\(loopThread, THREAD_MS\)/);
});
