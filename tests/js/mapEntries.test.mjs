// node --experimental-vm-modules --test tests/js/mapEntries.test.mjs
//
// W-1116: the people and nodes map of the Atlas page, with a stub of Leaflet and of the network. An
// area is one shaded shape with a list and never a pin. The page asks for the part in view, says in
// words what the map shows, and never sends anything but a read.
import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';
import { groupEntries, inLanes, shapeZoom, viewUrl } from '../../resources/js/lib/mapEntries.js';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

const TOWN = { id: 'town', name: 'Riverton' };
const SQUARE = { km: 4, row: 3, col: 5, bounds: { south: 48.2, west: 16.3, north: 48.24, east: 16.36 } };
const ENTRIES = [
    { id: 'n', type: 'node', level: 'area', place: TOWN, name: 'Ash box', box: 'Ash box' },
    { id: 'p', type: 'person', level: 'area', place: TOWN, name: 'Ann' },
    { id: 'q', type: 'person', level: 'square', square: SQUARE },
];

test('entries of one area or one square stand in one group, and a kind that is off is left out', () => {
    const all = groupEntries(ENTRIES);
    assert.deepEqual(all.map((g) => [g.key, g.entries.length]), [['a:town', 2], ['s:4:3:5', 1]]);
    assert.deepEqual(groupEntries(ENTRIES, { person: false }).map((g) => g.entries.map((e) => e.id)), [['n']]);
    assert.deepEqual(groupEntries([{ id: 'x', type: 'person' }, ...ENTRIES]).length, 2, 'an entry with no shape has no place on the map');
    assert.deepEqual(groupEntries(null), []);
});

test('the view is asked by its four edges, and no finer than three decimals', () => {
    const b = { getSouth: () => 48.123456, getWest: () => -190.5, getNorth: () => 50, getEast: () => 16.98765 };
    assert.equal(viewUrl(b), '/atlas/entries?south=48.123&west=-190.500&north=50.000&east=16.988');
    assert.deepEqual([0, 7, 7.6, 9, 18].map(shapeZoom), [7, 7, 8, 9, 12]);
});

test('steps run a few at a time and one that fails stops no other', async () => {
    let now = 0, most = 0;
    const done = [];
    await inLanes([1, 2, 3, 4, 5, 6], 2, async (n) => { most = Math.max(most, ++now); await new Promise((r) => setTimeout(r, 1)); now--; if (n === 2) throw new Error('no'); done.push(n); });
    assert.equal(most, 2);
    assert.deepEqual(done.sort(), [1, 3, 4, 5, 6]);
});

/* A map that draws nothing and keeps what it was asked. */
function leaflet() {
    const made = [];
    const kind = (name) => (what) => {
        const b = { getSouth: () => 1, getNorth: () => name === 'rectangle' ? 2 : 9, getWest: () => 1, getEast: () => 2 };
        const l = { name, what, on(e, f) { l[e] = f; return l; }, addTo() { l.shown = true; return l; }, remove() { l.shown = false; }, setStyle(s) { l.style = s; }, bringToFront() {}, getBounds: () => b };
        made.push(l);
        return l;
    };
    const events = {};
    const map = { attributionControl: { setPrefix() {}, addAttribution() {} }, setView() {}, on: (e, f) => { events[e] = f; }, remove() {}, getZoom: () => 5, fits: [],
        fitBounds(b) { map.fits.push(b); }, getBounds: () => ({ getSouth: () => 40, getWest: () => 10, getNorth: () => 55, getEast: () => 25 }) };
    return { L: { map: () => map, geoJSON: kind('area'), rectangle: kind('rectangle') }, map, made, events };
}

