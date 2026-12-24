/* W-1050: the page Toolkits. A real order asks one more time and says what was confirmed; a test order goes at
   once; the parcel address is corrected in the row; and the print card shows the fields of the chosen way only. */
import test from 'node:test';
import assert from 'node:assert/strict';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

globalThis.document ??= { activeElement: null }; // v-model asks which field has the focus
const view = (over = {}) => ({ ready: true, states: ['asked', 'approved', 'sent', 'received', 'refused'], counts: { asked: 0, approved: 1, sent: 0, received: 0, refused: 0 }, min_shown: 3, places: true, chunk: 200,
    service: 'TrepStar', mode: 'test', parts: ['name', 'company', 'address', 'city', 'region', 'postcode', 'country', 'email'], ...over });
const print = (over = {}) => ({ ready: true, way: 'trepstar', ways: ['none', 'trepstar', 'file', 'email'], service: 'TrepStar', integration_id: 'c1', other_person: false, choices: [{ id: 'c1', label: 'My TrepStar', valid: true }],
    products: [{ id: '66750', quantity: 1 }], mail: 'standard', mails: ['standard', 'rtrackstandard', 'priority'], mode: 'test', notify: false, email: '', can_mail: true, open: 0, attention: 0, max_pieces: 250, max_products: 5, list_rows: 500, ...over });
const row = (over = {}) => ({ id: 'r1', asked_at: '2027-02-01', place: 'Peru', place_known: true, state: 'approved', next: ['sent', 'refused'], tracking: null, details: [{ label: 'Name', value: 'Vera Visitor' }],
    parcel: { name: 'Vera Visitor', company: '', address: '1 Bean Street', city: 'Lima', region: '', postcode: '', country: 'PE', email: '' }, parcel_missing: ['postcode'], order: null, ...over });

async function mounted(path, props, answer) {
    const calls = [];
    const loader = createLoader({ stubs: { '@/lib/csrf': { csrfFetch: async (url, o = {}) => {
        const call = [o.method || 'GET', url, o.body ? JSON.parse(o.body) : null];
        calls.push(call);
        const [ok, body] = answer(call);
        return { ok, json: async () => body };
    } }, ...SHARED }, globals: { URLSearchParams, Intl, Date, document: globalThis.document } });
    const m = mount(await loader.load(path), props);
    await settle();
    const press = async (words) => {
        const b = m.find((n) => n.tag === 'button' && textOf(n).includes(words));
        assert.equal(b.length, 1, `one button "${words}", found ${b.length}`);
        await b[0].props.onClick({ preventDefault() {} });
        await settle();
    };
    return { m, calls, press };
}
const textOf = (n) => (n.type === 'text' ? n.text : (n.children || []).map(textOf).join(''));
const SHARED = { '@inertiajs/vue3': { Link: { props: ['href'], setup: (p, { slots }) => () => h('a', { href: p.href }, slots.default?.()) }, router: { visit() {} } },
    '@/Components/Flows/FlowStart.vue': { default: { render: () => null } } };
const LIST = 'resources/js/Components/Sites/ToolkitRequestsCard.vue', PRINT = 'resources/js/Components/Sites/ToolkitPrintCard.vue';

test('a test order goes at once and a real order asks one more time', async () => {
    const answer = ([method]) => [true, method === 'POST' ? { said: 'Taken.', view: view(), print: print() } : { requests: [row()], more: false }];
    const t = await mounted(LIST, { siteId: 's1', view: view(), print: print(), open: true }, answer);
    assert.deepEqual(t.m.errors, []);
    assert.match(t.m.text(), /Vera Visitor/);
    await t.press('TrepStar');
    assert.deepEqual(t.calls.filter((c) => c[0] === 'POST'), [['POST', '/settings/sites/s1/toolkit-requests/r1/send', { mode: 'test' }]]);

    const real = await mounted(LIST, { siteId: 's1', view: view({ mode: 'prod' }), print: print({ mode: 'prod' }), open: true }, answer);
    await real.press('TrepStar');
    assert.equal(real.calls.filter((c) => c[0] === 'POST').length, 0, 'the first press orders nothing');
    const group = real.m.find((n) => n.props.role === 'group');
    assert.equal(group.length, 1);
    assert.match(textOf(group[0]), /Vera Visitor.*Lima/s);
    await group[0].children.flatMap(function deep(n) { return [n, ...(n.children || []).flatMap(deep)]; }).filter((n) => n.tag === 'button')[0].props.onClick({ preventDefault() {} });
    await settle();
    assert.deepEqual(real.calls.filter((c) => c[0] === 'POST').map((c) => c[2]), [{ mode: 'prod' }]);
    assert.deepEqual(real.m.errors, []);
});

test('an open order hides the order button, and a refusal stays on the page', async () => {
    const open = await mounted(LIST, { siteId: 's1', view: view(), print: print(), open: true }, () => [true, { requests: [row({ order: { state: 'hold', mode: 'prod', note: 'It waits for money.', open: true } })], more: false }]);
    assert.match(open.m.text(), /It waits for money/);
    assert.equal(open.m.find((n) => n.tag === 'button' && textOf(n).includes('TrepStar')).length, 0);
    const no = await mounted(LIST, { siteId: 's1', view: view(), print: print(), open: true }, ([method]) => (method === 'POST' ? [false, { message: 'The parcel address is not complete.' }] : [true, { requests: [row()], more: false }]));
    await no.press('TrepStar');
    const alert = no.m.find((n) => n.props.role === 'alert');
    assert.equal(alert.map(textOf).join(''), 'The parcel address is not complete.');
});

