// node --experimental-vm-modules --test tests/js/boxControl.test.mjs
//
// Remote login and sound of the box (Components/Box, useBoxControl), mounted with the answers of
// /api/box-control: one tap shows the ssh line and the password, and the sound controls send one choice each.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { encode, toSvgPath } from '../../resources/js/lib/qrCode.js';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const CAT = englishCatalogue();
const en = (k) => CAT['c_personal.bxc_' + k];
const read = (p) => readFileSync(new URL('../../' + p, import.meta.url), 'utf8');
const KEY = '-----BEGIN OPENSSH PRIVATE KEY-----\n' + ('A'.repeat(70) + '\n').repeat(4) + 'A'.repeat(48) + '\n-----END OPENSSH PRIVATE KEY-----\n';
const textIn = (n) => (n.type === 'text' ? n.text : (n.children || []).map(textIn).join(' '));
const LOGIN = { available: true, on: false, has_password: false, has_key: false, account: 'statecraft', addresses: ['192.168.1.20'], port: 22 };
const SOUND = { available: true, sinks: [{ name: 'card|hdmi', label: 'HDMI', default: true }, { name: 'card|plug', label: 'Headphones', default: false }], volume: 60, mute: false };
const state = (over = {}) => ({ helper: 'on', asked: false, wanted: {}, remote_login: LOGIN, sound: SOUND, ...over });

async function open(first, { status = 200, answer = null, flow = { mode: 'real' }, only = null } = {}) {
    const sent = [];
    const listens = [];
    const sounds = [];
    const net = { now: first, answer };
    const reply = (body, code = 200) => ({ ok: code < 400, status: code, json: async () => JSON.parse(JSON.stringify(body)) });
    const post = async (url, init) => { const d = JSON.parse(init.body); if (url.endsWith('/listen')) { listens.push(d.open); return reply(net.now); } sent.push([url, d]); const a = net.answer(d); return reply(a.body, a.status); };
    const loader = createLoader({
        stubs: {
            '@/lib/csrf.js': { csrfFetch: post, csrfHeaders: () => ({}) },
            '@/firstStart/sound.js': { unlockAudio: () => sounds.push('unlock'), chime: () => sounds.push('chime') },
        },
        globals: { TextEncoder, fetch: async () => reply(net.now, status), setTimeout: () => ({}), clearTimeout: () => {}, setInterval: () => ({}), clearInterval: () => {}, document: { documentElement: { dataset: {} } }, navigator: {} },
    });
    const m = mount(await loader.load('resources/js/Components/FirstStart/BoxSetupHelp.vue'), { flow, only });
    await settle(8);
    const button = (words) => m.find((n) => n.tag === 'button' && textIn(n).includes(words))[0];
    const press = async (b) => { b.props.onClick({ preventDefault() {} }); await settle(8); };
    const has = (a) => m.find((n) => n.props?.[a] !== undefined);
    return { m, sent, listens, sounds, net, button, press, has };
}
const switchOf = (p, words) => p.m.find((n) => n.props?.role === 'switch' && textIn(n).includes(words))[0];

test('one tap turns remote login on and shows the ssh line and the password', async () => {
    const p = await open(state(), { answer: () => ({ body: { ...state({ asked: true, wanted: { remote_login: { on: true } } }), password: 'abcde-fghjk-mnpqr-stuvw', private_key: KEY } }) });
    assert.equal(p.m.find((n) => n.tag === 'input').length, 0, 'the controls are closed at first');
    await p.press(p.button(en('login_title')));
    assert.equal(p.has('data-login-info').length, 0);
    await p.press(switchOf(p, en('login_title')));
    assert.deepEqual(p.sent, [['/api/box-control/remote-login', { on: true }]]);
    assert.equal(textIn(p.has('data-ssh')[0]).trim(), 'ssh statecraft@192.168.1.20');
    assert.equal(textIn(p.has('data-password')[0]).trim(), 'abcde-fghjk-mnpqr-stuvw');
    // The QR code holds exactly this text. The key as text shows only when the person asks for it.
    const text = `Remote login\nssh statecraft@192.168.1.20 -p 22\nPassword: abcde-fghjk-mnpqr-stuvw\nLogin key:\n${KEY.trim()}`;
    const code = encode(text);
    assert.ok(code.version <= 20, 'version ' + code.version);
    const svg = p.m.find((n) => n.tag === 'svg' && n.props?.['aria-label'] === en('qr_title'))[0];
    assert.equal(p.m.find((n) => n.tag === 'path' && n.props?.d === toSvgPath(code.modules, 4)).length, 1);
    assert.ok(parseFloat(svg.props.style.inlineSize) * 16 >= 300);
    assert.ok(!p.m.text().includes('PRIVATE KEY'));
    await p.press(p.button(en('key_show')));
    assert.equal(textIn(p.has('data-key')[0]).trim(), KEY.trim());
    assert.ok(p.m.text().includes(en('waiting')) && p.m.text().includes(en('password_new')));
    assert.deepEqual(p.m.errors, []);
    p.net.answer = () => ({ body: { ...state({ remote_login: { ...LOGIN, on: true } }), password: 'zzzzz-yyyyy-xxxxx-wwwww' } });
    await p.press(p.button(en('password_new')));
    assert.equal(textIn(p.has('data-password')[0]).trim(), 'zzzzz-yyyyy-xxxxx-wwwww');
    p.net.answer = () => ({ body: state() });
    await p.press(switchOf(p, en('login_title')));
    assert.deepEqual(p.sent[2][1], { on: false });
    assert.equal(p.has('data-password').length + p.has('data-login-qr').length + p.has('data-key').length, 0);
    p.m.unmount();
});

