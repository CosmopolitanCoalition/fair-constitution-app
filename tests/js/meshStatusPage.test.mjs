// node --experimental-vm-modules --test tests/js/meshStatusPage.test.mjs
//
// W-1116: the mesh status page. Each linked box has one word and one mark, the list names what needs
// attention with one link each, and the map shows areas and squares, never a pin. A box that shows no
// place is in the list only.
import assert from 'node:assert/strict';
import test from 'node:test';
import { h } from 'vue';
import { readFileSync } from 'node:fs';
import { boxesOnMap, STATUSES, statusKey, statusLook, toneLook, worst } from '../../resources/js/lib/meshStatus.js';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

const read = (f) => readFileSync(new URL('../../resources/js/' + f, import.meta.url), 'utf8');
const WORDS = JSON.parse(read('i18n/locales/en/c_personal.json'));
const SQUARE = { km: 5, row: 1, col: 2, bounds: { south: 48.2, west: 16.3, north: 48.25, east: 16.36 } };
const TOWN = { id: 'town', name: 'Riverton' };
const node = (id, name, status, map = null) => ({ id, server_id: id, name, status, state: 'linked', health: 'good', address: null, last_answer_at: null, last_received_at: null, checked_at: null,
    last_error: null, last_error_at: null, waiting: [], waiting_count: 0, can_retry: false, map });
const STATE = {
    ready: true, enabled: true, operator: true, can_check: true, waiting_total: 0, refusals: [], places_held: [], copy: null, here: { name: 'Ash box', map: { place: TOWN } },
    nodes: [node('b', 'Birch box', 'away', { place: TOWN }), node('c', 'Cedar box', 'answers', { square: SQUARE }), node('d', 'Dale box', 'refused')],
    attention: { count: 3, entries: [
        { kind: 'no_contact', tone: 'bad', title: 'Birch box does not answer', text: 'Look if the box is switched on.', server_id: 'b', at: '2027-02-03T10:00:00+00:00', href: '/settings/mesh-health#box-b' },
        { kind: 'backup', tone: 'warn', title: 'A backup failed', text: 'Open the Backups page.', server_id: null, at: null, href: '/node/backups' },
    ] },
};

test('every status has its own word and a mark, and a new one is told as not known', () => {
    for (const s of STATUSES) {
        assert.ok(WORDS[statusKey(s).slice(11)], s);
        assert.ok(statusLook(s).icon && statusLook(s).token, s);
    }
    assert.equal(statusKey('later'), 'c_personal.mhl_health_unknown');
    for (const tone of ['bad', 'warn', 'info', 'other']) assert.ok(WORDS[toneLook(tone).key.slice(11)], tone);
    // Boxes that stopped and boxes that answer differ by more than the colour.
    assert.notEqual(statusLook('away').dash, statusLook('answers').dash);
    assert.notEqual(statusLook('away').icon, statusLook('answers').icon);
});

test('boxes of one area stand in one group with the most serious state, and a box with no place is in the list only', () => {
    const { groups, hidden } = boxesOnMap(STATE);
    assert.deepEqual(groups.map((g) => [g.key, g.status, g.boxes.map((b) => b.name)]), [['a:town', 'away', ['Ash box', 'Birch box']], ['s:5:1:2', 'answers', ['Cedar box']]]);
    assert.deepEqual(hidden.map((b) => b.name), ['Dale box']);
    assert.deepEqual(boxesOnMap({ nodes: [] }), { groups: [], hidden: [] });
    assert.equal(worst(['answers', 'here']), 'answers');
});

function leaflet() {
    const made = [];
    const kind = (name) => (what, o) => {
        const l = { name, style: o?.style ?? o, addTo() { l.shown = true; return l; }, remove() { l.shown = false; }, setStyle(s) { l.style = s; }, unbindTooltip() {}, bindTooltip(e) { l.words = e.textContent; },
            getBounds: () => ({ getSouth: () => 1, getNorth: () => 2, getWest: () => 1, getEast: () => 2 }) };
        made.push(l);
        return l;
    };
    const map = { attributionControl: { setPrefix() {}, addAttribution() {} }, setView() {}, on() {}, remove() {}, fits: [], fitBounds(b) { map.fits.push(b); } };
    return { L: { map: () => map, geoJSON: kind('area'), rectangle: kind('square') }, map, made };
}
const text = (n) => (n.type === 'text' ? n.text : '') + (n.children || []).map(text).join('');

async function open(file, props, answers = {}, stubs = {}) {
    const lf = leaflet();
    const asked = [];
    const fetch = async (url, o = {}) => {
        asked.push([o.method ?? 'GET', url]);
        const body = Object.entries(answers).find(([k]) => url.includes(k))?.[1];
        return body === undefined ? { ok: false, status: 404, json: async () => ({}) } : { ok: true, status: 200, json: async () => body };
    };
    const globals = { fetch, URLSearchParams, setInterval: () => 0, clearInterval: () => {}, document: { documentElement: {}, createElement: () => ({}) }, getComputedStyle: () => ({ getPropertyValue: () => '' }) };
    const loader = createLoader({ globals, stubs: {
        '@inertiajs/vue3': { Link: { props: ['href'], setup: (p, { slots }) => () => h('a', { href: p.href }, slots.default?.()) } },
        leaflet: { default: lf.L }, 'leaflet/dist/leaflet.css': { default: '' }, '@/lib/csrf': { csrfFetch: fetch },
        '@/lib/mapRemote.js': { attachMapRemote: () => () => {}, mapRemoteWords: () => ({}) }, '@/lib/protomapsBasemap.js': { addProtomapsBasemap: () => {} }, ...stubs,
    } });
    const m = mount(await loader.load(file), props);
    for (let i = 0; i < 6; i++) await settle();
    return { m, lf, asked };
}