async function page(answer, user = { id: 'u' }) {
    const asked = [];
    const lf = leaflet();
    const fetch = async (url, o = {}) => {
        asked.push([o.method ?? 'GET', url]);
        if (url.startsWith('/atlas/entries')) return answer();
        if (url.includes('/self.geojson')) return { ok: true, status: 200, json: async () => ({ features: url.includes('town') ? [{}] : [] }) };
        return { ok: true, status: 200, json: async () => ({ results: [{ id: 'town', name: 'Riverton', parent_name: 'Land' }] }) };
    };
    const globals = { fetch, URLSearchParams, document: { documentElement: {}, getElementById: () => null }, getComputedStyle: () => ({ getPropertyValue: () => '' }) };
    const loader = createLoader({ globals, stubs: {
        '@inertiajs/vue3': { usePage: () => ({ props: { auth: { user } } }) },
        leaflet: { default: lf.L }, 'leaflet/dist/leaflet.css': { default: '' },
        '@/lib/mapRemote.js': { attachMapRemote: () => () => {}, mapRemoteWords: () => ({}) }, '@/lib/protomapsBasemap.js': { addProtomapsBasemap: () => {} },
    } });
    const m = mount(await loader.load('resources/js/Components/Map/PeopleMap.vue'), {});
    for (let i = 0; i < 6; i++) await settle();
    const text = (n) => (n.type === 'text' ? n.text : '') + (n.children || []).map(text).join('');
    const button = (word) => m.find((n) => n.tag === 'button' && text(n).includes(word))[0];
    return { m, asked, lf, button };
}

test('the page shades an area once, names what shows as text, and only reads', async () => {
    const p = await page(() => ({ ok: true, status: 200, json: async () => ({ entries: ENTRIES, more: true }) }));
    assert.equal(p.asked[0][1], '/atlas/entries?south=40.000&west=10.000&north=55.000&east=25.000');
    assert.deepEqual(p.lf.made.filter((l) => l.shown).map((l) => l.name).sort(), ['area', 'rectangle'], 'two shapes and no marker');
    const words = p.m.text();
    for (const say of ['Area: Riverton', 'Square of 4 km', 'Ann', 'Ash box', 'Shown in this part of the map: 3', 'Zoom in to see the rest', 'A person, with no name']) assert.ok(words.includes(say), say);
    assert.doesNotMatch(words, /mpl_|mpc_|\{[a-z]+\}/);
    await p.button('People').props.onClick({});
    for (let i = 0; i < 4; i++) await settle();
    assert.ok(!p.m.text().includes('Ann'));
    assert.deepEqual(p.lf.made.filter((l) => l.shown).map((l) => l.name), ['area'], 'the square of a person went, the area of the box stays');
    await p.button('Show on the map').props.onClick({});
    await settle();
    assert.equal(p.lf.map.fits.length, 1);
    assert.ok(p.asked.every(([method]) => method === 'GET'));
});

test('the search of places needs a sign-in, so a stranger gets the map and the list without it', async () => {
    const answer = () => ({ ok: true, status: 200, json: async () => ({ entries: ENTRIES, more: false }) });
    const fields = (p) => p.m.find((n) => n.tag === 'input' && n.props.type === 'search').length;
    assert.equal(fields(await page(answer)), 1);
    const p = await page(answer, null);
    assert.equal(fields(p), 0);
    assert.ok(p.m.text().includes('Area: Riverton'));
});

test('an answer that does not come is said in words, with a way to try again', async () => {
    let ok = false;
    const p = await page(() => (ok ? { ok: true, status: 200, json: async () => ({ entries: [], more: false }) } : { ok: false, status: 429, json: async () => ({}) }));
    assert.ok(p.m.text().includes('The map could not be read'));
    ok = true;
    await p.button('Try again').props.onClick({});
    for (let i = 0; i < 3; i++) await settle();
    assert.ok(p.m.text().includes('Nobody shows in this part of the map.'));
});

test('the map puts no pin anywhere and the Atlas page holds it', () => {
    const read = (f) => readFileSync(new URL('../../resources/js/' + f, import.meta.url), 'utf8');
    assert.doesNotMatch(read('Components/Map/PeopleMap.vue'), /L\.(marker|circle|circleMarker)|centroid|getCenter|geolocation|csrfFetch/);
    assert.match(read('Pages/System/Atlas.vue'), /<PeopleMap /);
});