test('a box with remote login on shows the line with its port, and no old password', async () => {
    const p = await open(state({ remote_login: { ...LOGIN, on: true, port: 2222 } }));
    await p.press(p.button(en('login_title')));
    assert.equal(textIn(p.has('data-ssh')[0]).trim(), 'ssh -p 2222 statecraft@192.168.1.20');
    assert.equal(p.has('data-password').length, 0);
    assert.ok(p.m.text().includes(en('password_gone')));
    p.m.unmount();
});

test('an own password goes with the choice, in a field that is no password field, and a refusal shows', async () => {
    const p = await open(state(), { answer: () => ({ status: 422, body: { message: 'x', errors: { password: ['Type another one.'] } } }) });
    await p.press(p.button(en('login_title')));
    await p.press(p.button(en('own')));
    const field = p.m.find((n) => n.tag === 'input')[0];
    assert.equal(field.props.type, 'text');
    assert.match(field.props.class, /is-hidden/);
    field.props['onUpdate:modelValue']('my own words');
    await settle(4);
    p.m.find((n) => n.tag === 'form')[0].props.onSubmit({ preventDefault() {}, stopPropagation() {} });
    await settle(8);
    assert.deepEqual(p.sent, [['/api/box-control/remote-login', { on: true, password: 'my own words' }]]);
    assert.ok(p.m.text().includes('Type another one.'));
    assert.equal(p.has('data-password').length, 0);
    p.m.unmount();
});

test('the sound part: test sound, output, volume and mute', async () => {
    const p = await open(state(), { only: 'sound', answer: (d) => ({ body: state({ asked: true, wanted: { sound: d } }) }) });
    assert.equal(p.has('data-box-help').length, 1);
    await p.press(p.button(en('no_sound')));
    await p.press(p.button(en('test')));
    assert.deepEqual(p.sounds, ['unlock', 'chime']);
    const radios = p.m.find((n) => n.props?.role === 'radio');
    assert.deepEqual(radios.map((r) => r.props['aria-checked']), ['true', 'false']);
    await p.press(radios[1]);
    assert.deepEqual(p.m.find((n) => n.props?.role === 'radio').map((r) => r.props['aria-checked']), ['false', 'true']);
    await p.press(p.m.find((n) => n.props?.['aria-label'] === en('louder'))[0]);
    assert.ok(textIn(p.has('data-volume')[0]).includes('70'));
    await p.press(switchOf(p, en('mute')));
    assert.deepEqual(p.sent.map(([, d]) => d), [{ sink: 'card|plug' }, { volume: 70 }, { mute: true }]);
    assert.deepEqual(p.m.errors, []);
    p.m.unmount();
});

test('with no helper the page says so and sends nothing; a device that may not sees nothing', async () => {
    const none = { helper: 'none', asked: false, wanted: {}, remote_login: { ...LOGIN, available: false }, sound: { available: false, sinks: [], volume: null, mute: null } };
    const p = await open(none);
    await p.press(p.button(en('login_title')));
    assert.ok(p.m.text().includes(en('helper_none')));
    await p.press(switchOf(p, en('login_title')));
    await p.press(p.button(en('no_sound')));
    assert.ok(p.m.text().includes(en('helper_none')));
    await p.press(p.m.find((n) => n.props?.['aria-label'] === en('louder'))[0]);
    assert.deepEqual(p.sent, []);
    p.m.unmount();
    for (const status of [403, 423]) {
        const r = await open({ message: 'no' }, { status });
        assert.equal(r.has('data-box-help').length, 0);
        r.m.unmount();
    }
    const practice = await open(state(), { flow: { mode: 'practice' } });
    assert.equal(practice.has('data-box-help').length, 0);
    practice.m.unmount();
});

test('the controls are on the first screen and on the sound screen, and Enter works them there', () => {
    for (const step of ['TapToBegin', 'Welcome']) assert.match(read(`resources/js/Pages/FirstStart/steps/${step}.vue`), /<BoxSetupHelp :flow="props\.flow" \/>/);
    assert.match(read('resources/js/Pages/FirstStart/steps/SoundsAndWords.vue'), /<BoxSetupHelp :flow="props\.flow" only="sound" \/>/);
    assert.match(read('resources/js/Pages/Flows/Run.vue'), /closest\?\.\('\.fs-sound, \[data-fs-own-keys\]'\)/);
    assert.match(read('resources/js/Pages/Flows/Run.vue'), /forgetPassword\(\)/);
    for (const f of ['Components/Box/BoxRemoteLogin.vue', 'composables/useBoxControl.js', 'Pages/Node/Controls.vue']) assert.doesNotMatch(read('resources/js/' + f), /localStorage|sessionStorage|console\./);
});

test('a computer at home asks, its name and number show, and one press lets it in', async () => {
    const knock = { id: '0b5b2c1e-1111-4222-8333-444455556666', name: 'desk-pc', number: '012345' };
    const p = await open({ ...state(), knock }, { answer: () => ({ body: { ...state({ asked: true, wanted: { remote_login: { on: true } } }), knock: null } }) });
    assert.deepEqual(p.listens, [], 'the box does not listen while the panel is closed');
    await p.press(p.button(en('login_title')));
    assert.deepEqual(p.listens, [true]);
    assert.ok(textIn(p.has('data-login-door')[0]).includes('desk-pc'));
    assert.equal(textIn(p.has('data-knock-number')[0]).trim(), '012 345');
    await p.press(p.has('data-let-in')[0]);
    assert.deepEqual(p.sent, [['/api/box-control/let-in', { id: knock.id, yes: true }]]);
    assert.equal(p.has('data-let-in').length, 0);
    assert.equal(p.has('data-password').length, 0, 'no password shows');
    await p.press(p.button(en('login_title')));
    assert.deepEqual(p.listens, [true, false], 'the closed panel ends it');
});
