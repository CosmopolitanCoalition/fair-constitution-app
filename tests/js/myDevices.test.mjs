// node --experimental-vm-modules --test tests/js/myDevices.test.mjs
//
// W-1112 - the page "My phones and computers" (Pages/Node/MyDevices.vue), mounted with the data of its endpoint:
// adding a device with its steps, the states, removing a lost one, the switches of the owner, and who sees what.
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

const phone = (over = {}) => ({ id: 'd1', name: 'Phone of Ann', kind: 'android', state: 'on', mine: true, person: 'Ann', seen: null, ...over });
const state = (over = {}) => ({ ready: true, may: true, on: true, can_manage: false, shared_screen: false, exits: false, server: 'https://net.elm.example.org', address: 'https://my.elm.example.org', record: null, devices: [], through: [], houses: [], links: [], ...over });
const code = { id: 'd1', server: 'https://net.elm.example.org', key: 'sample-code-one', ends_at: '2026-12-25T10:00:00Z' };

async function open(props, answers = []) {
    const calls = [];
    let turn = null;
    const post = async (url, init) => { calls.push([url, JSON.parse(init?.body || 'null')]); const a = answers.shift() ?? { ok: true, body: props }; return { ok: a.ok, json: async () => a.body }; };
    const loader = createLoader({
        stubs: {
            '@/Components/Node/NodeFrame.vue': { default: Frame }, '@/Components/Ui/Btn.vue': { default: Btn },
            '@/Components/Ui/Icon.vue': { default: { props: ['name'], setup: p => () => h('i', { 'data-icon': p.name }) } },
            '@/Components/Flows/FlowStart.vue': { default: { props: ['flow', 'may'], setup: p => () => h('a', { 'data-flow': p.flow, 'data-may': String(p.may) }) } },
            '@/Components/Wizard/CopyValue.vue': { default: { props: ['label', 'value'], setup: p => () => h('div', { 'data-copy': p.value }) } },
            '@/Components/Sharing/QrCode.vue': { default: { props: ['value', 'label'], setup: p => () => h('div', { 'data-qr': p.value }) } },
            '@/Components/Ui/Field.vue': { default: { props: ['label'], setup: (p, { slots }) => () => h('label', {}, [p.label, slots.control?.({ id: 'f' })]) } },
            '@/lib/csrf': { csrfFetch: post },
        },
        globals: { fetch: post, setInterval: f => { turn = f; return 0; }, clearInterval: () => {} },
    });
    const m = mount(await loader.load('resources/js/Pages/Node/MyDevices.vue'), props);
    await settle(4);
    assert.deepEqual(m.errors, []);
    return { m, calls, tick: async () => { turn(); await settle(6); }, has: a => m.find(n => n.props?.[a] !== undefined), copies: () => m.find(n => n.props?.['data-copy'] !== undefined).map(n => n.props['data-copy']),
        button: words => m.find(n => n.tag === 'button' && textIn(n).includes(words))[0], press: async words => { m.find(n => n.tag === 'button' && textIn(n).includes(words))[0].props.onClick(); await settle(6); } };
}
const box = (p, attr) => p.m.find(n => n.props?.[attr] !== undefined).map(n => (function find(x) { return x.tag === 'input' ? x : (x.children || []).map(find).find(Boolean); })(n));

test('a phone gets its steps with the address and the code, and the code goes when the phone is there', async () => {
    const waiting = state({ devices: [phone({ state: 'waiting' })] });
    const p = await open(state(), [{ ok: true, body: { ...waiting, code } }, { ok: true, body: state({ devices: [phone()] }) }]);
    assert.ok(p.m.text().includes(en('pdv_none')));
    p.m.find(n => n.tag === 'input')[0].props['onUpdate:modelValue']('Phone of Ann');
    await settle(4);
    p.m.find(n => n.tag === 'form')[0].props.onSubmit({ preventDefault: () => {} });
    await settle(6);
    assert.deepEqual(p.calls, [['/node/my-devices/act', { act: 'add', name: 'Phone of Ann', kind: 'android' }]]);
    assert.ok(p.copies().includes('https://net.elm.example.org') && p.copies().includes('sample-code-one'));
    for (const k of ['pdv_step_app_phone', 'pdv_step_no_account', 'pdv_step_server_android', 'pdv_step_key_android', 'pdv_step_wait', 'pdv_state_waiting']) assert.ok(p.m.text().includes(en(k)), k);
    assert.equal(p.has('data-qr').length, 3);
    await p.tick();
    assert.ok(!p.copies().includes('sample-code-one') && !p.has('data-code').length, 'the code is gone');
    assert.ok(p.m.text().includes(en('pdv_done_here', { name: 'Phone of Ann' })));
});

