// node --experimental-vm-modules --test tests/js/connectionOffers.test.mjs
//
// Work row W-1108: the list of connections a page offers.
//   - the helpers: a few connections of a group show first, the address of a guide keeps the way back
//     and is a path of this box only, "later" sends a day only with the word for a day;
//   - the component, mounted: the groups, the three answers, the code for the phone, and the screen
//     going on by itself when the box says the connection is saved;
//   - the pages: the first start and the place in Settings draw the same component; no key field, no
//     raw text, and every word is in the English word list c_connlist.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import {
    PHONE_POLL_SECONDS, STATE_CHIPS, WHENS, groupCounts, guideHref, hiddenCount, laterBody, opensAtStart, ownerQuery, phoneNext, shownItems, today,
} from '../../resources/js/lib/connectionOffers.js';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const WORDS = JSON.parse(read('resources/js/i18n/locales/en/c_connlist.json'));
const item = (id, state = 'open', first = true, more = {}) => ({ id, name: id.toUpperCase(), does: 'Does ' + id + '.', state, remind_at: null, href: `/connections/services/${id}/setup`, first, ...more });
const LIST = () => ({
    owner: { type: 'user', id: 'u1', label: 'Ann' },
    groups: [
        { id: 'accounts', items: [item('google'), item('microsoft', 'open', false), item('mail_imap', 'open', false)] },
        { id: 'messages', items: [item('telegram', 'later', true, { remind_at: '2027-02-02T09:00:00+00:00' }), item('texts', 'no')] },
        { id: 'home', items: [item('hue', 'open', false)] },
    ],
    counts: { connected: 0, later: 1, no: 1, open: 4 },
});

test('a group shows a few connections first and one button shows the rest', () => {
    const g = LIST().groups[0];
    assert.deepEqual(shownItems(g).map((i) => i.id), ['google']);
    assert.deepEqual(shownItems(g, true).map((i) => i.id), ['google', 'microsoft', 'mail_imap']);
    assert.equal(hiddenCount(g), 2);
    assert.deepEqual(groupCounts(LIST().groups[1]), { connected: 0, later: 1, no: 1, open: 0, all: 2 });
    assert.equal(opensAtStart(LIST().groups[0], 0), true, 'the first group stands open');
    assert.equal(opensAtStart(LIST().groups[1], 1), true, 'a group with an answer stands open');
    assert.equal(opensAtStart(LIST().groups[2], 2), false, 'the other groups wait closed: not sixty at once');
    assert.deepEqual(shownItems(null), []);
});

test('the address of a guide keeps the way back and is a path of this box only', () => {
    assert.equal(guideHref('/connections/services/hue/setup', 'first-start'), '/connections/services/hue/setup?from=first-start');
    assert.equal(guideHref('/connections/services/x/setup?owner=organization&id=1', 'first-start'), '/connections/services/x/setup?owner=organization&id=1&from=first-start');
    assert.equal(guideHref('/connections/setup/mail_imap?from=first-start', 'first-start'), '/connections/setup/mail_imap?from=first-start', 'the way back is added one time');
    assert.equal(guideHref('/connections/setup/mail_imap'), '/connections/setup/mail_imap');
    for (const bad of ['https://example.test/x', '//example.test/x', 'javascript:alert(1)', '', null, undefined, 7]) assert.equal(guideHref(bad, 'first-start'), null, String(bad));
});

test('later sends a word, and a day only with the word for a day', () => {
    assert.deepEqual(WHENS, ['tonight', 'tomorrow', 'weekend', 'week', 'date']);
    assert.deepEqual(laterBody('tonight'), { choice: 'later', when: 'tonight' });
    assert.deepEqual(laterBody('week', '2027-02-10'), { choice: 'later', when: 'week' });
    assert.deepEqual(laterBody('date', '2027-02-10'), { choice: 'later', when: 'date', date: '2027-02-10' });
    assert.equal(laterBody('date', ''), null);
    assert.equal(laterBody('date', '10 February'), null);
    assert.equal(laterBody('soon'), null);
    assert.equal(today(new Date(2027, 1, 3)), '2027-02-03');
    assert.deepEqual(ownerQuery({ type: 'user', id: 'u1' }), {});
    assert.deepEqual(ownerQuery({ type: 'organization', id: 'o1' }), { owner: 'organization', id: 'o1' });
});

