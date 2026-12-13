// Pin: a long-open page reloads after a new build, and only at a quiet moment.
import test from 'node:test';
import assert from 'node:assert/strict';
import { isBusy, readBuildMark, startBuildWatch } from '../../resources/js/lib/buildWatch.js';

const doc = (over = {}) => ({ activeElement: null, visibilityState: 'visible', querySelectorAll: () => [], querySelector: () => null, ...over });

test('typing, playing or an open dialog means busy', () => {
    assert.equal(isBusy(doc()), false);
    assert.equal(isBusy(doc({ activeElement: { tagName: 'INPUT' } })), true);
    assert.equal(isBusy(doc({ activeElement: { tagName: 'DIV', isContentEditable: true } })), true);
    assert.equal(isBusy(doc({ querySelectorAll: () => [{ paused: false, ended: false }] })), true);
    assert.equal(isBusy(doc({ querySelectorAll: () => [{ paused: true, ended: false }] })), false);
    assert.equal(isBusy(doc({ querySelector: () => ({}) })), true);
});

test('the build mark is read without the cache', async () => {
    let seen;
    const mark = await readBuildMark(async (url, opts) => { seen = { url, opts }; return { ok: true, headers: { get: (n) => (n === 'etag' ? 'W/"a"' : null) } }; });
    assert.equal(mark, 'W/"a"');
    assert.deepEqual(seen, { url: '/build/manifest.json', opts: { method: 'HEAD', cache: 'no-store' } });
});

test('a changed build reloads a quiet page and waits on a busy one', async () => {
    const run = async (busy) => {
        const marks = ['a', 'b', 'b'];
        const timers = [];
        let reloads = 0;
        const win = {
            fetch: async () => ({ ok: true, headers: { get: () => marks.shift() ?? 'b' } }),
            document: doc(busy ? { activeElement: { tagName: 'TEXTAREA' } } : {}),
            location: { reload: () => { reloads += 1; } },
            setTimeout: (fn, ms) => { timers.push({ fn, ms }); },
        };
        startBuildWatch({ win, checkMs: 1000, retryMs: 10 });
        await timers.shift().fn();          // first look: remembers "a"
        const next = timers.shift();
        await next.fn();                    // second look: sees "b"
        return { reloads, waits: timers.map((t) => t.ms) };
    };
    assert.deepEqual(await run(false), { reloads: 1, waits: [] });
    assert.deepEqual(await run(true), { reloads: 0, waits: [10] });
});
