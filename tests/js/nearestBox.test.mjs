// node --experimental-vm-modules --test tests/js/nearestBox.test.mjs
//
// NEAREST BOX (lib/nearestBox.js, W-0500). Behavioural pins for the rules the browser uses to pick a
// box: the order (answers first, the person's pick, nearness, speed), the fallback to the next box,
// the saved list, and the rule that a sign-in goes only to a box on the person's own list.
import assert from 'node:assert/strict';
import test from 'node:test';
import {
    TIERS, WELL_KNOWN_PATH, baseOf, cleanBoxes, currentBox, fetchOptionsFor, listOrigins, measure, mergeList, nextBox,
    offering, onList, orderBoxes, readStore, storageKey, tryBoxes, writeStore,
} from '../../resources/js/lib/nearestBox.js';

const HERE = 'https://rivers.example.test';
const box = (id, tier, depth, url = null) => ({ server_id: id, name: `${id}.example`, tier, depth, url, datastores: ['calendar'] });
const BOXES = [
    box('planet', 'tree', 1, 'https://earth.example.test'),
    box('county', 'tree', 3, 'https://county.example.test/'),
    box('second', 'home', 5, 'https://second.example.test'),
    box('first', 'home', 5, 'https://first.example.test'),
    box('me', 'this_box', 5),
];
const ids = list => list.map(b => b.server_id);

/* A storage the test can read. */
function memory() {
    const data = new Map();
    return { getItem: k => (data.has(k) ? data.get(k) : null), setItem: (k, v) => data.set(k, String(v)), data };
}

test('the names the node and the browser share', () => {
    assert.deepEqual(TIERS, ['this_box', 'home', 'tree']);
    assert.equal(WELL_KNOWN_PATH, '/.well-known/cga-reach');
    assert.equal(storageKey('abc'), 'wos.boxes.abc');
});

test('with no measurement the order is nearness: this box, the home mesh, then up the tree', () => {
    assert.deepEqual(ids(orderBoxes(BOXES)), ['me', 'first', 'second', 'county', 'planet']);
});

test('at the same place the fastest answer is first, and a measured box is before an unmeasured one', () => {
    const timings = { second: { ms: 20, failed: false }, first: { ms: 90, failed: false } };
    assert.deepEqual(ids(orderBoxes(BOXES, timings)), ['me', 'second', 'first', 'county', 'planet']);
    assert.deepEqual(ids(orderBoxes(BOXES, { second: { ms: 500, failed: false } })), ['me', 'second', 'first', 'county', 'planet']);
});

test('speed never moves a farther box ahead of a nearer box', () => {
    const timings = { planet: { ms: 1, failed: false }, me: { ms: 900, failed: false }, first: { ms: 800, failed: false } };
    assert.deepEqual(ids(orderBoxes(BOXES, timings)), ['me', 'first', 'second', 'county', 'planet']);
});

test('a box that does not answer goes last and is never the box in use', () => {
    const timings = { me: { ms: null, failed: true }, first: { ms: null, failed: true } };
    assert.deepEqual(ids(orderBoxes(BOXES, timings)), ['second', 'county', 'planet', 'me', 'first']);
    assert.equal(currentBox(BOXES, timings).server_id, 'second');
    const all = Object.fromEntries(BOXES.map(b => [b.server_id, { ms: null, failed: true }]));
    assert.equal(currentBox(BOXES, all), null);
});

test('the pick of the person is first while it answers, and the choice falls back when it does not', () => {
    assert.equal(currentBox(BOXES, {}, 'planet').server_id, 'planet');
    assert.deepEqual(ids(orderBoxes(BOXES, {}, 'planet')), ['planet', 'me', 'first', 'second', 'county']);
    assert.equal(currentBox(BOXES, { planet: { ms: null, failed: true } }, 'planet').server_id, 'me');
});

test('the next box after a failure is the next one that answers', () => {
    assert.equal(nextBox(BOXES, {}, null, 'me').server_id, 'first');
    assert.equal(nextBox(BOXES, { first: { ms: null, failed: true } }, null, 'me').server_id, 'second');
    assert.equal(nextBox([box('me', 'this_box', 1)], {}, null, 'me'), null);
});

test('a measurement times each box and marks the ones that do not answer', async () => {
    let t = 0;
    const ping = async b => { if (b.server_id === 'county') throw new Error('down'); t += b.server_id === 'me' ? 5 : 40; };
    const timings = await measure(BOXES, ping, () => t);
    assert.equal(timings.county.failed, true);
    assert.equal(timings.county.ms, null);
    assert.equal(timings.me.failed, false);
    assert.ok(timings.me.ms >= 0);
    assert.equal(Object.keys(timings).length, 5);
});

test('a request falls back to the next box when one does not answer', async () => {
    const asked = [];
    const result = await tryBoxes(orderBoxes(BOXES), async b => {
        asked.push(b.server_id);
        if (b.server_id !== 'second') throw new Error('down');
        return 'ok';
    });
    assert.deepEqual(asked, ['me', 'first', 'second']);
    assert.equal(result.box.server_id, 'second');
    assert.equal(result.value, 'ok');
    assert.deepEqual(result.failed, ['me', 'first']);
    const none = await tryBoxes(orderBoxes(BOXES), async () => { throw new Error('down'); });
    assert.equal(none.box, null);
    assert.equal(none.failed.length, 5);
});