test('the map draws an area and a square, says name and state on each, and lists the box that shows no place', async () => {
    const { m, lf, asked } = await open('resources/js/Components/Map/NodesMap.vue', { state: STATE }, { 'town/self.geojson': { features: [{}] } });
    assert.deepEqual(lf.made.filter((l) => l.shown).map((l) => [l.name, l.words]).sort(), [['area', 'Ash box: This box, Birch box: Does not answer'], ['square', 'Cedar box: Answers']]);
    const all = m.text();
    for (const say of ['Area: Riverton', 'Square of 5 km', 'Shows no place', 'Dale box', 'Does not accept this box']) assert.ok(all.includes(say), say);
    assert.doesNotMatch(all, /mst_|mpl_|\{[a-z]+\}/);
    assert.ok(asked.every(([method, url]) => method === 'GET' && url.includes('/self.geojson')));
    assert.equal(lf.map.fits.length, 1, 'the map shows all boxes at the start');
    await m.find((n) => n.tag === 'button' && text(n).includes('Show on the map'))[0].props.onClick({});
    assert.equal(lf.map.fits.length, 2);
    assert.doesNotMatch(read('Components/Map/NodesMap.vue'), /L\.(marker|circle|circleMarker)|centroid|getCenter|geolocation|innerHTML/);
});

test('the list tells how serious each entry is, what to do and where, and how many more there are', async () => {
    const { m } = await open('resources/js/Components/Mesh/AttentionList.vue', { attention: STATE.attention, onPage: true });
    const all = m.text();
    for (const say of ['Things in this list: 3', 'Act now', 'Birch box does not answer', 'Look if the box is switched on.', 'Last answer:', 'Look at this', 'More in this list: 1']) assert.ok(all.includes(say), say);
    const links = m.find((n) => n.tag === 'a');
    assert.deepEqual(links.map((a) => [a.props.href, a.props['aria-label']]), [['#box-b', 'Open: Birch box does not answer'], ['/node/backups', 'Open: A backup failed']]);
    const none = await open('resources/js/Components/Mesh/AttentionList.vue', { attention: { count: 0, entries: [] } });
    assert.ok(none.m.text().includes('Nothing needs your attention.'));
});

test('the short form names the count and leads to the page, and shows nothing before an answer', async () => {
    const brief = { ready: true, enabled: true, linked: 3, answer: 1, attention: STATE.attention };
    const { m, asked } = await open('resources/js/Components/Mesh/MeshBrief.vue', {}, { '/settings/mesh-health/brief': brief });
    assert.deepEqual(asked, [['GET', '/settings/mesh-health/brief']]);
    assert.ok(m.text().includes('1 of 3 linked boxes answer.'));
    assert.deepEqual(m.find((n) => n.tag === 'a').map((a) => a.props.href), ['/settings/mesh-health#box-b', '/node/backups', '/settings/mesh-health']);
    const off = await open('resources/js/Components/Mesh/MeshBrief.vue', {});
    assert.equal(off.m.text().trim(), '');
    assert.match(read('Pages/Node/Health.vue'), /<MeshBrief \/>/);
    assert.match(read('Pages/Operator/Mesh.vue'), /href="\/settings\/mesh-health"/);
});

test('the page holds the list, the map and one place for each entry to lead to, and the owner checks all boxes now', async () => {
    const plain = { default: { setup: (_, { slots }) => () => slots.default?.() } };
    const nothing = { default: { render: () => null } };
    const { m, asked } = await open('resources/js/Pages/Personal/MeshHealth.vue', { mesh: STATE }, { '/check': { ...STATE, checked: { asked: 3, answer: 2 }, attention: { count: 0, entries: [] } } }, {
        '@/Components/Settings/SettingsShell.vue': plain, '@/Components/Map/NodesMap.vue': nothing, '@/Components/Mesh/NodeBlockPanel.vue': nothing, '@/Components/Mesh/MeshRulingsPanel.vue': nothing, '@/Components/Flows/FlowLaunchCards.vue': nothing,
    });
    assert.ok(m.text().includes('Needs your attention') && m.text().includes('Shows no place on the map'));
    assert.deepEqual(m.find((n) => /^(box-|refused)/.test(n.props?.id ?? '')).map((n) => n.props.id), ['box-b', 'box-c', 'box-d', 'refused']);
    await m.find((n) => n.tag === 'button' && text(n).includes('Check all boxes now'))[0].props.onClick({});
    for (let i = 0; i < 4; i++) await settle();
    assert.deepEqual(asked, [['POST', '/settings/mesh-health/check']]);
    assert.ok(m.text().includes('Boxes asked: 3. Boxes that answered: 2.') && m.text().includes('Nothing needs your attention.'));
    assert.doesNotMatch(m.text(), /mst_|mhl_|\{[a-z]+\}/);
});
