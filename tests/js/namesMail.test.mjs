// node --experimental-vm-modules --test tests/js/namesMail.test.mjs
//
// W-0501, W-0539, W-0673 - three parts a person uses to give a box its names and its mail: the mail line
// (Components/Mail/MailLine.vue), the names at home (Pages/Node/LocalNames.vue) and the tunnel made from the
// page (Pages/Node/Reach.vue). Each is mounted with the data its endpoint gives, and each act is pressed.
import assert from 'node:assert/strict';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const CAT = englishCatalogue();
const en = k => CAT['c_personal.' + k];
const textIn = n => (n.type === 'text' ? n.text : (n.children || []).map(textIn).join(' '));
const Btn = { inheritAttrs: false, props: ['variant', 'disabled', 'type', 'size'], setup: (p, { slots, attrs }) => () => h('button', { ...attrs, type: p.type || 'button', disabled: p.disabled }, slots.default?.()) };
const Field = { props: ['label', 'hint', 'error'], setup: (p, { slots }) => () => h('label', {}, [p.label, slots.control?.({ id: 'f', describedBy: 'g' }), p.hint]) };
const Frame = { setup: (_, { slots }) => () => h('div', {}, [slots.intro?.(), slots.default?.()]) };
const nothing = { default: { render: () => null } };

async function open(path, props, answer = { ok: true, body: {} }) {
    const calls = [];
    const post = async (url, init) => { calls.push([url, init?.method || 'GET', JSON.parse(init?.body || 'null')]); return { ok: answer.ok, json: async () => answer.body }; };
    const loader = createLoader({
        stubs: {
            '@/composables/useSetupSubmit': { useSetupSubmit: () => ({ busy: { value: false }, error: { value: '' }, errors: { value: {} }, send: () => {} }) },
            '@/Components/Node/NodeFrame.vue': { default: Frame }, '@/Components/Ui/Btn.vue': { default: Btn }, '@/Components/Ui/Field.vue': { default: Field },
            '@/Components/Ui/Icon.vue': nothing, '@/Components/Ui/RadioGroup.vue': nothing, '@/Components/Reach/ReachCheckStep.vue': nothing, '@/Components/Flows/FlowStart.vue': nothing,
            '@/Components/Wizard/CopyValue.vue': { default: { props: ['label', 'value'], setup: p => () => h('div', { 'data-copy': p.value }, [p.label]) } },
            '@/Components/Wizard/SecretInput.vue': { default: { props: ['id', 'modelValue'], emits: ['update:modelValue'], setup: (p, { emit }) => () => h('input', { id: p.id, 'data-secret': '', value: p.modelValue, onInput: v => emit('update:modelValue', v) }) } },
            '@/lib/csrf': { csrfFetch: post },
        },
        globals: { fetch: post },
    });
    const sent = [];
    const m = mount(await loader.load(path), { ...props, onAct: (data, done) => sent.push([JSON.parse(JSON.stringify(data)), done]) });
    await settle(4);
    assert.deepEqual(m.errors, []);
    const button = words => m.find(n => n.tag === 'button' && textIn(n).includes(words))[0];
    return { m, calls, sent, button, submit: way => m.find(n => n.props?.['data-way'] === way)[0].children.find(n => n.tag === 'form').props.onSubmit({ preventDefault() {} }), part: way => m.find(n => n.props?.['data-way'] === way)[0] };
}

const LINE = 'resources/js/Components/Mail/MailLine.vue';
const line = (over = {}) => ({ line: { ready: true, kind: 'own', advice: 'unknown', test: null, paths: [], boxes: [{ id: 'b1', name: 'Cedar', tunnel: false }], service: null, host: 'elm.example.net', ports: { path: 2465, service: 2525 }, ...over } });

test('the port test is one press, and a closed line opens the way through a linked box', async () => {
    const first = await open(LINE, line());
    assert.ok(first.m.text().includes(en('mln_untested')));
    assert.ok(!first.part('box').props.open);
    first.button(en('mln_test')).props.onClick();
    assert.deepEqual(first.sent, [[{ action: 'test' }, en('mln_tested')]]);

    const closed = await open(LINE, line({ advice: 'path', test: { at: '2026-12-24T10:00:00Z', out: false, in: false, words: ['Port 25 out is closed.', 'Nobody outside reaches port 25.', 'Use another way.'] } }));
    const text = closed.m.text();
    for (const w of [en('mln_out_no'), en('mln_in_no'), 'Port 25 out is closed.', 'Use another way.']) assert.ok(text.includes(w), w);
    assert.ok(closed.part('box').props.open === true || closed.part('box').props.open === '');
    closed.submit('box');
    assert.deepEqual(closed.sent[0][0], { action: 'ask', box: 'b1', way: 'tls', host: 'elm.example.net' });
    closed.submit('service');
    assert.equal(closed.sent[1][0].action, 'service');
    closed.submit('carry');
    assert.deepEqual(closed.sent[2][0], { action: 'offer', box: 'b1' });

    // Two boxes with a tunnel use it, and no outside address goes along.
    const tunnel = await open(LINE, line({ boxes: [{ id: 'b1', name: 'Cedar', tunnel: true }] }));
    tunnel.submit('box');
    assert.deepEqual(tunnel.sent[0][0], { action: 'ask', box: 'b1', way: 'tunnel', host: '' });
});

