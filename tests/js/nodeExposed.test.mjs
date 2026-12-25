// node --experimental-vm-modules --test tests/js/nodeExposed.test.mjs
//
// W-1112 - the page "What is open" (Pages/Node/Exposed.vue), mounted with the data of its endpoint: the red
// mark on a port nobody listed, the two minutes with "Keep it closed", and the list for everybody else.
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

const web = { id: 'web', name: 'Pages of this box', why: 'Phones open the box here.', ports: [{ proto: 'tcp', port: 8080 }], reach: 'mesh', choices: ['home', 'mesh', 'internet'], program: null, seen: 'open', inside: false, wide: false };
const stream = { ...web, id: 'stream', name: 'Stream server', ports: [{ proto: 'tcp', port: 1935 }], choices: ['box', 'home', 'mesh', 'internet'], program: 'stream_server' };
const db = { ...web, id: 'database', name: 'Database', ports: [{ proto: 'tcp', port: 5432 }], reach: 'box', choices: ['box'], wide: true };
const chat = { ...db, id: 'chat', name: 'Chat server', seen: 'quiet', wide: false };
const state = (over = {}) => ({ can_manage: true, ready: true, helper: 'on', seen_at: '2026-12-24T10:00:00Z', phase: 'watch', asked: false, left: null, kept: false, said: '', short: 2, services: [web, stream, db, chat],
    unlisted: [{ proto: 'tcp', port: 9999, who: 'sample-program' }], blocked: [{ proto: 'tcp', port: 9999, name: null, who: 'sample-program', from: 'home', tried: true }], ...over });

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
    const m = mount(await loader.load('resources/js/Pages/Node/Exposed.vue'), props);
    await settle(4);
    assert.deepEqual(m.errors, []);
    return { m, calls, button: words => m.find(n => n.tag === 'button' && textIn(n).includes(words))[0], has: a => m.find(n => n.props?.[a] !== undefined) };
}

test('an open port that nobody listed has the red mark, its number and its program', async () => {
    const p = await open(state());
    const line = p.has('data-unlisted')[0];
    assert.ok(textIn(line).includes('9999/TCP') && textIn(line).includes('sample-program') && textIn(line).includes(en('exp_odd_mark')));
    assert.ok(JSON.stringify(line.children.map(c => c.props?.class)).includes('frame-chip--danger'));
    assert.ok(textIn(p.has('data-blocked')[0]).includes(en('exp_stop_home', { name: 'sample-program' })));
    // What answers comes first; the database that answers the network is marked too.
    assert.deepEqual(p.has('data-service').map(n => n.props['data-service']), ['web', 'stream', 'database', 'chat']);
    assert.ok(textIn(p.has('data-service')[2]).includes(en('exp_seen_wide')));
    assert.ok(p.m.text().includes(en('exp_odd_note')));
    const none = await open(state({ unlisted: [], blocked: [] }));
    assert.ok(none.m.text().includes(en('exp_odd_none')) && none.m.text().includes(en('exp_stop_none')));
});

test('an unknown program on a listed number is not called blocked', async () => {
    const odd = { proto: 'tcp', port: 1935, who: 'other-program', through: 'mesh' };
    const p = await open(state({ phase: 'closed', unlisted: [odd, { ...odd, port: 9999, through: null }], blocked: [] }));
    assert.deepEqual(p.has('data-through').map(textIn), [en('exp_odd_through_mesh')]);
    assert.ok(p.m.text().includes(en('exp_odd_closed_part')) && !p.m.text().includes(en('exp_odd_closed')));
    const all = await open(state({ phase: 'closed', unlisted: [{ ...odd, through: null }], blocked: [] }));
    assert.ok(all.m.text().includes(en('exp_odd_closed')));
});

test('closing is one press, and in the two minutes the page asks to keep it', async () => {
    const p = await open(state(), { ok: true, body: state({ phase: 'trial', left: 118 }) });
    p.button(en('exp_close')).props.onClick();
    await settle(4);
    assert.deepEqual(p.calls, [['/node/exposed/firewall', { action: 'close' }]]);
    assert.ok(textIn(p.has('data-left')[0]).includes('118'));
    p.button(en('exp_keep')).props.onClick();
    await settle(4);
    assert.deepEqual(p.calls[1], ['/node/exposed/firewall', { action: 'keep' }]);
    p.button(en('exp_open_now')).props.onClick();
    await settle(4);
    assert.deepEqual(p.calls[2][1], { action: 'open' });
    const kept = await open(state({ phase: 'trial', left: 60, kept: true }));
    assert.equal(kept.button(en('exp_keep')), undefined);
});

test('each service has a named choice, a fixed one is words, and a refused choice says why', async () => {
    const p = await open(state(), { ok: false, body: { message: 'Not that way.' } });
    const selects = p.m.find(n => n.tag === 'select');
    assert.deepEqual(selects.map(n => n.props['aria-label']), ['Pages of this box', 'Stream server'].map(name => en('exp_reach_of', { name })));
    const event = { target: { value: 'internet' } };
    selects[0].props.onChange(event);
    await settle(4);
    assert.deepEqual(p.calls, [['/node/exposed/reach', { service: 'web', reach: 'internet' }]]);
    assert.equal(event.target.value, 'mesh', 'the choice that holds is shown again');
    assert.ok(p.m.text().includes('Not that way.'));
    const stop = p.button(en('exp_stop'));
    assert.equal(stop.props['aria-label'], en('exp_stop_of', { name: 'Stream server' }));
    stop.props.onClick();
    await settle(4);
    assert.deepEqual(p.calls[1], ['/node/bundles/programs/request', { program: 'stream_server', action: 'stop' }]);
});

test('without the helper the box cannot be closed here, and the page gives the command', async () => {
    for (const [helper, command] of [['none', './get-started.sh'], ['silent', 'sudo systemctl restart cga-box-firewall'], ['no_tool', 'sudo apt-get install nftables']]) {
        const p = await open(state({ helper }));
        assert.equal(p.button(en('exp_close')), undefined, helper);
        assert.ok(p.has('data-copy').some(n => n.props['data-copy'] === command), helper);
        assert.ok(p.has('data-copy').some(n => n.props['data-copy'] === 'sudo python3 scripts/ops/box_firewall.py open'), 'the way out');
    }
});

test('a person who is not the owner reads the list, and sees no port of this box and no act', async () => {
    const p = await open(state({ can_manage: false, helper: null, phase: null, unlisted: [], blocked: [], services: [web, db].map(s => ({ ...s, seen: 'unknown', wide: false })) }));
    assert.ok(p.m.text().includes(en('exp_operator_only')) && p.m.text().includes('Pages of this box'));
    assert.equal(p.m.find(n => n.tag === 'select' || n.tag === 'button').length, 0);
    assert.equal(p.has('data-flow')[0].props['data-may'], 'false');
});