test('a sign-in goes only to a box on the list', () => {
    assert.deepEqual([...listOrigins(BOXES, HERE)].sort(), [
        'https://county.example.test', 'https://earth.example.test', 'https://first.example.test', HERE, 'https://second.example.test',
    ].sort());
    assert.equal(onList('/api/personal/events', BOXES, HERE), true);
    assert.equal(onList('https://first.example.test/api/personal/events', BOXES, HERE), true);
    assert.equal(onList('https://first.example.test.evil.test/x', BOXES, HERE), false);
    assert.equal(onList('http://first.example.test/x', BOXES, HERE), false, 'another scheme is another origin');
    assert.equal(onList('not a url', [], ''), false);

    const options = { method: 'POST', credentials: 'include', headers: { Authorization: 'Bearer k', 'X-XSRF-TOKEN': 'x', Cookie: 'c', Accept: 'application/json' } };
    assert.deepEqual(fetchOptionsFor('https://first.example.test/x', BOXES, HERE, options), options);
    const stripped = fetchOptionsFor('https://stranger.example.test/x', BOXES, HERE, options);
    assert.equal(stripped.credentials, 'omit');
    assert.deepEqual(stripped.headers, { Accept: 'application/json' });
    assert.equal(stripped.method, 'POST');
    assert.equal(options.headers.Authorization, 'Bearer k', 'the caller options are not changed');
});

test('the page origin counts only while the list holds this box', () => {
    const others = BOXES.filter(b => b.tier !== 'this_box');
    assert.equal(onList('/api/personal/events', others, HERE), false);
    assert.equal(fetchOptionsFor('/x', [], HERE, { credentials: 'same-origin' }).credentials, 'omit');
});

test('this box is reached on the page origin, another box on its own address', () => {
    assert.equal(baseOf(cleanBoxes(BOXES).find(b => b.server_id === 'me')), '');
    assert.equal(baseOf(cleanBoxes(BOXES).find(b => b.server_id === 'county')), 'https://county.example.test');
    assert.equal(baseOf({ tier: 'tree', url: null }), null);
});

test('a broken list entry is dropped', () => {
    const list = cleanBoxes([null, { server_id: 5, tier: 'home' }, { server_id: 'a', tier: 'moon' }, box('a', 'home', 2, 'javascript:alert(1)'), box('a', 'tree', 1)]);
    assert.equal(list.length, 1);
    assert.equal(list[0].url, null);
    assert.equal(list[0].tier, 'home');
});

test('the list is kept per person in browser storage and broken data reads as empty', () => {
    const s = memory();
    assert.deepEqual(readStore(s, 'ann').boxes, []);
    writeStore(s, 'ann', { boxes: BOXES, pick: 'county', timings: { me: { ms: 3, failed: false } }, chain: 'rivers.example', at: 7 });
    const back = readStore(s, 'ann');
    assert.equal(back.boxes.length, 5);
    assert.equal(back.pick, 'county');
    assert.equal(back.chain, 'rivers.example');
    assert.deepEqual(readStore(s, 'bo').boxes, [], 'another person has another list');
    s.setItem(storageKey('ann'), '{not json');
    assert.deepEqual(readStore(s, 'ann'), { boxes: [], pick: null, timings: {}, chain: null, at: null });
    writeStore({ setItem() { throw new Error('full'); } }, 'ann', {});
});

test('a fresh list keeps the pick while the picked box is still on it', () => {
    const state = { boxes: BOXES, pick: 'county', timings: { county: { ms: 9, failed: false }, planet: { ms: 4, failed: false } } };
    const kept = mergeList(state, { boxes: BOXES.filter(b => b.server_id !== 'planet'), chain: 'rivers.example' }, 100);
    assert.equal(kept.pick, 'county');
    assert.deepEqual(Object.keys(kept.timings), ['county']);
    assert.equal(kept.at, 100);
    const gone = mergeList(state, { boxes: BOXES.filter(b => b.server_id !== 'county') }, 100);
    assert.equal(gone.pick, null);
    assert.equal(gone.chain, null);
});

test('a client for a datastore connects to the nearest box that offers it and fails over to the next', async () => {
    const list = [
        { ...box('me', 'this_box', 5), datastores: ['notes'] },
        box('first', 'home', 5, 'https://first.example.test'),
        box('second', 'home', 5, 'https://second.example.test'),
        { ...box('county', 'tree', 3, 'https://county.example.test'), datastores: ['notes'] },
        box('planet', 'tree', 1, 'https://earth.example.test'),
    ];
    // This box does not offer calendars, so the nearest box that does is the first of the home mesh.
    assert.deepEqual(ids(orderBoxes(offering(list, 'calendar'))), ['first', 'second', 'planet']);
    assert.deepEqual(ids(offering(list)), ids(cleanBoxes(list)), 'with no datastore every box counts');
    assert.equal(currentBox(offering(list, 'calendar')).server_id, 'first');
    // The first box stops answering. The request goes to the next box that offers calendars.
    const asked = [];
    const result = await tryBoxes(orderBoxes(offering(list, 'calendar')), async b => {
        asked.push(b.server_id);
        if (b.server_id === 'first') throw new Error('down');
        return b.server_id;
    });
    assert.deepEqual(asked, ['first', 'second']);
    assert.equal(result.value, 'second');
    // The person picks the planet box. It is used while it answers; when it does not, the nearest one is used again.
    assert.equal(currentBox(offering(list, 'calendar'), {}, 'planet').server_id, 'planet');
    assert.equal(currentBox(offering(list, 'calendar'), { planet: { ms: null, failed: true } }, 'planet').server_id, 'first');
    assert.deepEqual(ids(offering(list, 'notes')), ['me', 'county']);
});