test('a path in use names the box and can be ended, and no second way is offered beside it', async () => {
    const p = await open(LINE, line({ kind: 'box', paths: [{ id: 'p1', role: 'client', status: 'active', way: 'tls', box: 'Cedar', domains: ['elm.example.net'], note: null }] }));
    assert.ok(p.m.text().includes(en('mln_kind_box').replace('{box}', 'Cedar')) && p.m.text().includes(en('mln_path_active')));
    for (const way of ['box', 'service', 'carry']) assert.equal(p.part(way), undefined, way);
    const end = p.button(en('mln_end'));
    assert.equal(end.props['aria-label'], en('mln_end_name').replace('{name}', 'Cedar'));
    end.props.onClick();
    assert.deepEqual(p.sent[0][0], { action: 'end', id: 'p1' });
});

const NAMES = 'resources/js/Pages/Node/LocalNames.vue';
const entry = { name: 'elm.example.net', host: 'elm', parent: 'example.net', ip: '192.168.1.10', note: 'This box', about: 'box' };
const names = { can_manage: true, name: 'elm.example.net', home_address: '192.168.1.10', entries: [entry], lines: 'server:\nlocal-data: "x"', unknown: [{ label: 'Far', name: 'far.example.net' }], last_check: null };

test('the entries for the firewall are ready to copy, and the test says each result in words', async () => {
    const p = await open(NAMES, names, { ok: true, body: { ...names, last_check: { at: '2026-12-24T10:00:00Z', ok: false, names: [{ name: 'elm.example.net', dns: 'home', box: null }, { name: 'cedar.example.net', dns: 'home', box: false }, { name: 'oak.example.net', dns: 'other', box: null }] } } });
    const copies = p.m.find(n => n.props?.['data-copy'] !== undefined).map(n => n.props['data-copy']);
    assert.deepEqual(copies, ['elm', 'example.net', '192.168.1.10', 'This box', names.lines]);
    assert.ok(p.m.text().includes('far.example.net'));
    p.button(en('lcn_test')).props.onClick();
    await settle(4);
    assert.deepEqual(p.calls.map(c => c.slice(0, 2)), [['/node/local-names/check', 'POST']]);
    for (const k of ['lcn_not_good', 'lcn_dns_home', 'lcn_dns_silent', 'lcn_dns_other']) assert.ok(p.m.text().includes(en(k)), k);
});

test('a person who is not the owner reads the steps and sees no entry', async () => {
    const p = await open(NAMES, { can_manage: false });
    assert.ok(p.m.text().includes(en('lcn_operator_only')) && p.m.text().includes(en('lcn_step_open')));
    assert.equal(p.m.find(n => n.props?.['data-copy'] !== undefined).length, 0);
    assert.equal(p.button(en('lcn_test')), undefined);
});

test('the tunnel form sends the key one time and empties the field before the answer comes', async () => {
    const base = { ready: true, can_manage: true, method: 'none', host: null, token_stored: false, last_check: null, service_url: 'http://nginx:80', check_path: '/reach-check', token_file: 'x',
        commands: { write: '', start: '', logs: '', stop: '', remove: '' }, tunnel: { state: 'unknown', waiting: null, silent: false, lines: [], reported_at: null }, stated_address: null, network_check: null, key_domains: ['example.net'] };
    const p = await open('resources/js/Pages/Node/Reach.vue', base, { ok: true, body: { ...base, method: 'tunnel', host: 'home.example.net', token_stored: true, said: 'The tunnel is made.' } });
    const maker = p.m.find(n => n.props?.['data-tunnel-maker'] !== undefined)[0];
    assert.ok(textIn(maker).includes('example.net'), 'the domain a stored key covers is named');
    const all = n => [n, ...(n.children || []).flatMap(all)];
    const secret = () => all(maker).find(n => n.props?.['data-secret'] !== undefined);
    secret().props.onInput('placeholder-key');
    await settle(2);
    assert.equal(secret().props.value, 'placeholder-key');
    all(maker).find(n => n.tag === 'form').props.onSubmit({ preventDefault() {} });
    assert.equal(p.calls.length, 1);
    assert.deepEqual([p.calls[0][0], p.calls[0][1], p.calls[0][2].key], ['/node/reach/make', 'POST', 'placeholder-key']);
    await settle(4);
    assert.equal(secret().props.value, '');
    assert.ok(p.m.text().includes('The tunnel is made.') && !p.m.text().includes('placeholder-key'));
});
