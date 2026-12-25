// node --experimental-vm-modules --test tests/js/privateNetwork.test.mjs
//
// W-1112 - the page "Private network" (Pages/Node/PrivateNetwork.vue), mounted with the data of its endpoint:
// joining with one press, the meeting point with what it needs, the move of the role, and the page of everybody else.
import assert from 'node:assert/strict';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const CAT = englishCatalogue();
const en = (k, a = {}) => CAT['c_personal.' + k].replace(/\{(\w+)\}/g, (_, n) => a[n]);
const textIn = n => (n.type === 'text' ? n.text : (n.children || []).map(textIn).join(' '));
const Btn = { inheritAttrs: false, props: ['variant', 'disabled', 'type', 'size'], setup: (p, { slots, attrs }) => () => h('button', { ...attrs, type: 'button', disabled: p.disabled }, slots.default?.()) };
const Frame = { setup: (_, { slots }) => () => h('div', {}, [slots.intro?.(), slots.default?.()]) };

const oak = { id: 'a', name: 'Oak box', used: false }, pine = { id: 'b', name: 'Pine box', used: false };
const state = (over = {}) => ({ can_manage: true, ready: true, role: 'none', serving: false, joins: false, by_itself: true, note: null, host: 'net.elm.example.org', host_fixed: false, certificate: true,
    program: { state: 'off', waiting: false, key: true }, primary: null, client: 'none', address: null, links: 2, members: [], line: [], offers: [oak], ...over });
const leading = (over = {}) => state({ role: 'in_use', serving: true, joins: true, client: 'on', program: { state: 'running', waiting: false, key: true }, offers: [], primary: { id: 'me', name: 'Elm', url: 'https://net.elm.example.org', up: null, since: null },
    members: [{ id: 'a', name: 'Oak box', on: true, joined: true, can_serve: true, left_behind: ['Ash box'] }, { id: 'c', name: 'Ash box', on: false, joined: false, can_serve: false, left_behind: [] }], ...over });
const ready = (over = {}) => state({ role: 'ready', serving: true, joins: true, offers: [{ ...oak, used: true }], client: 'joining', primary: { id: 'a', name: 'Oak box', url: 'https://net.oak.example.org', up: false, since: '2026-12-24T10:00:00Z' }, ...over });

async function open(props, answer = { ok: true, body: {} }) {
    const calls = [];
    const post = async (url, init) => { calls.push([url, JSON.parse(init?.body || 'null')]); return { ok: answer.ok, json: async () => answer.body }; };
    const loader = createLoader({
        stubs: {
            '@/Components/Node/NodeFrame.vue': { default: Frame }, '@/Components/Ui/Btn.vue': { default: Btn },
            '@/Components/Ui/Icon.vue': { default: { props: ['name'], setup: p => () => h('i', { 'data-icon': p.name }) } },
            '@/Components/Flows/FlowStart.vue': { default: { props: ['flow', 'may'], setup: p => () => h('a', { 'data-flow': p.flow, 'data-may': String(p.may) }) } },
            '@/Components/Wizard/CopyValue.vue': { default: { props: ['label', 'value'], setup: p => () => h('div', { 'data-copy': p.value }) } },
            '@/Components/Ui/Field.vue': { default: { props: ['label'], setup: (p, { slots }) => () => h('label', {}, [p.label, slots.control?.({ id: 'f' })]) } },
            '@/lib/csrf': { csrfFetch: post },
        },
        globals: { fetch: post, setInterval: () => 0, clearInterval: () => {} },
    });
    const m = mount(await loader.load('resources/js/Pages/Node/PrivateNetwork.vue'), props);
    await settle(4);
    assert.deepEqual(m.errors, []);
    return { m, calls, press: async words => { m.find(n => n.tag === 'button' && textIn(n).includes(words))[0].props.onClick(); await settle(4); },
        button: words => m.find(n => n.tag === 'button' && textIn(n).includes(words))[0], has: a => m.find(n => n.props?.[a] !== undefined) };
}