test('the screen goes on when the connection is saved, and asks for a new code when the link is too old', () => {
    assert.equal(phoneNext({ opened: false, connected: false, expired: false }), 'wait');
    assert.equal(phoneNext({ opened: true, connected: false, expired: false }), 'wait');
    assert.equal(phoneNext({ opened: true, connected: true, expired: false }), 'done');
    assert.equal(phoneNext({ opened: false, connected: false, expired: true }), 'expired');
    assert.equal(phoneNext(null), 'wait');
    assert.ok(PHONE_POLL_SECONDS >= 2 && PHONE_POLL_SECONDS <= 10, 'the box is asked every few seconds');
});

test('every state has a word and a chip, and every group and every word for later has a name', () => {
    for (const state of Object.keys(STATE_CHIPS)) assert.ok(WORDS['state_' + state], state);
    for (const g of ['accounts', 'assistant', 'messages', 'social', 'home', 'money', 'web']) assert.ok(WORDS['group_' + g], g);
    for (const when of WHENS.filter((x) => x !== 'date')) assert.ok(WORDS['when_' + when], when);
    for (const state of ['ask', 'open', 'done', 'used', 'over', 'left']) assert.ok(WORDS['ps_' + state + '_title'] && WORDS['ps_' + state + '_body'], 'the phone page: ' + state);
    // The groups of the server and of the word list are the same.
    const php = read('app/Services/Integrations/ConnectionList.php');
    const groups = php.match(/public const GROUPS = \[([^\]]+)\]/)[1].match(/'([a-z]+)'/g).map((x) => x.slice(1, -1));
    assert.deepEqual(groups.filter((g) => !WORDS['group_' + g]), []);
    const whens = read('app/Services/Integrations/ConnectionChoices.php').match(/public const WHENS = \[([^\]]+)\]/)[1].match(/'([a-z]+)'/g).map((x) => x.slice(1, -1));
    assert.deepEqual(whens, WHENS, 'the page and the box take the same words for later');
});

/* The component, mounted in the bare vm. The box is a small stand-in that keeps what was asked. */
function box(list) {
    const calls = [];
    let phoneState = { opened: false, connected: false, expired: false };
    const reply = (body, ok = true) => ({ ok, status: ok ? 200 : 422, json: async () => structuredClone(body) });
    const csrfFetch = async (url, opts = {}) => {
        const method = opts.method || 'GET';
        const body = opts.body ? JSON.parse(opts.body) : null;
        calls.push({ url, method, body });
        if (url.startsWith('/connections/offer/data')) return reply({ list });
        if (url.startsWith('/connections/offer/') && method === 'PUT') {
            const id = url.split('/').pop();
            for (const g of list.groups) for (const i of g.items) if (i.id === id) Object.assign(i, { state: body.choice === 'clear' ? 'open' : body.choice, remind_at: body.choice === 'later' ? '2027-02-02T09:00:00+00:00' : null, first: true });
            return reply({ ok: true, message: 'Kept.', list });
        }
        if (url === '/connections/phone' && method === 'POST') return reply({ id: 'step-1', url: 'https://box.test/phone-step/' + 'a'.repeat(48), expires_in: 600, note: null });
        if (url === '/connections/phone/step-1' && method === 'GET') return reply(phoneState);
        return reply({ ok: true });
    };
    return { calls, csrfFetch, phone: (s) => { phoneState = s; } };
}
const ticks = [];
const GLOBALS = {
    document: { visibilityState: 'visible', addEventListener() {}, removeEventListener() {}, getElementById: () => null },
    navigator: { clipboard: { writeText: async () => {} } },
    setInterval: (fn) => { ticks.push(fn); return ticks.length; },
    clearInterval: (id) => { ticks[id - 1] = null; },
    URLSearchParams, structuredClone, TextEncoder,
};
async function mounted(list, props = {}, globals = {}) {
    const b = box(list);
    const loader = createLoader({ stubs: { '@/lib/csrf': { csrfFetch: b.csrfFetch } }, globals: { ...GLOBALS, ...globals } });
    const Offers = await loader.load('resources/js/Components/Connect/ConnectionOffers.vue');
    const m = mount(Offers, { list, owners: [list.owner], ...props });
    await settle();
    return { m, b };
}
const press = async (node) => { await node.props.onClick?.({ target: node, currentTarget: node }); await settle(10); };
const label = (m, text) => m.find((n) => n.props['aria-label'] === text)[0];
const rowOf = (m, id) => m.find((n) => n.props['data-service'] === id)[0];

