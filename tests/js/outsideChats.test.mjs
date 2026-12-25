// node --experimental-vm-modules --test tests/js/outsideChats.test.mjs
//
// W-1118, lane 3: the page Outside chats (link, wait, answer, link again, unlink) and a bridged chat in the
// one list of messages. The components are mounted with a stub of the network. No outside service.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

globalThis.document ??= { activeElement: null };
const read = rel => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const words = n => (n.type === 'text' ? n.text : n.children.map(words).join('')).trim();
const plain = name => ({ default: { name, render: () => null } });

class Form { constructor() { this.rows = {}; } append(k, v) { this.rows[k] = v; } }

async function open(path, props, answer) {
    const calls = [], events = [], timers = [], ticks = [];
    let draft = null;
    const csrfFetch = async (url, o = {}) => {
        const call = { method: o.method || 'GET', url, body: o.body instanceof Form ? o.body.rows : o.body ? JSON.parse(o.body) : null };
        calls.push(call);
        const [status, body] = answer(call) || [200, {}];
        return { ok: status < 400, status, json: async () => body };
    };
    const loader = createLoader({
        stubs: {
            '@/lib/csrf': { csrfFetch },
            '@/Components/Ui/Icon.vue': plain('Icon'), '@/Components/Ui/CarSayIt.vue': plain('CarSayIt'),
            '@/Components/Me/MePage.vue': { default: { name: 'MePage', render() { return Object.values(this.$slots).map(s => s()); } } },
            '@/composables/useDraft': { useDraft: (key, model) => { draft = { key, model }; return { restored: { value: false }, sent() { events.push(['draft-cleared']); }, leave() {}, discard() {} }; } },
            '@/composables/useAnswerInView.js': { useAnswerInView: () => null },
            '@/composables/useLocaleFormat': { useLocaleFormat: () => ({ dateTime: () => 'a date', date: () => 'a date', time: () => 'a time' }) },
        },
        globals: {
            FormData: Form, TextEncoder, navigator: {}, setInterval: fn => ticks.push(fn), clearInterval() {}, setTimeout: fn => timers.push(fn), clearTimeout() { timers.length = 0; },
            crypto: { randomUUID: () => 'key-' + calls.length }, document: { hidden: false, getElementById: () => null, addEventListener() {}, removeEventListener() {} },
        },
    });
    const m = mount(await loader.load(path), { ...props, onChanged: c => events.push(['changed', c.id]), onBack: () => events.push(['back']) });
    await settle(8);
    const buttons = label => m.find(n => n.tag === 'button' && (words(n) === label || n.props['aria-label'] === label));
    const press = async (label, i = 0) => { const b = buttons(label)[i]; assert.ok(b, 'a button says ' + label + ' in: ' + m.text()); assert.ok(!b.props.disabled, label + ' is on'); await b.props.onClick({}); await settle(8); };
    const type = async (el, value) => { el.props['onUpdate:modelValue'](value); await settle(2); };
    const submit = async () => { await m.find(n => n.tag === 'form')[0].props.onSubmit({ preventDefault() {} }); await settle(8); };
    const tick = async () => { const fn = timers.pop(); assert.ok(fn, 'the page looks again by itself'); await fn(); await settle(8); };
    return { m, calls, events, timers, ticks, draft: () => draft, buttons, press, type, submit, tick, tag: t => m.find(n => n.tag === t) };
}

// ── The page Outside chats ──────────────────────────────────────────────────────────────────

const service = (id, name, more = {}) => ({ id, name, risk: `Risk of ${name}.`, runs: true, answers: true, ways: ['qr'], accounts: [], open: null, ...more });
const PAGE = 'resources/js/Pages/Personal/ChatLinks.vue';

