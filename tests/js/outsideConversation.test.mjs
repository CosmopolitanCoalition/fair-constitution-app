// node --experimental-vm-modules --test tests/js/outsideConversation.test.mjs
//
// W-0547, W-0548, W-0568: a person without a node is written to and called from the one list of
// messages, the phone page shows the calls, and the mail page finds, opens, changes and deletes.
// The components are mounted with a stub of the network.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { ref } from 'vue';
import { outsideKind } from '../../resources/js/lib/outsideAddress.js';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

globalThis.document ??= { activeElement: null };
const words = n => (n.type === 'text' ? n.text : n.children.map(words).join('')).trim();
const plain = name => ({ default: { name, render: () => null } });

async function open(path, props, answer) {
    const calls = [];
    const spoken = {};
    const events = [];
    const ticks = [];
    let drafts = null; // what the page gives to be kept for the next screen
    const csrfFetch = async (url, o = {}) => {
        const call = { method: o.method || 'GET', url, body: o.body ? JSON.parse(o.body) : null };
        calls.push(call);
        const [status, body] = answer(call) || [200, {}];
        return { ok: status < 400, status, json: async () => body };
    };
    const wapi = async (url, method = 'GET', data = null) => {
        const [status, body] = answer({ method, url: 'api' + url, body: data }) || [200, {}];
        calls.push({ method, url: 'api' + url, body: data });
        if (status >= 400) throw new Error(body.message);
        return body;
    };
    const loader = createLoader({
        stubs: {
            '@/lib/csrf': { csrfFetch },
            '@/lib/workspaceApi': { wapi, parseTs: v => new Date(String(v).replace(' ', 'T') + 'Z') },
            '@/Components/Ui/Icon.vue': plain('Icon'), '@/Components/Ui/CarSayIt.vue': plain('CarSayIt'),
            '@/Components/Me/MePage.vue': { default: { name: 'MePage', render() { return Object.values(this.$slots).map(s => s()); } } },
            '@/Components/Labels/LabelFilter.vue': plain('LabelFilter'), '@/Components/Labels/ItemLabels.vue': plain('ItemLabels'), '@/Components/Mail/MailboxList.vue': plain('MailboxList'),
            '@/composables/useDraft': { useDraft: (key, model) => { drafts = model; return { restored: { value: false }, sent() { events.push(['draft-cleared']); }, leave() {}, discard() {} }; } },
            '@/composables/useAnswerInView.js': { useAnswerInView: () => null },
            '@/composables/useAccountNames.js': { useAccountNames: () => ({ accountName: a => a, reload() {} }) },
            '@/composables/useLocaleFormat': { useLocaleFormat: () => ({ dateTime: () => 'a date', date: () => 'a date', time: () => 'a time' }) },
            '@/lib/spokenAct': { useSpoken: (act, fn) => { spoken[act] = fn; } },
            '@/lib/carMotion.js': { pressTalk() {}, useCarMotion: () => ({ moving: ref(false) }) },
        },
        globals: { URLSearchParams, setInterval: fn => ticks.push(fn), clearInterval() {}, setTimeout: () => 0, window: { addEventListener() {}, removeEventListener() {} }, document: { hidden: false, getElementById: () => null, querySelector: () => null } },
    });
    const m = mount(await loader.load(path), { ...props, onStarted: j => events.push(['started', j]), onChanged: l => events.push(['changed', l]) });
    await settle();
    const button = label => m.find(n => n.tag === 'button' && words(n) === label)[0];
    const press = async label => { const b = button(label); assert.ok(b, 'a button says ' + label + ' in: ' + m.text()); await b.props.onClick({}); await settle(); };
    const type = async (el, value) => { el.props['onUpdate:modelValue'](value); await settle(2); };
    const submit = async i => { await m.find(n => n.tag === 'form')[i ?? 0].props.onSubmit({ preventDefault() {} }); await settle(); };
    return { m, calls, events, ticks, say: (act, arg) => spoken[act](arg), kept: () => drafts.get(), button, press, type, submit, tag: t => m.find(n => n.tag === t) };
}

