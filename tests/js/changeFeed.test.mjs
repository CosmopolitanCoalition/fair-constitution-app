// Pin (W-0590): the change feed poll. It does not read while the page is hidden, it slows down
// when nothing changes or the node is slow, and it calls the page back with the changed ids.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { FEED_BASE_MS, FEED_QUIET_MS, createChangeFeed, summarize } from '../../resources/js/lib/changeFeed.js';

/** A feed with a hand clock: timers are kept in a list and run by the test. */
function bench({ answers, visible = true, tookMs = 10 }) {
    const b = { timers: [], reads: [], changes: [], visible, clock: 0, tookMs };
    b.feed = createChangeFeed({
        kinds: ['task'],
        onChange: c => b.changes.push(c),
        read: async (since, kinds) => {
            b.reads.push({ since, kinds });
            b.clock += b.tookMs;
            const next = answers.shift();
            if (next instanceof Error) throw next;
            return next;
        },
        visible: () => b.visible,
        setTimer: (fn, ms) => { const h = { fn, ms }; b.timers.push(h); return h; },
        clearTimer: h => { b.timers = b.timers.filter(x => x !== h); },
        now: () => b.clock,
    });
    /** Runs the one waiting timer and lets the read finish. Returns the wait it had. */
    b.step = async () => {
        assert.equal(b.timers.length, 1, 'one read waits');
        const h = b.timers.shift();
        h.fn();
        await new Promise(r => setImmediate(r));
        return h.ms;
    };
    return b;
}

test('the first answer sets the start number and calls nothing back', async () => {
    const b = bench({ answers: [{ latest: 7, rows: [] }, { latest: 9, rows: [{ seq: 8, kind: 'task', id: 'a', act: 'added' }, { seq: 9, kind: 'task', id: 'b', act: 'removed' }] }] });
    b.feed.start();
    assert.equal(await b.step(), 0);
    assert.deepEqual(b.reads[0], { since: null, kinds: ['task'] });
    assert.equal(b.changes.length, 0);
    assert.equal(b.feed.state().cursor, 7);
    await b.step();
    assert.equal(b.reads[1].since, 7);
    assert.deepEqual(b.changes, [{ ids: ['a', 'b'], removed: ['b'], byKind: { task: ['a', 'b'] }, all: false }]);
    assert.equal(b.feed.state().cursor, 9);
});

test('no read while the page is hidden; one read at once when it is shown again', async () => {
    const b = bench({ answers: [{ latest: 1, rows: [] }, { latest: 1, rows: [] }], visible: false });
    b.feed.start();
    assert.equal(b.timers.length, 0, 'a hidden page plans no read');
    assert.equal(b.reads.length, 0);
    b.visible = true;
    b.feed.visibilityChanged();
    assert.equal(await b.step(), 0);
    assert.equal(b.reads.length, 1);
    assert.equal(b.timers.length, 1);
    b.visible = false;
    b.feed.visibilityChanged();
    assert.equal(b.timers.length, 0, 'hiding the page drops the waiting read');
    assert.equal(b.reads.length, 1);
});

test('the wait grows when nothing changes, stays within a few seconds, and returns to normal on a change', async () => {
    const quiet = { latest: 1, rows: [] };
    const b = bench({ answers: [quiet, quiet, quiet, quiet, quiet, { latest: 2, rows: [{ seq: 2, kind: 'task', id: 'a', act: 'changed' }] }] });
    b.feed.start();
    const waits = [];
    for (let i = 0; i < 6; i++) waits.push(await b.step());
    assert.equal(waits[0], 0);
    assert.ok(waits[2] > waits[1], 'a quiet answer makes the next wait longer');
    assert.ok(waits.every(w => w <= FEED_QUIET_MS), 'the wait stays short while the node answers well');
    assert.equal(b.timers[0].ms, FEED_BASE_MS, 'a change brings the normal pace back');
});

test('a slow answer or no answer makes the wait much longer', async () => {
    const slow = bench({ answers: [{ latest: 1, rows: [] }], tookMs: 3000 });
    slow.feed.start();
    await slow.step();
    assert.ok(slow.timers[0].ms >= 12000, 'a slow node is not asked again soon');
    const down = bench({ answers: [new Error('503'), new Error('503')] });
    down.feed.start();
    await down.step();
    const first = down.timers[0].ms;
    assert.ok(first >= FEED_BASE_MS * 2, 'a failed read doubles the wait');
    await down.step();
    assert.ok(down.timers[0].ms > first, 'each failed read waits longer');
    assert.equal(down.changes.length, 0);
});

test('a full page, a trim or a bulk row tells the page to load its whole list', async () => {
    const b = bench({ answers: [{ latest: 1, rows: [] }, { latest: 5, rows: [], reset: true }, { latest: 6, rows: [{ seq: 6, kind: 'task', id: null, act: 'synced' }] }] });
    b.feed.start();
    await b.step(); await b.step(); await b.step();
    assert.equal(b.changes.length, 2);
    assert.ok(b.changes.every(c => c.all === true));
    assert.deepEqual(summarize([{ kind: 'note', id: 'n', act: 'removed' }, { kind: 'note', id: 'n', act: 'added' }]).removed, []);
});

test('stop ends the feed', async () => {
    const b = bench({ answers: [{ latest: 1, rows: [] }] });
    b.feed.start();
    await b.step();
    b.feed.stop();
    assert.equal(b.timers.length, 0);
    b.feed.visibilityChanged();
    assert.equal(b.timers.length, 0);
});

test('the four pages listen for their own kind', () => {
    for (const [page, kind] of [['Tasks', 'task'], ['Notes', 'note'], ['Calendar', 'event'], ['Contacts', 'contact']]) {
        const src = readFileSync(new URL(`../../resources/js/Pages/Personal/${page}.vue`, import.meta.url), 'utf8');
        assert.match(src, new RegExp(`useChangeFeed\\(\\['${kind}'\\]`), `${page} listens for ${kind} changes`);
    }
});