test('the notice is read first, then the code shows with no text of it, and the page goes on by itself', async () => {
    const list = [service('whatsapp', 'WhatsApp', { ways: ['qr', 'phone'] }), service('signal', 'Signal', { runs: false })];
    const looks = [{ state: 'qr', data: 'pretend-code-1' }, { state: 'qr', data: 'pretend-code-2' }];
    const p = await open(PAGE, { owner: false }, c => {
        if (c.url.endsWith('/data')) return [200, { services: list }];
        if (c.url.endsWith('/link')) return [200, { step: { state: 'qr', data: 'pretend-code-1' } }];
        return [200, looks.length ? { step: looks.shift() } : { step: { state: 'done' }, services: [{ ...list[0], accounts: [{ id: 'a1', name: '+1 555', state: 'on' }] }, list[1]] }];
    });
    assert.match(p.m.text(), /not end-to-end encrypted here/);
    assert.match(p.m.text(), /The Signal bridge does not run on this box\.\s*Ask the owner/);
    assert.equal(p.buttons('Link Signal').length, 0, 'a bridge that is off offers no link');
    await p.press('Link WhatsApp');
    assert.match(p.m.text(), /Risk of WhatsApp\./);
    assert.equal(p.buttons('Go on')[0].props.disabled, true, 'nothing starts before the person confirms the notice');
    await p.type({ props: { 'onUpdate:modelValue': () => p.tag('input').find(i => i.props.type === 'checkbox').props.onChange({ target: { checked: true } }) } });
    assert.ok(!p.buttons('Go on')[0].props.disabled);
    await p.submit();
    assert.deepEqual(p.calls.at(-1), { method: 'POST', url: '/connections/chats/whatsapp/link', body: { way: 'qr', agreed: true, account: null } });
    const svg = p.tag('svg')[0];
    assert.match(svg.props['aria-label'], /QR code that links WhatsApp/);
    const before = p.tag('path')[0].props.d;
    assert.ok(!JSON.stringify(p.m.text()).includes('pretend-code') && !svg.props['aria-label'].includes('pretend-code'), 'the sign-in code is never text');
    assert.match(p.m.text(), /Linked devices/);
    await p.tick();
    assert.equal(p.tag('path')[0].props.d, before);
    await p.tick();
    assert.notEqual(p.tag('path')[0].props.d, before, 'a new code replaces the old one');
    await p.tick();
    assert.match(p.m.text(), /WhatsApp is linked\. Your chats arrive in Messages/);
    assert.match(p.m.text(), /\+1 555/);
    assert.equal(p.timers.length, 0, 'the page asks no more');
    assert.doesNotMatch(p.m.text(), /c_personal\./);
    assert.deepEqual(p.m.errors, []);
});

test('a phone number, a code and a password: a wrong form keeps the question, an end closes it', async () => {
    const steps = [{ state: 'ask', ask: 'phone', again: false }, { state: 'refused', message: 'Write the code of the country.', closed: false }, { state: 'ask', ask: 'password', again: true }, { state: 'refused', message: 'Start again.', closed: true }];
    const p = await open(PAGE, { owner: false }, c => (c.url.endsWith('/data') ? [200, { services: [service('telegram', 'Telegram', { accounts: [{ id: 'a1', name: '', state: 'needs' }] })] }] : [200, { step: steps.shift() }]));
    assert.match(p.m.text(), /Telegram account/);
    assert.match(p.m.text(), /New messages do not arrive\. Link this account again/);
    await p.press('Link again');
    await p.submit();
    assert.equal(p.calls.at(-1).body.account, 'a1', 'the same account signs in again');
    assert.equal(p.timers.length, 0, 'a question waits for the person');
    const field = () => p.tag('input')[0];
    assert.equal(field().props.type, 'tel');
    await p.type(field(), '12');
    await p.submit();
    assert.match(p.m.text(), /Write the code of the country/);
    assert.equal(field().props.type, 'tel', 'the question stays');
    await p.type(field(), '+15550100777');
    await p.submit();
    assert.deepEqual(p.calls.at(-1).body, { value: '+15550100777' });
    assert.equal(field().props.type, 'text', 'a password field is never type=password');
    assert.match(field().props.class, /settings-secret/);
    assert.match(p.m.text(), /That was not right\. Try again\./);
    await p.type(field(), 'sample');
    await p.submit();
    assert.equal(p.tag('input').length, 0);
    assert.match(p.m.text(), /Start again\./);
    assert.deepEqual(p.m.errors, []);
});