test('a box joins the network of a linked box with one press, and each button names its box', async () => {
    const p = await open(state({ offers: [oak, pine] }), { ok: true, body: state({ role: 'member', joins: true, primary: { id: 'b', name: 'Pine box', up: null, since: null }, offers: [oak, { ...pine, used: true }], client: 'joining' }) });
    assert.deepEqual(p.m.find(n => n.tag === 'button' && textIn(n).includes(en('pvn_join_button'))).map(n => n.props['aria-label']), [en('pvn_join_of', { name: 'Oak box' }), en('pvn_join_of', { name: 'Pine box' })]);
    p.m.find(n => n.props?.['aria-label'] === en('pvn_join_of', { name: 'Pine box' }))[0].props.onClick();
    await settle(4);
    assert.deepEqual(p.calls, [['/node/network/act', { act: 'join', node: 'b' }]]);
    assert.ok(p.m.text().includes(en('pvn_role_member', { name: 'Pine box' })) && p.m.text().includes(en('pvn_now_coming')));
});

test('a refused act says why and changes nothing', async () => {
    const p = await open(state(), { ok: false, body: { message: 'Not that way.' } });
    await p.press(en('pvn_join_button'));
    assert.ok(p.m.text().includes('Not that way.') && p.m.text().includes(en('pvn_now_none')));
});

test('the meeting point says what it needs: the name, two ports, the record and the certificate', async () => {
    const p = await open(leading({ certificate: false }));
    for (const k of ['pvn_cert_none', 'pvn_need_dns', 'pvn_need_web', 'pvn_need_find', 'pvn_point_runs']) assert.ok(p.m.text().includes(en(k)), k);
    assert.deepEqual(p.has('data-copy').map(n => n.props['data-copy']), ['net.elm.example.org']);
    // Its boxes, each with words and a mark.
    assert.deepEqual(p.has('data-member').map(n => textIn(n).includes(en('pvn_box_on'))), [true, false]);
});

test('moving the role names the boxes that would not follow, and stopping asks first', async () => {
    const p = await open(leading(), { ok: true, body: leading() });
    assert.ok(textIn(p.has('data-left')[0]).includes(en('pvn_left_behind', { names: 'Ash box' })));
    await p.press(en('pvn_move'));
    assert.deepEqual(p.calls, [['/node/network/act', { act: 'move', node: 'a' }]]);
    await p.press(en('pvn_stop'));
    assert.equal(p.calls.length, 1, 'the first press only asks');
    assert.ok(p.m.text().includes(en('pvn_stop_moves')));
    await p.press(en('pvn_stop'));
    assert.deepEqual(p.calls[1][1], { act: 'stop' });
    const alone = await open(leading({ members: [] }));
    await alone.press(en('pvn_stop'));
    assert.ok(alone.m.text().includes(en('pvn_stop_ends')));
});

test('a box that stands ready can take the role when the other one is gone, and the switch shows what holds', async () => {
    const p = await open(ready(), { ok: false, body: { message: 'No.' } });
    assert.ok(p.m.text().includes(en('pvn_now_gone')));
    assert.ok(p.button(en('pvn_take')));
    const box = () => p.m.find(n => n.tag === 'input' && n.props.type === 'checkbox')[0];
    const before = box();
    before.props.onChange({ target: { checked: false } });
    await settle(4);
    assert.deepEqual(p.calls, [['/node/network/act', { act: 'by_itself', on: false }]]);
    assert.ok(box() !== before && box().props.checked === true, 'the choice that holds is shown again');
    const up = await open(ready({ primary: { id: 'a', name: 'Oak box', up: true, since: null } }));
    assert.equal(up.button(en('pvn_take')), undefined);
});

test('a person who is not the owner reads one state and gets no act', async () => {
    const p = await open({ can_manage: false, ready: true, role: 'none', client: 'none', offers: [], members: [], line: [] });
    assert.ok(p.m.text().includes(en('pvn_operator_only')) && p.m.text().includes(en('pvn_now_none')));
    assert.equal(p.m.find(n => n.tag === 'button').length, 0);
    assert.equal(p.has('data-flow')[0].props['data-may'], 'false');
});

test('no name in the way of the box: the owner reads what to do', async () => {
    const none = await open(state({ links: 0, offers: [], host: null }));
    assert.ok(none.m.text().includes(en('pvn_no_links')));
    assert.equal(none.button(en('pvn_serve')).props.disabled, true);
    const old = await open({ can_manage: true, ready: false, role: 'none' });
    assert.ok(old.m.text().includes(en('pvn_not_ready')) && !old.button(en('pvn_serve')));
    for (const note of ['closed', 'link_ended', 'not_linked']) assert.ok((await open(state({ note }))).m.text().includes(en('pvn_note_' + note)), note);
});
