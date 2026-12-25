// node --experimental-vm-modules --test tests/js/signingProgram.test.mjs
//
// Row W-1115 - the page of the signing program (Pages/Node/Signing.vue), mounted with the data its endpoint
// gives. Each act is pressed and what goes over the line is read. A person who is not the owner reads one state.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const CAT = englishCatalogue();
const en = k => CAT['c_personal.' + k];
const PAGE = 'resources/js/Pages/Node/Signing.vue';
const textIn = n => (n.type === 'text' ? n.text : (n.children || []).map(textIn).join(' '));
const Btn = { inheritAttrs: false, props: ['variant', 'disabled', 'type', 'size'], setup: (p, { slots, attrs }) => () => h('button', { ...attrs, type: p.type || 'button', disabled: p.disabled }, slots.default?.()) };
const Field = { props: ['label', 'hint'], setup: (p, { slots }) => () => h('label', {}, [p.label, slots.control?.({ id: 'f', describedBy: 'g' }), p.hint]) };
const Frame = { setup: (_, { slots }) => () => h('div', {}, [slots.intro?.(), slots.default?.()]) };

async function open(props, answer = { ok: true, body: {} }) {
    const calls = [];
    const loader = createLoader({
        stubs: {
            '@/Components/Node/NodeFrame.vue': { default: Frame }, '@/Components/Ui/Btn.vue': { default: Btn }, '@/Components/Ui/Field.vue': { default: Field },
            '@/Components/Ui/Icon.vue': { default: { render: () => null } },
            '@/Components/Flows/FlowStart.vue': { default: { props: ['flow', 'may'], setup: p => () => h('a', { 'data-flow': p.flow, 'data-may': String(p.may) }) } },
            '@/Components/Wizard/CopyValue.vue': { default: { props: ['label', 'value'], setup: p => () => h('div', { 'data-copy': p.value }, [p.label]) } },
            '@/lib/csrf': { csrfFetch: async (url, init) => { calls.push([url, init?.method || 'GET', JSON.parse(init?.body || 'null')]); return { ok: answer.ok, json: async () => answer.body }; } },
        },
    });
    const m = mount(await loader.load(PAGE), props);
    await settle(4);
    assert.deepEqual(m.errors, []);
    const find = (tag, words) => m.find(n => n.tag === tag && textIn(n).includes(words))[0];
    return { m, calls, find, press: async words => { find('button', words).props.onClick(); await settle(4); }, copies: () => m.find(n => n.props?.['data-copy'] !== undefined).map(n => n.props['data-copy']) };
}

const off = (over = {}) => ({ can_manage: true, can_open: false, connected: false, own: false, running: false, program: { state: 'unknown', lines: ['The host has not reported on this program yet.'], waiting: null },
    address: null, suggestion: 'docuseal.example.org', checked: null, api_address: 'http://signing:3000/api', service_address: 'http://nginx:80', connection: null, ...over });
const on = (over = {}) => off({ running: true, can_open: true, program: { state: 'running', lines: [], waiting: null }, address: 'docuseal.example.org', suggestion: null, connected: true,
    connection: { mine: true, serves: false, here: true, paid: false, sheet: false, status: null, checked_at: null }, ...over });

test('the program is off: one press asks the box to start it, and the offered name is saved', async () => {
    const p = await open(off(), { ok: true, body: off({ program: { state: 'unknown', lines: [], waiting: 'start' } }) });
    assert.ok(p.m.text().includes(en('sgp_is_off')) && p.m.text().includes(en('sgp_open_needs_on')) && p.m.text().includes(en('sgp_not_connected')));
    assert.equal(p.find('a', en('sgp_open')), undefined, 'nothing to open yet');
    assert.equal(p.find('button', en('sgp_test')), undefined, 'nothing to test yet');
    assert.ok(p.find('a', en('sgp_paste_key')).props.href.endsWith('/docuseal/setup'));
    await p.press(en('sgp_turn_on'));
    assert.deepEqual(p.calls, [['/node/signing/program', 'POST', { action: 'start' }]]);
    assert.ok(p.m.text().includes(en('sgp_starting')) && p.m.text().includes(en('sgp_asked_start')));
    p.m.find(n => n.tag === 'form')[0].props.onSubmit({ preventDefault() {} });
    await settle(4);
    assert.deepEqual(p.calls[1], ['/node/signing/address', 'POST', { address: 'docuseal.example.org' }]);
});