test('unlink asks first and says that the chats stay; a Discord bot brings a server in', async () => {
    const bot = service('discord', 'Discord', { ways: ['bot'], accounts: [{ id: 'd1', name: '', state: 'on' }] });
    const p = await open(PAGE, { owner: true }, c => {
        if (c.url.endsWith('/servers')) return [200, { servers: [{ id: '77777', name: 'Sample club', on: false }], answers: true }];
        if (c.url.endsWith('/servers/77777')) return [200, { servers: [{ id: '77777', name: 'Sample club', on: true }], answers: true }];
        if (c.method === 'DELETE') return [200, { services: [{ ...bot, accounts: [] }] }];
        return [200, { services: [bot] }];
    });
    assert.match(p.m.text(), /Discord bot/);
    await p.press('Bring in Sample club');
    assert.match(p.m.text(), /Brought in/);
    await p.press('Unlink Discord bot');
    assert.ok(!p.calls.some(c => c.method === 'DELETE'), 'nothing is unlinked before the yes');
    assert.match(p.m.text(), /The chats that are on this box stay/);
    await p.press('Yes, unlink');
    assert.deepEqual(p.calls.at(-1), { method: 'DELETE', url: '/connections/chats/accounts/d1', body: null });
    assert.match(p.m.text(), /Discord is unlinked/);
    assert.ok(p.buttons('Link Discord').length);
});

test('the chats go with the account only when the person ticks it, and old chats are deleted after a question', async () => {
    let row = service('signal', 'Signal', { accounts: [{ id: 's1', name: '', state: 'on' }] });
    const p = await open(PAGE, { owner: false }, c => {
        if (c.url.endsWith('/accounts/s1')) row = { ...row, accounts: [], left: 3 };
        return [200, { services: [row] }];
    });
    await p.press('Unlink Signal account');
    assert.doesNotMatch(p.m.text(), /This cannot be undone/);
    const box = p.m.find(n => n.tag === 'input' && n.props.type === 'checkbox').at(-1);
    assert.ok(box, 'a box to tick');
    box.props.onChange({ target: { checked: true } });
    await settle(3);
    assert.match(p.m.text(), /This cannot be undone\. The chats stay in Signal on your phone\./);
    await p.press('Yes, unlink');
    assert.deepEqual(p.calls.at(-1), { method: 'DELETE', url: '/connections/chats/accounts/s1', body: { chats: true } });

    assert.match(p.m.text(), /3 chats of Signal are still on this box/);
    await p.press('Delete these chats');
    assert.ok(!p.calls.some(c => c.url.endsWith('/stored')), 'nothing is deleted before the yes');
    await p.press('Yes, delete them');
    assert.deepEqual(p.calls.at(-1), { method: 'DELETE', url: '/connections/chats/signal/stored', body: null });
    assert.doesNotMatch(p.m.text(), /still on this box/);
    row = { ...row, left: 1 };
    assert.match((await open(PAGE, { owner: false }, () => [200, { services: [row] }])).m.text(), /1 chat of Signal is still on this box/);
});

// ── A bridged chat ──────────────────────────────────────────────────────────────────────────

const THREAD = 'resources/js/Components/Outside/BridgeThread.vue';
const msg = (id, more = {}) => ({ id, mine: false, from: 'Sam', kind: 'text', body: 'Hello', file: null, reply: null, marks: [], status: 'received', error: null, at_ms: 1000, edited: false, removed: false, read: false, ...more });
const chat = (messages, more = {}, all = {}) => ({ chat: { id: 'c1', service: 'signal', service_name: 'Signal', kind: 'group', title: 'Family', unread: 2, last_ms: 1, muted: false, left: false, readable_here: true, end_to_end: false, ...more }, members: [{ name: 'Sam', me: false }, { name: 'Ann', me: true }], messages, more: false, ...all });