test('an address is read as mail, as a telephone number, or as neither', () => {
    for (const a of ['sam@far.example.org', ' Sam.F+x@far.example.org ']) assert.equal(outsideKind(a), 'email', a);
    for (const a of ['+1 555 555 0100', '0044 20 7946 0000', '+49 (30) 1234-567']) assert.equal(outsideKind(a), 'telephone', a);
    for (const a of ['', null, 'sam', '555 0100', 'sam@box', '@sam:box.example.org']) assert.equal(outsideKind(a), null, String(a));
});

const thread = { id: 't1', kind: 'telephone', address: '+15555550100', name: 'Sam', contact_id: null };
const view = (messages, extra = {}) => ({ thread, messages, threads: [thread], can_reply: true, ...extra });

test('a conversation holds the reply, sends it on the second press, calls, and plays a voicemail', async () => {
    const held = { id: 'm2', kind: 'message', direction: 'out', status: 'pending', body: 'Yes', created_at: '2027-01-01 08:00:00' };
    const mail = { id: 'm1', kind: 'call', direction: 'in', status: 'voicemail', created_at: '2027-01-01 07:00:00' };
    const p = await open('resources/js/Components/Outside/OutsideThread.vue', { id: 't1' }, c => {
        if (c.url.endsWith('/reply')) return [200, view([mail, held])];
        if (c.url.endsWith('/send')) return [200, view([mail, { ...held, status: 'sent' }])];
        if (c.url.endsWith('/call')) return [200, view([mail], { call: 'placed' })];
        return [200, view([mail])];
    });
    assert.match(p.m.text(), /not end-to-end encrypted/);
    assert.equal(p.tag('audio')[0].props.src, '/outside/phone/voicemail/m1');
    await p.type(p.tag('textarea')[0], 'Yes');
    await p.submit();
    assert.deepEqual(p.calls.at(-1), { method: 'POST', url: '/outside/threads/t1/reply', body: { body: 'Yes' } });
    assert.ok(!p.calls.some(c => c.url.endsWith('/send')), 'nothing is sent by the first press');
    await p.press('Send');
    assert.equal(p.calls.at(-1).url, '/outside/messages/m2/send');
    await p.press('Call');
    assert.match(p.m.text(), /Answer on your softphone/);
    assert.ok(p.events.some(e => e[0] === 'changed'), 'the list of the page is told');
    assert.doesNotMatch(p.m.text(), /c_personal\./);
    assert.deepEqual(p.m.errors, []);
});

test('with no way to answer the page says what is missing', async () => {
    const p = await open('resources/js/Components/Outside/OutsideThread.vue', { id: 't1' }, () => [200, view([], { can_reply: false })]);
    assert.match(p.m.text(), /There is no way to answer here yet/);
    assert.equal(p.button('Hold reply').props.disabled, true);
});

test('a new number is called only after "Yes, call", and texts need a telephone service', async () => {
    const p = await open('resources/js/Components/Outside/OutsideStart.vue', { address: '+1 555 555 0100' }, c => (c.url === '/outside/ways' ? [200, { senders: [], telephone: false, call: true }] : [200, view([], { call: 'placed' })]));
    assert.match(p.m.text(), /no telephone service for texts/);
    assert.equal(p.tag('textarea').length, 0, 'a text that cannot be sent is not asked for');
    await p.press('Call');
    assert.equal(p.calls.length, 1, 'no call before the yes');
    await p.press('Yes, call');
    assert.deepEqual(p.calls.at(-1), { method: 'POST', url: '/outside/call', body: { number: '+1 555 555 0100' } });
    assert.equal(p.events[0][0], 'started');
});

test('a new mail goes out from the chosen mailbox and is held first', async () => {
    const p = await open('resources/js/Components/Outside/OutsideStart.vue', { address: 'sam@far.example.org' }, c => (c.url === '/outside/ways' ? [200, { senders: [{ account: 'mailbox.1', address: 'ann@mail.example.org' }], telephone: false, call: false }] : [200, view([])]));
    await p.type(p.tag('textarea')[0], 'Hello');
    await p.submit();
    assert.deepEqual(p.calls.at(-1), { method: 'POST', url: '/outside/threads', body: { kind: 'email', address: 'sam@far.example.org', body: 'Hello', from: 'mailbox.1' } });
});