test('the list draws in groups, with the three answers and the phone on every open connection', async () => {
    const { m } = await mounted(LIST(), { from: 'first-start' });
    assert.deepEqual(m.errors, []);
    const text = m.text();
    for (const g of ['accounts', 'messages', 'home']) assert.ok(text.includes(WORDS['group_' + g]), g);
    assert.ok(rowOf(m, 'google'), 'a first connection shows');
    assert.equal(rowOf(m, 'microsoft'), undefined, 'the rest of the group waits behind its button');
    assert.ok(text.includes(WORDS.more.replace('{n}', '2')));
    assert.equal(label(m, 'Connect GOOGLE now').props.href, '/connections/services/google/setup?from=first-start');
    for (const name of ['Connect GOOGLE on my phone', 'Remind me later about GOOGLE', 'Do not offer GOOGLE']) assert.ok(label(m, name), name);
    // What is put off says when the reminder comes; what is refused can be offered again.
    assert.ok(text.includes(WORDS.state_later) && text.includes('2027-02-02T09:00:00+00:00'));
    assert.ok(label(m, 'Change the time of the reminder about TELEGRAM'));
    assert.ok(label(m, 'Offer TEXTS again'));
    assert.equal(label(m, 'Connect TEXTS now'), undefined, 'a refused connection is not pushed');
    // No field for a key anywhere in the list.
    assert.deepEqual(m.find((n) => n.tag === 'input' && ['password', 'text'].includes(n.props.type)), []);

    await press(m.find((n) => n.tag === 'button' && n.props['aria-expanded'] === false && n.parent.props.class?.includes('cnl-more'))[0]);
    assert.ok(rowOf(m, 'microsoft') && rowOf(m, 'mail_imap'), 'one button shows the rest of the group');
    m.unmount();
});

test('later asks for the time and sends it; no and offer again send their answer', async () => {
    const list = LIST();
    const { m, b } = await mounted(list);
    await press(label(m, 'Remind me later about GOOGLE'));
    assert.ok(m.text().includes(WORDS.later_title.replace('{name}', 'GOOGLE')));
    for (const when of ['tonight', 'tomorrow', 'weekend', 'week']) assert.ok(m.find((n) => n.tag === 'button' && n.children[0]?.text === WORDS['when_' + when])[0], when);
    assert.ok(m.find((n) => n.tag === 'input' && n.props.type === 'date')[0], 'a day of the person');
    await press(m.find((n) => n.tag === 'button' && n.children[0]?.text === WORDS.when_tomorrow)[0]);
    assert.deepEqual(b.calls.at(-1), { url: '/connections/offer/google', method: 'PUT', body: { choice: 'later', when: 'tomorrow' } });
    assert.equal(rowOf(m, 'google').props['data-state'], 'later');
    assert.ok(!m.text().includes(WORDS.later_title.replace('{name}', 'GOOGLE')), 'the question closes after the answer');
    assert.ok(m.text().includes('Kept.'), 'the answer of the box is said');

    await press(label(m, 'Do not offer GOOGLE'));
    assert.deepEqual(b.calls.at(-1).body, { choice: 'no' });
    assert.equal(rowOf(m, 'google').props['data-state'], 'no');
    await press(label(m, 'Offer GOOGLE again'));
    assert.deepEqual(b.calls.at(-1).body, { choice: 'clear' });
    assert.equal(rowOf(m, 'google').props['data-state'], 'open');
    m.unmount();
});

test('the code for the phone shows, and the screen goes on by itself when the connection is saved', async () => {
    const list = LIST();
    const { m, b } = await mounted(list);
    await press(label(m, 'Connect GOOGLE on my phone'));
    assert.deepEqual(b.calls.at(-1), { url: '/connections/phone', method: 'POST', body: { service: 'google' } });
    assert.ok(m.find((n) => n.tag === 'svg')[0], 'the code is on the screen');
    assert.ok(m.text().includes(WORDS.phone_wait));
    const ask = ticks.filter(Boolean).at(-1);
    assert.equal(typeof ask, 'function', 'the screen asks the box again and again');

    b.phone({ opened: true, connected: false, expired: false });
    await ask(); await settle();
    assert.ok(m.text().includes(WORDS.phone_opened));

    // The key is pasted on the phone; the box says the connection is saved.
    list.groups[0].items[0].state = 'connected';
    b.phone({ opened: true, connected: true, expired: false });
    await ask(); await settle();
    assert.equal(m.find((n) => n.tag === 'svg').length, 0, 'the code leaves the screen');
    assert.equal(rowOf(m, 'google').props['data-state'], 'connected');
    assert.ok(m.text().includes(WORDS.phone_done.replace('{name}', 'GOOGLE')));
    assert.equal(ticks.filter(Boolean).length, 0, 'the asking stops');

    // A code that is taken away stops working at the box.
    await press(label(m, 'Connect MICROSOFT on my phone') || (await (async () => { await press(m.find((n) => n.parent?.props.class?.includes('cnl-more'))[0]); return label(m, 'Connect MICROSOFT on my phone'); })()));
    await press(m.find((n) => n.tag === 'button' && n.children[0]?.text === WORDS.phone_close)[0]);
    assert.deepEqual({ url: b.calls.at(-1).url, method: b.calls.at(-1).method }, { url: '/connections/phone/step-1', method: 'DELETE' });
    m.unmount();
});