test('a group shows its people, a photo, a removed message and the true privacy line; a typed message goes out on Send', async () => {
    const photo = msg('m2', { kind: 'image', body: '', file: { href: '/bridge-chats/files/m2', name: 'a.jpg', mime: 'image/jpeg', bytes: 5, width: 4, height: 3, seconds: null } });
    const page = msg('m4', { kind: 'file', body: '', file: { href: '/bridge-chats/files/m4', name: 'a.html', mime: 'text/html', bytes: 5 } });
    let seen = [msg('m1', { reply: { id: 'm0', from: 'Ann', text: 'Hi' } }), photo, msg('m3', { removed: true, body: '' }), page];
    const p = await open(THREAD, { id: 'c1' }, c => {
        if (c.url.endsWith('/messages')) seen = [...seen, msg('m5', { mine: true, from: 'You', body: 'Yes', status: 'sent' })];
        return [200, c.url.endsWith('/read') ? { ok: true } : chat(seen)];
    });
    const text = p.m.text();
    assert.match(text, /not end-to-end encrypted on this box/);
    assert.match(text, /people who run this box could open them/);
    assert.match(text, /Signal chat/);
    assert.match(text, /In this group: Sam, You/);
    assert.match(text, /This message was taken back/);
    assert.equal(p.tag('img').length, 1);
    assert.equal(p.tag('img')[0].props.src, '/bridge-chats/files/m2');
    assert.match(p.tag('img')[0].props.alt, /Picture from Sam/);
    assert.ok(p.tag('a').some(a => a.props.href === '/bridge-chats/files/m4' && 'download' in a.props), 'a page file is only saved');
    assert.ok(p.calls.some(c => c.url === '/bridge-chats/c1/read' && c.method === 'POST'));
    assert.deepEqual(p.events.at(-1), ['changed', 'c1']);
    assert.equal(p.draft().key(), 'message:bridge:c1');

    await p.press('Answer to Sam');
    await p.type(p.tag('textarea')[0], 'Yes');
    assert.ok(!p.calls.some(c => c.url.endsWith('/messages')), 'nothing goes out before Send');
    await p.submit();
    const sent = p.calls.find(c => c.url.endsWith('/messages'));
    assert.equal(sent.body.body, 'Yes');
    assert.equal(sent.body.reply_to, 'm1');
    assert.match(sent.body.key, /^key-/);
    assert.ok(p.events.some(e => e[0] === 'draft-cleared'));
    assert.doesNotMatch(p.m.text(), /c_personal\./);
    assert.deepEqual(p.m.errors, []);
});

test('a lost answer sends the same key again; a failed message says why and is sent again', async () => {
    let down = true;
    const failed = msg('m9', { mine: true, from: 'You', status: 'failed', error: 'The bridge did not answer.' });
    const p = await open(THREAD, { id: 'c1' }, c => (c.method === 'POST' && c.url.endsWith('/messages') ? (down ? [502, {}] : [200, chat([failed])]) : [200, chat([msg('m1')])]));
    await p.type(p.tag('textarea')[0], 'Yes');
    await p.submit();
    down = false;
    await p.submit();
    const sent = p.calls.filter(c => c.url.endsWith('/messages'));
    assert.equal(sent.length, 2);
    assert.equal(sent[0].body.key, sent[1].body.key);
    assert.match(p.m.text(), /Not sent/);
    assert.match(p.m.text(), /The bridge did not answer\./);
    await p.press('Send again');
    assert.equal(p.calls.filter(c => c.url === '/bridge-chats/c1/messages/m9/again').length, 1);
});

test('signs, a change, taking back, mute, earlier messages, and a chat the person left', async () => {
    const mine = msg('m2', { mine: true, from: 'You', status: 'sent', read: true, body: 'Old text', at_ms: 2000 });
    const p = await open(THREAD, { id: 'c1', needs: [{ service: 'signal', name: 'Signal', state: 'needs' }] }, c => [200, c.url.includes('?before=') ? chat([msg('m0', { body: 'Older', at_ms: 1 })]) : chat([msg('m1'), mine], { unread: 0 }, { more: true })]);
    assert.match(p.m.text(), /Your Signal link needs you/);
    await p.press('Put a sign on this message');
    const heart = p.m.find(n => n.tag === 'button' && /^Put /.test(n.props['aria-label'] || '') && n.props.class.includes('bth-sign'))[1];
    await heart.props.onClick({}); await settle(8);
    assert.deepEqual(p.calls.at(-1), { method: 'POST', url: '/bridge-chats/c1/messages/m1/mark', body: { mark: '\u2764\uFE0F' } });
    await p.type(p.tag('textarea')[0], 'Half a line');
    await p.press('Change');
    assert.equal(p.draft().model.get().text, 'Half a line', 'the text of a change is not kept as the draft');
    await p.type(p.tag('textarea')[0], 'New text');
    await p.submit();
    assert.deepEqual(p.calls.at(-1), { method: 'PUT', url: '/bridge-chats/c1/messages/m2', body: { body: 'New text' } });
    assert.equal(p.draft().model.get().text, 'Half a line');
    await p.press('Take back');
    assert.deepEqual(p.calls.at(-1), { method: 'DELETE', url: '/bridge-chats/c1/messages/m2', body: null });
    await p.press('Mute');
    assert.deepEqual(p.calls.at(-1).body, { on: true });
    await p.press('Show earlier messages');
    assert.match(p.m.text(), /Older/);
    await p.ticks[0](); await settle(8);
    assert.match(p.m.text(), /Older/, 'the older page stays when the chat is read again');

    const left = await open(THREAD, { id: 'c1' }, () => [200, chat([msg('m1')], { left: true })]);
    assert.match(left.m.text(), /You are no longer in this chat/);
    assert.equal(left.tag('textarea').length, 0);
    const none = await open(THREAD, { id: 'c1' }, () => [404, {}]);
    assert.match(none.m.text(), /This chat is not here/);
});