test('a computer gets one line to copy, for its own system', async () => {
    for (const [kind, start] of [['windows', 'tailscale up '], ['mac', '/Applications/Tailscale.app/Contents/MacOS/Tailscale up '], ['linux', 'sudo tailscale up ']]) {
        const p = await open(state({ devices: [phone({ kind, state: 'again' })] }), [{ ok: true, body: { ...state({ devices: [phone({ kind, state: 'waiting' })] }), code } }]);
        await p.press(en('pdv_again'));
        assert.deepEqual(p.calls, [['/node/my-devices/act', { act: 'again', device: 'd1' }]]);
        assert.ok(p.copies().includes(start + '--login-server=https://net.elm.example.org --auth-key=sample-code-one'), kind);
        assert.ok(p.m.text().includes(en('pdv_step_command_' + kind)));
    }
});

test('a lost phone is removed after one question, and each button names its device', async () => {
    const p = await open(state({ devices: [phone(), phone({ id: 'd2', name: 'Laptop', kind: 'mac', state: 'off', seen: '2026-12-24T10:00:00Z', mine: false, person: 'Ben' })] }));
    assert.deepEqual(p.m.find(n => n.tag === 'button' && textIn(n).trim() === en('pdv_remove')).map(n => n.props['aria-label']), [en('pdv_remove_of', { name: 'Phone of Ann' }), en('pdv_remove_of', { name: 'Laptop' })]);
    assert.ok(p.m.text().includes(en('pdv_of', { name: 'Ben' })) && p.m.text().includes(en('pdv_state_off')) && p.m.text().includes(en('pdv_state_on')));
    await p.press(en('pdv_remove'));
    assert.equal(p.calls.length, 0);
    assert.ok(p.m.text().includes(en('pdv_remove_ask')));
    await p.press(en('pdv_remove'));
    assert.deepEqual(p.calls[0], ['/node/my-devices/act', { act: 'remove', device: 'd1' }]);
});

test('the owner has the switches, and a refused one shows what holds', async () => {
    const mine = state({ can_manage: true, links: [{ id: 'a', name: 'Oak box', on: false }] });
    const p = await open(mine, [{ ok: false, body: { message: 'No.' } }, { ok: true, body: { ...mine, links: [{ id: 'a', name: 'Oak box', on: true }] } }]);
    const [exit] = box(p, 'data-exit');
    assert.equal(!!exit.props.checked, false, 'off without a choice');
    exit.props.onChange({ target: { checked: true } });
    await settle(6);
    assert.deepEqual(p.calls[0][1], { act: 'exit', on: true });
    assert.ok(p.m.text().includes('No.') && box(p, 'data-exit')[0] !== exit && !box(p, 'data-exit')[0].props.checked);
    box(p, 'data-let')[0].props.onChange({ target: { checked: true } });
    await settle(6);
    assert.deepEqual(p.calls[1][1], { act: 'let_in', on: true, node: 'a' });
    assert.ok(box(p, 'data-let')[0].props.checked);
    // Another person of the household has no switch, and reads the way out only when it is on.
    const other = await open(state());
    assert.equal(other.has('data-exit').length + other.has('data-let').length, 0);
    assert.ok(!other.m.text().includes(en('pdv_exit_title')));
    const on = await open(state({ exits: true, through: [{ name: 'Elm box', app: 'n-0f2e6e5f' }] }));
    assert.ok(on.m.text().includes(en('pdv_exit_app', { name: 'n-0f2e6e5f' })) && on.m.text().includes(en('pdv_exit_how')));
});

test('the page says why no device can be added', async () => {
    for (const [over, words] of [[{ ready: false }, 'pvn_not_ready'], [{ may: false }, 'pdv_not_you'], [{ on: false, address: null }, 'pdv_no_network'], [{ on: false, address: null, can_manage: true }, 'pdv_no_network_owner'], [{ shared_screen: true }, 'pdv_shared']]) {
        const p = await open(state(over));
        assert.ok(p.m.text().includes(en(words)), words);
        assert.equal(p.m.find(n => n.tag === 'form').length, 0, words);
        assert.equal(p.has('data-flow')[0].props['data-may'], 'false', words);
    }
});

test('the address: by number it says what the browser shows, and the owner reads the record to add', async () => {
    const record = { type: 'A', host: 'my.elm.example.org', value: '100.64.0.1' };
    const p = await open(state({ can_manage: true, address: 'http://100.64.0.1', record, houses: [{ name: 'Oak box', url: 'https://my.oak.example.org' }] }));
    assert.deepEqual(p.copies(), ['http://100.64.0.1', 'my.elm.example.org', '100.64.0.1']);
    assert.equal(p.has('data-plain').length, 1);
    assert.equal(p.m.find(n => n.tag === 'a' && n.props.href === 'https://my.oak.example.org').length, 1);
    const named = await open(state());
    assert.equal(named.has('data-plain').length, 0);
});
