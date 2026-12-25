// node --experimental-vm-modules --test tests/js/mapChoiceFlow.test.mjs
//
// W-1116: the guided map choice on the Map settings page, walked with a stub of the network: the
// level, the area, who sees it, what shows, the preview for each reader, and the save. Nothing is
// saved before the last step, no raw key shows, and the box asks for a place by name.
import assert from 'node:assert/strict';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

const PLACES = [{ id: 'farm', name: 'Farm', uses: { id: 'town', name: 'Town' } }, { id: 'town', name: 'Town', uses: { id: 'town', name: 'Town' } }];
const CHOICE = { type: 'person', id: 'u1', level: 'hidden', held: false, legacy: false, child: false, place: null, square: null, audience: null, audience_ref: null, fields: [], note: '',
    review_at: null, review_due: false, levels: ['hidden', 'counted', 'area', 'square'], audiences: ['household', 'organization', 'circle', 'signed_in', 'linked', 'public'],
    all_fields: ['name', 'picture', 'card', 'languages', 'note'], places: PLACES };

async function flow(choice = CHOICE, props = {}) {
    const calls = [];
    const saved = [];
    const entry = { id: 'e', type: 'person', level: 'area', place: { id: 'town', name: 'Town' }, name: 'Ann' };
    const loader = createLoader({
        stubs: {
            '@/lib/csrf.js': { csrfFetch: async (url, o) => {
                const body = JSON.parse(o.body);
                calls.push([o.method, url, body]);
                const answer = url.endsWith('/preview') ? { level: 'area', stranger: null, signed_in: entry, linked: null, chosen: entry }
                    : url.endsWith('/square') ? { km: 4, row: 3, col: 5, bounds: { south: 1, west: 1, north: 2, east: 2 }, least_km: 4, place: PLACES[1] } : { choice: {} };
                return { ok: true, status: 200, json: async () => answer };
            } },
            '@/Components/Map/MapShape.vue': { default: { props: ['label', 'place', 'square', 'pick'], setup: (p) => () => h('div', { role: 'region', 'aria-label': p.label }) } },
        },
    });
    const C = await loader.load('resources/js/Components/Map/MapChoiceFlow.vue');
    const m = mount(C, { choice, name: 'You', groups: { household: [{ id: 'h1', name: 'Lake house' }], organization: [], circle: [] }, onSaved: (j) => saved.push(j), ...props });
    await settle();
    const text = (n) => (n.type === 'text' ? n.text : '') + (n.children || []).map(text).join('');
    const press = async (word) => { const b = m.find((n) => n.tag === 'button' && text(n).trim() === word); assert.equal(b.length, 1, word); assert.ok(!b[0].props.disabled, word + ' is open'); await b[0].props.onClick({}); await settle(); };
    const pick = async (value) => { const r = m.find((n) => n.tag === 'input' && n.props.type === 'radio' && n.props.value === value)[0]; assert.ok(r, 'option ' + value); (r.props['onUpdate:modelValue'] || (() => {}))(value); (r.props.onChange || (() => {}))({ target: { value } }); await settle(); };
    return { m, calls, saved, press, pick };
}
const clean = (m) => assert.doesNotMatch(m.text(), /mpc_|atb_|\{[a-z]+\}/);

test('a person chooses an area, sees who sees what, and only then it is saved', async () => {
    const f = await flow();
    assert.match(f.m.text(), /Hidden\. Nobody sees this on the map\./);
    await f.press('Choose how you show');
    clean(f.m);
    await f.pick('area');
    await f.press('Next');
    clean(f.m);
    assert.match(f.m.text(), /Too few people live here\. Choose Town, or a larger place\./);
    await f.pick('town');
    await f.press('Next');
    clean(f.m);
    assert.doesNotMatch(f.m.text(), /One of your circles/, 'a group kind with no group is not offered');
    await f.pick('signed_in');
    await f.press('Next');
    clean(f.m);
    await f.press('Next');
    clean(f.m);
    assert.deepEqual(f.calls.map((c) => c[0] + ' ' + c[1]), ['POST /settings/map/choice/preview'], 'nothing is saved yet');
    assert.match(f.m.text(), /A stranger with no account\s*Sees nothing\./);
    assert.match(f.m.text(), /Shown as an area: Town/);
    await f.press('Save this choice');
    assert.deepEqual(f.calls[1].slice(0, 2), ['PUT', '/settings/map/choice']);
    assert.deepEqual(f.calls[1][2], { type: 'person', id: 'u1', level: 'area', place_id: 'town', square: null, audience: 'signed_in', audience_ref: null, fields: [], note: null, confirm_public: false });
    assert.equal(f.saved.length, 1);
    assert.equal(f.m.errors.length, 0, String(f.m.errors[0]));
    f.m.unmount();
});

test('the closer square starts at the middle of the place and moves with buttons', async () => {
    const f = await flow();
    await f.press('Choose how you show');
    await f.pick('square');
    await f.press('Next');
    clean(f.m);
    assert.deepEqual(f.calls[0][2].square, null);
    assert.match(f.m.text(), /The square is 4 km wide/);
    await f.press('North');
    assert.deepEqual(Object.keys(f.calls[1][2].square), ['km', 'row', 'col']);
    f.m.unmount();
});

test('the box searches a place by name, and the home place is never filled in', async () => {
    const f = await flow({ ...CHOICE, type: 'node', id: 'self', levels: ['hidden', 'area', 'square'], audiences: ['signed_in', 'linked', 'public'], all_fields: ['name', 'kind', 'community', 'services', 'address', 'note'], places: [] });
    await f.press('Choose how it shows');
    assert.match(f.m.text(), /If this box is in your home/);
    await f.pick('square');
    await f.press('Next');
    clean(f.m);
    assert.equal(f.calls.length, 0, 'no place is asked for before the operator names one');
    assert.equal(f.m.find((n) => n.tag === 'input' && n.props.type === 'search').length, 1);
    f.m.unmount();
});

test('a child is told what is open, and a hidden entry after a move says why', async () => {
    const f = await flow({ ...CHOICE, child: true, levels: ['hidden', 'counted'], places: [] });
    await f.press('Choose how you show');
    assert.equal(f.m.find((n) => n.tag === 'input' && n.props.type === 'radio').length, 2);
    f.m.unmount();
    const g = await flow({ ...CHOICE, level: 'area', held: true, place: { id: 'town', name: 'Town' }, audience: 'public', review_at: '2027-12-01' });
    assert.match(g.m.text(), /Hidden, because the home place changed/);
    clean(g.m);
    // The old place is not filled in: the person picks again near the new home.
    await g.press('Choose how you show');
    await g.press('Next');
    assert.equal(g.m.find((n) => n.tag === 'input' && n.props.type === 'radio' && n.props.checked === true).length, 0);
    assert.ok(g.m.find((n) => n.tag === 'button' && n.props.disabled === true).length >= 1, 'no way on before a place is picked');
    g.m.unmount();
});