test('Call this chat shows the message first, posts a link after Send, and the call can be ended', async () => {
    const state = { on: true, reach: 'home', secure: true, number: '+15550100001', live: null };
    let call = state;
    const p = await open(THREAD, { id: 'c1' }, c => {
        if (c.url.endsWith('/read')) return [200, { ok: true }];
        if (c.url.endsWith('/call')) call = c.method === 'DELETE' ? state : { ...state, live: { path: '/r/room1?guests=1', link: 'https://home.example.org/i/x', until: '2027-02-04T10:00:00Z' } };
        return [200, chat([msg('m1', { kind: 'call', body: '' })], {}, { call })];
    });
    assert.match(p.m.text(), /Incoming call\. Answer it on your phone, in Signal\./);
    await p.press('Call this chat');
    assert.ok(!p.calls.some(c => c.url.endsWith('/call')), 'nothing goes out before Send');
    assert.match(p.m.text(), /This link opens only in your home network/);
    assert.match(p.m.text(), /\+15550100001/);
    const form = p.m.find(n => n.tag === 'form' && n.props['aria-label'] === 'Call this chat')[0];
    await form.props.onSubmit({ preventDefault() {} });
    await settle(8);
    const sent = p.calls.find(c => c.url.endsWith('/call'));
    assert.deepEqual([sent.method, sent.url, sent.body.text], ['POST', '/bridge-chats/c1/call', 'Come to my call. Open this link. You need no account and no app.']);
    assert.ok(sent.body.key, 'one key for one press');
    const go = p.m.find(n => n.tag === 'a' && words(n) === 'Go to the call')[0];
    assert.equal(go.props.href, '/r/room1?guests=1');
    await p.press('End the link');
    assert.equal(p.calls.filter(c => c.url.endsWith('/call')).at(-1).method, 'DELETE');
    assert.ok(p.buttons('Call this chat').length);
});

test('a chat on a box without a call server shows no call button, and one with no outside address says what is missing', async () => {
    const at = call => open(THREAD, { id: 'c1' }, c => [200, c.url.endsWith('/read') ? { ok: true } : chat([msg('m1')], {}, { call })]);
    const off = await at({ on: false, reach: 'any', secure: true, number: null, live: null });
    assert.equal(off.buttons('Call this chat').length, 0);
    const none = await at({ on: true, reach: 'none', secure: false, number: null, live: null });
    await none.press('Call this chat');
    assert.match(none.m.text(), /This box has no address that other people can open/);
    assert.equal(none.m.find(n => n.tag === 'form' && n.props['aria-label'] === 'Call this chat')[0].children.filter(n => n.tag === 'button').length, 0);
});

test('the messages page opens a bridged chat in place, and the page is in the menus', () => {
    const vue = read('resources/js/Pages/Personal/Messages.vue');
    assert.match(vue, /<BridgeThread v-else-if="bridgeId"/);
    assert.match(vue, /<Btn v-if="!r\.href \|\| outsideRow\(r\) \|\| bridgeRow\(r\)"/);
    assert.match(vue, /else if \(props\.bridge\) openBridge\(props\.bridge\)/);
    assert.match(read('resources/js/Pages/Personal/Services.vue'), /href="\/connections\/chats"/);
    assert.match(read('resources/js/registry/surfaces.js'), /\['outside-chats', 'settings-outside-chats', 'clk_title'\]/);
    for (const f of [PAGE, THREAD, 'resources/js/Components/Outside/ChatLinkStep.vue']) assert.doesNotMatch(read(f), /type="password"/, f);
});