test('the program runs: it opens in a new tab, the values are ready to copy, and the test says its answer', async () => {
    const p = await open(on(), { ok: true, body: { ...on({ connection: { ...on().connection, serves: true, status: 'ok', checked_at: '2026-12-24T10:00:00Z' } }), tested: { ok: true, words: 'DocuSeal answers.' } } });
    const link = p.find('a', en('sgp_open'));
    assert.deepEqual([link.props.href, link.props.target, link.props.rel], ['/node/signing/open', '_blank', 'noopener']);
    assert.ok(textIn(link).includes(en('sgp_new_tab')));
    assert.deepEqual(p.copies(), ['docuseal.example.org', 'http://nginx:80', 'https://docuseal.example.org', 'http://signing:3000/api']);
    for (const k of ['sgp_runs', 'sgp_press_test', 'sgp_fact_here', 'sgp_fact_free', 'sgp_fact_no_sheet']) assert.ok(p.m.text().includes(en(k)), k);
    await p.press(en('sgp_test'));
    assert.equal(p.calls[0][0], '/node/signing/test');
    assert.ok(p.m.text().includes('DocuSeal answers.') && p.m.text().includes(en('sgp_serves')));
});

test('a test that fails and a refused name are said as an alert', async () => {
    const bad = await open(on(), { ok: true, body: { ...on({ connection: { ...on().connection, status: 'failed' } }), tested: { ok: false, words: 'DocuSeal did not take the connection.' } } });
    await bad.press(en('sgp_test'));
    const alert = p => p.m.find(n => n.props?.role === 'alert').map(textIn).join(' ');
    assert.ok(alert(bad).includes('DocuSeal did not take the connection.'));
    assert.ok(bad.m.text().includes(en('sgp_test_failed')));
    const no = await open(on(), { ok: false, body: { message: 'This box has no tunnel.' } });
    await no.press(en('sgp_tunnel'));
    assert.deepEqual([no.calls[0][0], alert(no).trim()], ['/node/signing/tunnel', 'This box has no tunnel.']);
});

test('a person who is not the owner reads one state and gets no act', async () => {
    const p = await open({ can_manage: false, connected: true, own: false, running: true });
    assert.ok(p.m.text().includes(en('sgp_ready_box')) && p.m.text().includes(en('sgp_owner_only')) && p.m.text().includes(en('sgp_own_key')));
    assert.equal(p.m.find(n => n.tag === 'button').length, 0);
    assert.deepEqual(p.copies(), []);
    assert.equal(p.m.find(n => n.props?.['data-flow'])[0].props['data-may'], 'false');
});

const HOOK = { url: 'http://nginx/signing/webhook', header: 'X-Statecraft-Signing', made_at: null };

test('the signature sheet is a download, and its places are set with one press', async () => {
    const none = await open(on());
    assert.equal(none.find('a', en('sgp_sheet_get')).props.href, '/signatures/sheet.pdf');
    assert.equal(none.find('button', en('sgp_sheet_set')), undefined, 'no sheet is chosen yet');
    const p = await open(on({ connection: { ...on().connection, sheet: true } }), { ok: true, body: { ...on(), tested: { ok: true, words: 'The signature sheet is ready.' } } });
    await p.press(en('sgp_sheet_set'));
    assert.equal(p.calls[0][0], '/node/signing/sheet');
    assert.ok(p.m.text().includes('The signature sheet is ready.'));
    const paid = await open(on({ connection: { ...on().connection, paid: true } }));
    assert.equal(paid.find('a', en('sgp_sheet_get')), undefined, 'a paid key needs no sheet');
});

test('the secret of the webhook is shown one time, after the press', async () => {
    const p = await open(on({ webhook: HOOK }), { ok: true, body: { ...on({ webhook: { ...HOOK, made_at: '2026-12-25T10:00:00Z' } }), webhook_secret: 'made-up-secret' } });
    assert.ok(p.copies().includes(HOOK.url) && p.copies().includes(HOOK.header) && !p.copies().includes('made-up-secret'));
    await p.press(en('sgp_hook_make'));
    assert.equal(p.calls[0][0], '/node/signing/webhook');
    assert.ok(p.copies().includes('made-up-secret') && p.m.text().includes(en('sgp_hook_once')));
    const later = await open(on({ webhook: { ...HOOK, made_at: '2026-12-25T10:00:00Z' } }));
    assert.ok(later.find('button', en('sgp_hook_again')) && !later.m.text().includes(en('sgp_hook_once')));
});

test('the page has no field for a key and no left or right in its style', () => {
    const src = readFileSync(new URL('../../' + PAGE, import.meta.url), 'utf8');
    assert.equal((src.match(/<input/g) || []).length, 1, 'the name is the one field');
    assert.doesNotMatch(src, /type="password"|margin-left|margin-right|padding-left|padding-right|text-align: (left|right)/);
});
