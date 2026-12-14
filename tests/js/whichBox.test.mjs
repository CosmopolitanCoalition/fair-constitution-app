// node --test tests/js/whichBox.test.mjs
//
// WHICH BOX (lib/whichBox.js, lane which-box, W-0500 and W-0550). Pins for the indicator in the
// shell: it names the box in use, the order falls back to the next box that answers, the person's
// pick is kept in this browser and survives a reload, a page with data from a linked node is
// marked with that node, a page with a missing part says so, and the address that opens the page
// on another box carries no sign-in.
import assert from 'node:assert/strict';
import test from 'node:test';
import { readStore, writeStore, mergeList, storageKey } from '../../resources/js/lib/nearestBox.js';
import { LIST_MAX_AGE_MS, dataSource, indicator, needsRefresh, openHref } from '../../resources/js/lib/whichBox.js';

const box = (id, tier, depth, url = null) => ({ server_id: id, name: `${id}.example`, tier, depth, url, datastores: ['community_record'] });
const BOXES = [
    box('planet', 'tree', 1, 'https://earth.example.test'),
    box('home2', 'home', 4, 'https://second.example.test'),
    box('me', 'this_box', 4),
];

function memory() {
    const data = new Map();
    return { getItem: k => (data.has(k) ? data.get(k) : null), setItem: (k, v) => data.set(k, String(v)), data };
}

test('the nearest box that answers is in use, and the next one takes over when it stops', () => {
    const state = { boxes: BOXES, timings: {}, pick: null, at: 1 };
    let view = indicator(state);
    assert.equal(view.box.server_id, 'me');
    assert.equal(view.onThisBox, true);
    assert.deepEqual(view.ordered.map(b => b.server_id), ['me', 'home2', 'planet']);

    // This box stops answering: the home box is next, then the tree.
    view = indicator({ ...state, timings: { me: { ms: null, failed: true } } });
    assert.equal(view.box.server_id, 'home2');
    assert.equal(view.onThisBox, false);
    view = indicator({ ...state, timings: { me: { ms: null, failed: true }, home2: { ms: null, failed: true } } });
    assert.equal(view.box.server_id, 'planet');

    // No box answers: nothing is in use, and the indicator still names this box.
    view = indicator({ ...state, timings: { me: { failed: true }, home2: { failed: true }, planet: { failed: true } } });
    assert.equal(view.box, null);
    assert.equal(view.onThisBox, true);
});

test('the pick is kept on this device and survives a reload', () => {
    const storage = memory();
    const fresh = mergeList({}, { boxes: BOXES, chain: 'me.example' }, 1000);
    writeStore(storage, 'p1', { ...fresh, pick: 'planet' });

    // A reload reads the same pick from this browser. Another person on the same device has none.
    const again = readStore(storage, 'p1');
    assert.equal(again.pick, 'planet');
    assert.equal(readStore(storage, 'p2').pick, null);
    assert.ok(storage.data.has(storageKey('p1')));

    let view = indicator(again);
    assert.equal(view.box.server_id, 'planet');
    assert.equal(view.picked, true);

    // A fresh list from the node keeps the pick while the box is still on it.
    const merged = mergeList(again, { boxes: BOXES }, 2000);
    assert.equal(merged.pick, 'planet');

    // The picked box stops answering: the next box is used and the pick stays saved.
    view = indicator({ ...merged, timings: { planet: { ms: null, failed: true } } });
    assert.equal(view.box.server_id, 'me');
    assert.equal(view.pickFailed, true);
    assert.equal(view.picked, false);
});

test('a page with data from a linked node is marked with that node', () => {
    const source = {
        state: 'linked',
        nodes: [{ server_id: 'a', name: 'Oak' }, { server_id: 'b', name: 'Ash' }],
        answers: [{ server_id: 'a', name: 'Oak', ok: false, reason: 'unreachable' }, { server_id: 'b', name: 'Ash', ok: true, reason: null }],
    };
    // The node that answered is named, not the first one that was asked.
    assert.deepEqual(dataSource(source), { server_id: 'b', name: 'Ash' });
    const view = indicator({ boxes: BOXES, timings: {}, pick: null }, source);
    assert.equal(view.source.name, 'Ash');
    assert.equal(view.missing, false);

    // A page this box serves itself carries no mark.
    assert.equal(dataSource(null), null);
    assert.equal(indicator({ boxes: BOXES }, null).source, null);
});

test('a page with a missing part is flagged, never an error', () => {
    const view = indicator({ boxes: [], timings: {}, pick: null }, { state: 'none', why: 'kit_off', nodes: [], answers: [] });
    assert.equal(view.missing, true);
    assert.equal(view.source, null);
    assert.equal(view.box, null);
});

test('the list is asked for again only when it is empty or old', () => {
    assert.equal(needsRefresh(null), true);
    assert.equal(needsRefresh({ boxes: [], at: 5 }, 6), true);
    assert.equal(needsRefresh({ boxes: BOXES, at: 1000 }, 1000 + LIST_MAX_AGE_MS - 1), false);
    assert.equal(needsRefresh({ boxes: BOXES, at: 1000 }, 1000 + LIST_MAX_AGE_MS + 1), true);
    assert.equal(needsRefresh({ boxes: BOXES, at: null }, 5), true);
});

test('the page opens on another box by its path only', () => {
    const loc = { pathname: '/system/public-records', search: '?q=act', hash: '#x', username: 'u', password: 'p' };
    assert.equal(openHref(BOXES[0], loc), 'https://earth.example.test/system/public-records?q=act');
    assert.equal(openHref(box('x', 'home', 1, 'https://x.example.test///'), { pathname: '/', search: '' }), 'https://x.example.test/');
    // This box, a box with no web address, and an address that is not a web address give nothing.
    assert.equal(openHref(BOXES[2], loc), null);
    assert.equal(openHref(box('y', 'tree', 1, null), loc), null);
    assert.equal(openHref({ ...box('z', 'tree', 1), url: 'javascript:alert(1)' }, loc), null);
});