test('the phone page works with the own number, lists the calls and calls back after a yes', async () => {
    const calls = [
        { id: 'c1', direction: 'in', status: 'missed', at: '2027-01-01 08:00:00', thread_id: 't1', name: 'Sam', number: '+15555550100', voicemail: null },
        { id: 'c2', direction: 'in', status: 'voicemail', at: '2027-01-01 07:00:00', thread_id: null, name: null, number: null, voicemail: 'c2' },
    ];
    const p = await open('resources/js/Pages/Personal/Phone.vue', {}, c => (c.url === '/outside/calls' ? [200, { calls }] : c.url.endsWith('/status') ? [200, { state: 'own_number', by_number: true }] : [200, { ok: true, said: 'Calling Sam.' }]));
    assert.match(p.m.text(), /Calls go out from your own telephone number/);
    assert.equal(p.button('Hold'), undefined, 'no control that has nothing to control');
    assert.match(p.m.text(), /Hidden number/);
    assert.ok(p.tag('a').some(a => a.props.href === '/messages?outside=t1'));
    const back = p.m.find(n => n.tag === 'button' && n.props['aria-label'] === 'Call Sam')[0] ?? p.button('Call Sam');
    await back.props.onClick({});
    await settle();
    assert.ok(!p.calls.some(c => c.url === 'api/svc/phone/dial'));
    await p.press('Yes, call');
    assert.equal(p.calls.find(c => c.url === 'api/svc/phone/dial').body.number, '+15555550100');
});

test('the reason a call was refused stays when the line is read again', async () => {
    const p = await open('resources/js/Pages/Personal/Phone.vue', {}, c => (c.url.endsWith('/dial') ? [422, { message: 'You blocked this person.' }] : c.url === '/outside/calls' ? [200, { calls: [] }] : [200, { state: 'ready' }]));
    await p.type(p.tag('input')[0], '+15555550100');
    await p.press('Call');
    await p.press('Yes, call');
    assert.match(p.m.text(), /You blocked this person/);
    await p.ticks[0]();
    await settle();
    assert.match(p.m.text(), /You blocked this person/);
});

test('the mail page searches on the server, goes back in time, and opens the files of a mail', async () => {
    const mail = { id: 'a1', account: 'w', from_name: 'Sam', from_email: 'sam@far.example.org', subject: 'Plans', preview: 'x', received_at: '2027-01-01 08:00:00', is_read: true };
    const p = await open('resources/js/Pages/Personal/Inbox.vue', {}, c => {
        if (c.url.startsWith('api/mail/counts')) return [200, { data: [], total: { unread: 0, flagged: 0, due: 0 } }];
        if (c.url === 'api/mail/messages/a0') return [200, { data: { ...mail, id: 'a0', subject: 'Older', body: 'Old' } }];
        if (c.url === 'api/mail/messages/a1') return [200, { data: { ...mail, body: 'See' } }];
        if (c.url.startsWith('api/mail/messages')) return [200, { data: c.url.includes('before=') ? [{ ...mail, id: 'a0', subject: 'Older', is_read: false }] : [mail], next: c.url.includes('before=') ? null : '17.a1' }];
        if (c.url.startsWith('api/mail/drafts')) return [200, { data: [] }];
        if (c.url === '/connections/mail/a1/files') return [200, { known: false, files: [] }];
        if (c.url.startsWith('/connections/mail/a0/files')) return [200, { known: false, files: [] }];
        if (c.url === '/connections/mail/a1/files/0') return [422, { message: 'The mailbox is gone.' }];
        if (c.url === '/connections/mail/a1/files?ask=1') return [200, { known: true, files: [{ name: 'plan.pdf', bytes: 2048, url: '/connections/mail/a1/files/0' }] }];
        return [200, {}];
    });
    await p.press('Show older mail');
    assert.ok(p.calls.at(-1).url.endsWith('&before=17.a1') || p.calls.at(-1).url.endsWith('before=17.a1'));
    assert.match(p.m.text(), /Plans[\s\S]*Older/);
    assert.equal(p.button('Show older mail'), undefined);
    await p.type(p.m.find(n => n.tag === 'input' && n.props.type === 'search')[0], 'key pot');
    await p.submit();
    assert.ok(p.calls.some(c => /messages\?.*q=key\+pot/.test(c.url)), JSON.stringify(p.calls.map(c => c.url)));
    const row = p.m.find(n => n.tag === 'button' && words(n).includes('Plans'))[0];
    await row.props.onClick({});
    await settle();
    await p.press('Look for files');
    const link = p.tag('a').find(a => a.props.href === '/connections/mail/a1/files/0');
    assert.ok(link && words(link) === 'plan.pdf');
    // A mailbox that does not give the file says why on the page.
    await link.props.onClick({ preventDefault() {} });
    await settle();
    assert.match(p.m.text(), /The mailbox is gone/);
    // The next older page stays when an unread mail is opened, and only the numbers are read again.
    await p.press('Show older mail');
    const before = p.calls.length;
    await p.m.find(n => n.tag === 'button' && words(n).includes('Older'))[0].props.onClick({});
    await settle();
    assert.match(p.m.text(), /Plans[\s\S]*Older/);
    assert.ok(p.calls.slice(before).some(c => c.method === 'PATCH' && c.body.is_read === true));
    assert.ok(!p.calls.slice(before).some(c => c.url.startsWith('api/mail/messages?')), 'the list is not read again');
    // The spoken words "show the files of this mail" ask the mailbox.
    p.say('list', 'files');
    await settle();
    assert.equal(p.calls.at(-1).url, '/connections/mail/a0/files?ask=1');
    assert.deepEqual(p.m.errors, []);
});

