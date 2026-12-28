// node --experimental-vm-modules --test tests/js/flowHandover.test.mjs
// The first start goes on, on a phone: the code in the address, who shows it, and when a new one is asked.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { codeOf, createOffer, offersPhone } from '../../resources/js/flows/handover.js';
import { createRunClient } from '../../resources/js/flows/runClient.js';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

const EN = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_flow.json', import.meta.url), 'utf8'));

test('the code of an address', () => {
    assert.equal(codeOf('#K7QF2M9P'), 'K7QF2M9P');
    assert.equal(codeOf('#k7qf-2m9p'), 'K7QF2M9P');
    assert.equal(codeOf('#k7qf%202m9p'), 'K7QF2M9P');
    for (const none of ['', '#', '#fs-h', '#K7QF2M9', undefined, '#%']) assert.equal(codeOf(none), null, String(none));
});

test('a phone and a car show no code; the own screen of the box always does', () => {
    assert.equal(offersPhone('desktop', '192.168.1.20'), true);
    assert.equal(offersPhone('tv', '192.168.1.20'), true);
    assert.equal(offersPhone('phone', '192.168.1.20'), false);
    assert.equal(offersPhone('car', '192.168.1.20'), false);
    assert.equal(offersPhone('phone', 'localhost'), true);
});

test('a new code comes one minute before the old one ends; a failure keeps a code that still works', async () => {
    let now = 0, asked = 0;
    const shown = [], answers = [{ url: 'a', seconds: 600 }, new Error('off'), new Error('off'), { url: null, seconds: null }];
    const offer = createOffer({ now: () => now, onUrl: (u) => shown.push(u), ask: async () => { asked++; const a = answers.shift(); if (a instanceof Error) throw a; return a; } });
    await offer.check();
    now = 539000; await offer.check();
    assert.equal(asked, 1);
    now = 540000; await offer.check();
    assert.deepEqual([asked, shown], [2, ['a']]);
    now = 600000; await offer.check();
    assert.deepEqual([asked, shown], [3, ['a', null]], 'an ended code leaves the screen');
    now = 615000; await offer.check();
    now = 674000; await offer.check();
    assert.equal(asked, 4);
});

test('a run on another device tells the page', async () => {
    let held = 0;
    const c = createRunClient({ flow: 'first-start', onHeld: () => { held++; }, fetcher: async () => ({ ok: false, status: 423, json: async () => ({ message: 'other' }) }) });
    await assert.rejects(c.state(), /other/);
    assert.equal(held, 1);
});

async function heldPage(props, { hash = '', reply }) {
    const seen = [], went = [];
    let tick = null;
    const loader = createLoader({
        stubs: {
            '@inertiajs/vue3': { Head: { render: () => null } },
            '@/lib/csrf.js': { csrfFetch: async (url, o) => { seen.push(o.method + ' ' + url.split('?')[0] + (o.body ? ' ' + o.body : '')); const [status, body] = reply(url); return { ok: status < 400, status, json: async () => body || {} }; } },
        },
        globals: {
            document: { documentElement: { classList: { add() {}, remove() {} } }, visibilityState: 'visible' },
            window: { location: { hash, pathname: '/first-start', reload: () => went.push('reload'), assign: (to) => went.push(to) }, history: { state: null, replaceState: (s, x, to) => went.push('strip ' + to) } },
            setInterval: (fn) => { tick = fn; return 1; }, clearInterval() {},
        },
    });
    const m = mount(await loader.load('resources/js/Pages/Flows/Held.vue'), props);
    await settle(10);
    return { m, seen, went, tick: async () => { await tick(); await settle(10); } };
}

test('the screen of the box says that the phone goes on, and has one button to go on here', async () => {
    let status = 423;
    const p = await heldPage({ go_on_here: true }, { reply: (url) => (url.includes('/back') ? [200] : [status]) });
    assert.ok(p.m.text().includes(EN.held_phone_title) && !p.m.text().includes(EN.held_lede));
    await p.tick();
    assert.deepEqual(p.went, [], 'the phone still has it');
    status = 403;
    await p.tick();
    assert.deepEqual(p.went, ['/pair'], 'the phone made the account: this screen signs in');
    const buttons = p.m.find((n) => n.tag === 'button');
    assert.equal(buttons.length, 1);
    await buttons[0].props.onClick({});
    await settle(10);
    assert.equal(p.seen.at(-1), 'POST /api/flows/first-start/handover/back');
    assert.equal(p.went.at(-1), 'reload');
});

test('a phone with the code takes the run and opens it; a refused code says why', async () => {
    const ok = await heldPage({}, { hash: '#K7QF2M9P', reply: () => [200] });
    assert.deepEqual(ok.seen, ['POST /api/flows/first-start/handover/take {"code":"K7QF2M9P"}']);
    assert.deepEqual(ok.went, ['strip /first-start', 'reload']);
    const no = await heldPage({}, { hash: '#K7QF2M9P', reply: () => [422, { message: 'This code does not work any more.' }] });
    assert.deepEqual(no.went, ['strip /first-start']);
    assert.ok(no.m.text().includes('This code does not work any more.'));
});

test('the first screens show the code with the address as text, and no control', async () => {
    const url = 'http://192.168.1.20:8080/first-start#K7QF2M9P';
    const load = async (flow) => {
        const loader = createLoader({ globals: { TextEncoder, window: { location: { hostname: 'localhost' } }, document: { documentElement: { dataset: {} } }, navigator: {} } });
        const m = mount(await loader.load('resources/js/Components/FirstStart/PhoneHere.vue'), { flow });
        await settle(10);
        return m;
    };
    const m = await load({ signedIn: false, offerPhone: async () => ({ url, seconds: 600 }) });
    assert.ok(m.text().includes(url));
    const code = m.find((n) => n.tag === 'svg');
    assert.equal(code.length, 1);
    assert.equal(code[0].props['aria-label'], 'QR code to go on with the setup on your phone');
    assert.equal(m.find((n) => ['button', 'a', 'input'].includes(n.tag)).length, 0);
    m.unmount();
    for (const none of [{ signedIn: false, offerPhone: async () => ({ url: null }) }, { signedIn: false, offerPhone: null }, { signedIn: true, offerPhone: async () => ({ url, seconds: 600 }) }]) {
        const e = await load(none);
        assert.equal(e.text().trim(), '');
        e.unmount();
    }
    for (const step of ['TapToBegin', 'Language']) {
        assert.match(readFileSync(new URL(`../../resources/js/Pages/FirstStart/steps/${step}.vue`, import.meta.url), 'utf8'), /<PhoneHere :flow="props\.flow" \/>/);
    }
});
