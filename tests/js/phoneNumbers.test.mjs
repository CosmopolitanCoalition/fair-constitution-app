// node --experimental-vm-modules --test tests/js/phoneNumbers.test.mjs
//
// W-0622: the phone numbers part of the page People outside the mesh. A number is checked and
// connected from the page, and the page shows what Twilio said. The request goes to a stand-in.
import assert from 'node:assert/strict';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

const number = (extra = {}) => ({ id: 'n1', label: 'Home line', number: '+15005550006', ready: true, enabled: true, reachable: true,
    credential: 'Phone key', account: 'AC…0001', ring: [], rules: [], greeting: '', hooks: { sms: 's', voice: 'v', status: 't' }, ...extra });

async function page(n, answer) {
    const asked = [];
    const csrfFetch = async (url, options) => { asked.push([options.method, url]); return { ok: true, json: async () => answer }; };
    const loader = createLoader({ stubs: { '@/lib/csrf': { csrfFetch } } });
    const view = mount(await loader.load('resources/js/Components/Outside/PhoneNumbers.vue'), { phone: { numbers: [n], calls: [], credentials: [], actions: ['devices'] } });
    await settle();
    const button = (path) => view.find((el) => el.tag === 'button' && el.children.some(function has(c) { return c.text?.trim() === path || c.children.some(has); }))[0];
    return { view, asked, button };
}

test('Check asks Twilio and the page shows its answer and the state of each address', async () => {
    const { view, asked, button } = await page(number(), { provider: { message: 'The number is there.', set: { sms: true, voice: false, status: true } } });
    button('Check this number at Twilio').props.onClick();
    await settle();
    assert.deepEqual(asked, [['POST', '/outside/phone/numbers/n1/check']]);
    assert.match(view.text(), /The number is there\./);
    assert.deepEqual(view.errors, []);
    assert.doesNotMatch(view.text(), /c_personal\./, 'no raw key');
});

test('Connect writes the addresses, and stays off while Twilio cannot reach the box', async () => {
    const on = await page(number(), { provider: { message: 'Set.', set: null } });
    on.button('Send its calls and texts to this box').props.onClick();
    await settle();
    assert.deepEqual(on.asked, [['POST', '/outside/phone/numbers/n1/connect']]);
    const off = await page(number({ reachable: false }), {});
    assert.equal(off.button('Send its calls and texts to this box').props.disabled, true);
    assert.equal(off.view.find((el) => el.tag === 'a' && el.props.href === '/flows/reach-box').length, 1);
});