test('an ordered toolkit is freed only after a second press, and the focus follows', async () => {
    const seen = [];
    globalThis.document.getElementById = (id) => ({ focus: () => seen.push(id) });
    const open = row({ order: { state: 'placed', mode: 'prod', note: '', open: true } });
    const t = await mounted(LIST, { siteId: 's1', view: view({ mode: 'prod' }), print: print(), open: true }, ([method]) => [true, method === 'POST' ? { view: view(), print: print() } : { requests: [open], more: false }]);
    const posts = () => t.calls.filter((c) => c[0] === 'POST');
    await t.press('Free this request');
    assert.equal(posts().length, 0, 'the first press frees nothing');
    assert.match(textOf(t.m.find((n) => n.props.role === 'group')[0]), /second one/);
    await t.press('keep the order');
    assert.equal(t.m.find((n) => n.props.role === 'group').length, 0);
    assert.deepEqual(seen, ['tk-ask-r1', 'tk-release-r1']);
    await t.press('Free this request');
    await t.press('it was cancelled');
    assert.deepEqual(posts(), [['POST', '/settings/sites/s1/toolkit-requests/r1/release', null]]);
    delete globalThis.document.getElementById;
    assert.deepEqual(t.m.errors, []);
});

test('the address of a parcel is corrected in the row', async () => {
    const saved = row({ parcel: { ...row().parcel, postcode: '15001' }, parcel_missing: [] });
    const t = await mounted(LIST, { siteId: 's1', view: view(), print: print(), open: true }, ([method]) => [true, method === 'PUT' ? { request: { parcel: saved.parcel, parcel_missing: [] } } : { requests: [row()], more: false }]);
    const button = t.m.find((n) => n.tag === 'button' && 'aria-expanded' in n.props);
    assert.equal(button[0].props['aria-expanded'], 'false');
    await button[0].props.onClick({ preventDefault() {} });
    await settle();
    const inputs = t.m.find((n) => n.tag === 'input' && String(n.props.id).startsWith('tk-parcel-'));
    assert.deepEqual(inputs.map((n) => n.props.id), view().parts.map((k) => `tk-parcel-${k}`));
    inputs[5].props['onUpdate:modelValue']('15001');
    await t.m.find((n) => n.tag === 'form')[0].props.onSubmit({ preventDefault() {} });
    await settle();
    const put = t.calls.find((c) => c[0] === 'PUT');
    assert.equal(put[1], '/settings/sites/s1/toolkit-requests/r1/parcel');
    assert.equal(put[2].parcel.postcode, '15001');
    assert.deepEqual(t.m.errors, []);
});

test('the print card shows the fields of the chosen way, and no key', async () => {
    const ids = (t) => t.m.find((n) => ['input', 'select'].includes(n.tag)).map((n) => n.props.id).filter(Boolean);
    const trep = await mounted(PRINT, { siteId: 's1', print: print({ open: 2 }) }, () => [true, { print: print(), view: view(), checked: { asked: 2, changed: 1, message: null } }]);
    assert.deepEqual(trep.m.errors, []);
    for (const id of ['tp-way', 'tp-connection', 'tp-id-0', 'tp-q-0', 'tp-mail', 'tp-mode']) assert.ok(ids(trep).includes(id), id);
    assert.equal(trep.m.find((n) => n.tag === 'input' && n.props.type === 'password').length, 0);
    const none = await mounted(PRINT, { siteId: 's1', print: print({ choices: [], integration_id: null }) }, () => [true, {}]);
    assert.ok(!ids(none).includes('tp-connection'));
    assert.ok(none.m.find((n) => n.props.href === '/connections/services/trepstar/setup').length);
    const mail = await mounted(PRINT, { siteId: 's1', print: print({ way: 'email', email: 'shop@example.test', service: null }) }, () => [true, { print: print({ way: 'email' }), view: view(), list: { csv: null, name: 'x.csv', count: 3, left: 1, message: 'Sent.' } }]);
    assert.ok(ids(mail).includes('tp-email') && !ids(mail).includes('tp-id-0'));
    await mail.press('shop@example.test');
    assert.deepEqual(mail.calls, [['POST', '/settings/sites/s1/toolkit-print/list', { by_mail: true }]]);
    assert.match(mail.m.text(), /Sent\./);
});

test('the page says what to do when the person has no site', async () => {
    const page = 'resources/js/Pages/Personal/Toolkits.vue';
    const loader = createLoader({ stubs: { '@/Components/Me/MePage.vue': { default: { props: ['title'], setup: (p, { slots }) => () => h('main', [h('h1', p.title), slots.intro?.(), slots.actions?.(), slots.default?.()]) } },
        '@/lib/csrf': { csrfFetch: async () => ({ ok: true, json: async () => ({ requests: [], more: false }) }) }, ...SHARED }, globals: { URLSearchParams, Intl, Date, document: globalThis.document } });
    const none = mount(await loader.load(page), { sites: [], site: null, view: view(), print: print() });
    assert.deepEqual(none.errors, []);
    assert.ok(none.find((n) => n.props.href === '/settings/sites').length);
    const one = mount(await loader.load(page), { sites: [{ id: 's1', title: 'Toolkit site', owner: 'Ann' }], site: 's1', view: view(), print: print() });
    await settle();
    assert.deepEqual(one.errors, []);
    assert.equal(one.find((n) => n.tag === 'section').length, 2);
    assert.ok(one.find((n) => n.props.href === '/settings/sites/s1').length);
});