test('after an answer the keyboard goes on at the same connection', async () => {
    const focused = [];
    const body = {};
    const at = (id) => ({ focus: () => focused.push(id), querySelector: () => ({ focus: () => focused.push(id + ' first') }) });
    const { m } = await mounted(LIST(), {}, { document: { ...GLOBALS.document, body, activeElement: body, getElementById: at } });
    await press(label(m, 'Do not offer GOOGLE'));
    assert.equal(focused.at(-1), 'cnl-item-google first', 'the No button is gone: the first control of the connection');
    await press(label(m, 'Remind me later about MICROSOFT') || label(m, 'Change the time of the reminder about TELEGRAM'));
    await press(m.find((n) => n.tag === 'button' && n.children[0]?.text === WORDS.cancel)[0]);
    assert.equal(focused.at(-1), 'cnl-lt-telegram', 'the button that opened the question');
    m.unmount();
});

test('a code that is too old offers a new one', async () => {
    const { m, b } = await mounted(LIST());
    await press(label(m, 'Connect GOOGLE on my phone'));
    b.phone({ opened: false, connected: false, expired: true });
    await ticks.filter(Boolean).at(-1)(); await settle();
    assert.ok(m.text().includes(WORDS.phone_expired));
    assert.equal(m.find((n) => n.tag === 'svg').length, 0);
    assert.ok(m.find((n) => n.tag === 'button' && n.children[0]?.text === WORDS.phone_new)[0]);
    m.unmount();
});

test('the first start and the place in Settings draw the same list; no raw text and no key field', () => {
    const parts = {
        list: read('resources/js/Components/Connect/ConnectionOffers.vue'),
        step: read('resources/js/Pages/FirstStart/steps/Accounts.vue'),
        page: read('resources/js/Pages/Personal/ConnectionOffer.vue'),
        phone: read('resources/js/Pages/Auth/PhoneStep.vue'),
    };
    assert.match(parts.step, /<ConnectionOffers[^>]* from="first-start"/);
    assert.match(parts.page, /<ConnectionOffers /);
    assert.match(parts.list, /import HomeQr from '@\/Pages\/Flows\/screens\/HomeQr\.vue'/, 'the code is the QR part of the flows');
    const cat = englishCatalogue();
    for (const [name, src] of Object.entries(parts)) {
        assert.doesNotMatch(src, /type="password"/, name + ': no key field is a password field');
        const template = src.slice(src.indexOf('<template>'), src.lastIndexOf('</template>'));
        // Text between tags is a {{ }} of the word list, never a written word.
        const raw = [...template.matchAll(/>([^<>{}]*[A-Za-z][^<>{}]*)</g)].map((x) => x[1].trim()).filter(Boolean);
        assert.deepEqual(raw, [], name + ': no raw text in the template');
        for (const k of src.matchAll(/t\('(c_[a-z]+\.[a-z0-9_]+)'[,)]/g)) assert.ok(k[1] in cat, name + ' uses ' + k[1]);
        // Left and right are written as start and end, so the page turns for a right-to-left language.
        assert.doesNotMatch(src.slice(src.lastIndexOf('<style')), /(margin|padding|border)-(left|right)|text-align:\s*(left|right)|\b(left|right):/, name + ': logical CSS properties');
    }
    for (const k of parts.list.matchAll(/w\('([a-z_]+)'[,)]/g)) assert.ok(WORDS[k[1]] !== undefined, 'the list uses c_connlist.' + k[1]);
    // Every word of the list is used: by its key, or by a key built from a state, a group or a word for later.
    const all = Object.values(parts).join('\n') + read('resources/js/registry/surfaces.js') + read('resources/js/registry/pageLearn.js');
    const built = /^(group_(accounts|assistant|messages|social|home|money|web)|state_(connected|later|no)|when_(tonight|tomorrow|weekend|week)|ps_(ask|open|done|used|over|left)_(title|body))$/;
    assert.deepEqual(Object.keys(WORDS).filter((k) => !built.test(k) && !all.includes("'" + k + "'") && !all.includes('c_connlist.' + k)), []);
});