test('a draft is changed in the form and deleted only after a second press', async () => {
    const d = { id: 'd1', account: null, to_addresses: '["sam@far.example.org"]', subject: 'Hi', body: 'Text', status: 'pending' };
    const sent = { ...d, id: 'd2', subject: 'Gone', status: 'sent' };
    const p = await open('resources/js/Pages/Personal/Inbox.vue', {}, c => {
        if (c.url.startsWith('api/mail/counts')) return [200, { data: [], total: { unread: 0, flagged: 0, due: 0 } }];
        if (c.url.startsWith('api/mail/drafts')) return [200, { data: [d, sent] }];
        if (c.url.startsWith('api/')) return [200, { data: [], next: null }];
        return [c.method === 'DELETE' ? 204 : 200, {}];
    });
    const named = label => p.m.find(n => n.tag === 'button' && n.props['aria-label'] === label)[0];
    assert.equal(named('Change the mail Gone'), undefined, 'a mail that was sent is not changed');
    // A new mail the person was writing waits aside while the saved one is changed.
    await p.type(p.tag('textarea')[0], 'Half a mail');
    await named('Change the mail Hi').props.onClick({});
    await settle();
    await p.type(p.tag('textarea')[0], 'New text');
    assert.equal(p.kept().text, 'Half a mail', 'the change is not kept as the new mail');
    await p.submit(p.tag('form').findIndex(f => f.props.id === 'mail-form'));
    const patch = p.calls.find(c => c.method === 'PATCH');
    assert.deepEqual([patch.url, patch.body.to_addresses, patch.body.subject, patch.body.body], ['/connections/drafts/d1', ['sam@far.example.org'], 'Hi', 'New text']);
    assert.ok(!p.calls.some(c => c.url === 'api/mail/drafts' && c.method === 'POST'), 'no second draft is made');
    assert.equal(p.tag('textarea')[0].props.modelValue ?? p.kept().text, 'Half a mail');
    assert.ok(!p.events.some(e => e[0] === 'draft-cleared'), 'the new mail is not thrown away');
    await named('Delete the mail Hi').props.onClick({});
    await settle();
    assert.ok(!p.calls.some(c => c.method === 'DELETE'));
    await p.press('Yes, delete');
    assert.equal(p.calls.find(c => c.method === 'DELETE').url, '/connections/drafts/d1');
});

test('the messages page shows people without a node in the same list, and the app shortcut opens it', () => {
    const vue = readFileSync(new URL('../../resources/js/Pages/Personal/Messages.vue', import.meta.url), 'utf8');
    assert.match(vue, /v-for="r in listed"/);
    assert.match(vue, /<OutsideThread v-if="outsideId"/);
    assert.match(vue, /<OutsideStart :address="outsideNew\.address"/);
    const app = JSON.parse(readFileSync(new URL('../../public/manifest.webmanifest', import.meta.url), 'utf8'));
    assert.equal(app.shortcuts.find(s => s.short_name === 'Messages').url, '/messages');
});
