// node --experimental-vm-modules --test tests/js/savedChatPage.test.mjs
//
// Row W-1113: the Assistants page mounted, with a stub in place of the network. The list, the search,
// the marks and the archive; a long conversation opens at its newest messages; a message, an approval
// card and the Keep button; the form with its templates; the side panel; and a right that ends while
// the page is open. No raw key and no unfilled {name} shows.
import assert from 'node:assert/strict';
import test from 'node:test';
import { h } from 'vue';
import * as answeredBy from '../../resources/js/lib/answeredBy.js';
import * as assistants from '../../resources/js/lib/assistants.js';
import * as savedChat from '../../resources/js/lib/savedChat.js';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

const noop = () => {};
// The directive of v-model on a text field asks the page which field has the focus.
globalThis.document ??= { activeElement: null };
const textIn = (n) => (n.text ?? '') + (n.children || []).map(textIn).join('');
const msg = (n) => ({ id: `m${n}`, role: n % 2 ? 'user' : 'assistant', text: `line ${n}.`, speaker: 'Ann', created_at: '2027-02-10T12:00:00Z' });
const span = (a, b) => Array.from({ length: b - a + 1 }, (_, i) => msg(a + i));
const me = { kind: 'person', id: 'u1', name: null };
const club = { kind: 'organization', id: 'o1', name: 'Harbor Club' };
const base = { subject: null, directive: null, tool_groups: null, brain: null, keep: 'kept', template: null, may_read: 'nobody', may_talk: 'nobody', can_talk: true, can_manage: true, public_record: false, last_used_at: '2027-02-10', pinned: false, archived: false };
const NET = { ...base, id: 'a1', name: 'Network', subject: 'Machines', directive: 'Explain each step.', tool_groups: ['network'], template: 'network', owner: me };
const ORG = { ...base, id: 'a2', name: 'Minutes', owner: club, may_read: 'members', may_talk: 'members', can_manage: false };
const SHELF = {
    data: [NET, ORG], more: false, archived: 2, main: { id: 'd1', title: 'Drawer', updated_at: '2027-01-01' }, ready: true,
    owners: [{ kind: 'organization', id: 'o1', name: 'Harbor Club' }],
    templates: [{ id: 'network', icon: 'globe', tools: ['network'], owners: ['person', 'organization'] }, { id: 'writer', icon: 'pencil', tools: ['notes'], owners: ['person'] }],
    toolkits: [{ id: 'network', name: 'Network tools', note: 'Reads the network.' }, { id: 'notes', name: 'Notes tools', note: 'Your notes.' }],
    brains: [{ key: 'local', name: 'the local model', model: 'tiny' }], shared_brains: ['local', 'rules', 'owner'],
    groups: { organization: { may_read: ['members', 'officers'], may_talk: ['members', 'officers', 'nobody'] } },
};
const METER = { ready: true, size_tokens: 500, limit_tokens: 1000, used: { in: 10, out: 5 }, fold: { state: 'failed' }, summaries: [{ id: 's1', turns: 40, from: '2027-02-01T10:00:00Z', through: '2027-02-02T10:00:00Z' }] };

async function show({ answer = () => undefined, open = {}, decide = { ok: true, status: 200 } } = {}) {
    const calls = [], posts = [];
    const thread = (a) => ({ data: { id: `c-${a.id}`, title: 'First talk', updated_at: '2027-02-10T12:00:00Z', sensitive: false, can_talk: a.can_talk, can_manage: a.can_manage, started_by_me: true }, assistant: a, messages: span(61, 120), older: true, meter: METER, brain: null });
    const wapi = async (path, method = 'GET', body = null) => {
        calls.push([method, path, body && JSON.parse(JSON.stringify(body))]);
        const given = answer(path, method, body);
        if (given !== undefined) return given;
        const a = path.includes('a2') ? ORG : NET;
        if (path.startsWith('/assistants/shelf')) return SHELF;
        if (/^\/assistants\/a\d\/conversations$/.test(path) && method === 'GET') return { data: [thread(a).data] };
        if (path.endsWith('/people')) return { data: [{ id: 'u2', name: 'Ben', relation: 'officer', can_talk: true, can_manage: true }] };
        if (path.endsWith('/memories')) return { data: [{ id: 'm1', text: 'The router is in the hall.', status: 'kept', pinned: false, readable: true }] };
        if (path.includes('?before=')) return { messages: span(1, 60), older: false };
        if (path.endsWith('/messages')) return { reply: { text: 'line 122.' }, ...thread(a), messages: span(63, 122) };
        if (path.startsWith('/assistant-conversations/')) return thread(a);
        if (path.startsWith('/conversations/')) return { data: { id: 'd1', title: 'Drawer', brain: null }, messages: [{ id: 'x', role: 'user', body: 'drawer words', created_at: '2027-02-10T12:00:00Z' }], older: false, meter: null };
        if (path.startsWith('/assistants')) return { data: a };
        throw new Error(`no answer for ${method} ${path}`);
    };
    const loader = createLoader({
        stubs: {
            '@/lib/workspaceApi': { wapi, parseTs: (v) => new Date(v) },
            '@/lib/answeredBy': { ...answeredBy },
            '@/lib/savedChat': { ...savedChat },
            '@/lib/assistants.js': { ...assistants },
            '@/lib/spokenAct': { useSpoken: noop },
            '@/lib/csrf': { csrfFetch: async (url, o) => { posts.push([url, o.method, o.body && JSON.parse(o.body)]); return { ...decide, json: async () => ({ id: 's1', text: 'They set the router up.' }) }; } },
            '@/Components/Flows/FlowLaunchCards.vue': { default: { render: () => null } },
            '@/Components/Me/MePage.vue': { default: { setup: (_, { slots }) => () => h('main', null, [slots.actions?.(), slots.default?.()]) } },
            '@inertiajs/vue3': { Link: { props: ['href'], setup: (p, { slots }) => () => h('a', { href: p.href }, slots.default?.()) }, router: {}, usePage: () => ({ props: {}, url: '/workspace/jarvis' }), Head: { render: () => null } },
        },
        globals: { URLSearchParams, window: { addEventListener: noop, removeEventListener: noop }, document: { documentElement: { lang: 'en' }, getElementById: () => null } },
    });
    const m = mount(await loader.load('resources/js/Pages/Personal/Jarvis.vue'), { open });
    await settle(12);
    const button = (words) => m.find((n) => n.tag === 'button' && textIn(n).includes(words))[0];
    const press = async (words) => { assert.ok(button(words), `no button "${words}"`); await button(words).props.onClick?.({ preventDefault: noop }); await settle(12); };
    const submit = async (words) => { // the form that holds the button with these words
        const form = m.find((n) => n.tag === 'form' && textIn(n).includes(words)).at(-1);
        await form.props.onSubmit({ preventDefault: noop });
        await settle(12);
    };
    const type = async (text) => { m.find((n) => n.tag === 'textarea' && n.props['aria-label'] === 'Say or type something')[0].props.onInput({ target: { value: text } }); await settle(3); };
    const clean = () => {
        assert.deepEqual(m.errors, []);
        assert.deepEqual([...m.text().matchAll(/\bc_[a-z]+\.[a-z0-9_]+|\{[a-z_]+\}/g)].map((x) => x[0]), []);
    };

    return { m, calls, posts, press, button, submit, type, clean };
}
const has = (m, n) => m.text().includes(`line ${n}.`);

test('the last used assistant opens at its newest messages, and a message sent keeps the older ones', async () => {
    const { m, calls, press, button, submit, type, clean } = await show();
    clean();
    assert.ok(has(m, 120) && !has(m, 60));
    assert.ok(m.text().includes('Organization: Harbor Club'));
    await press('Show older messages');
    assert.deepEqual(calls.at(-1).slice(0, 2), ['GET', '/assistant-conversations/c-a1?before=m61']);
    assert.ok(has(m, 1) && has(m, 120));
    assert.equal(button('Show older messages'), undefined, 'the start is reached');
    await type('hello');
    await submit('Send');
    assert.deepEqual(calls.find((c) => c[0] === 'POST'), ['POST', '/assistant-conversations/c-a1/messages', { message: 'hello' }]);
    assert.ok(has(m, 1) && has(m, 122));
    assert.equal(button('Show older messages'), undefined);
    clean();
});

test('search, pin, archive and the conversation of the assistant button', async () => {
    const { m, calls, press, submit, clean } = await show();
    m.find((n) => n.tag === 'input' && n.props.type === 'search')[0].props['onUpdate:modelValue']('net work');
    await submit('Search');
    assert.equal(calls.at(-1)[1], '/assistants/shelf?q=net+work');
    await press('Clear the search');
    await press('Pin Network');
    assert.deepEqual(calls.find((c) => c[0] === 'PUT'), ['PUT', '/assistants/a1/mark', { pinned: true }]);
    await press('Put Minutes in the archive');
    assert.deepEqual(calls.filter((c) => c[0] === 'PUT').at(-1), ['PUT', '/assistants/a2/mark', { archived: true }]);
    await press('Archive (2)');
    assert.equal(calls.at(-1)[1], '/assistants/shelf?archived=1');
    await press('Back to the list');
    await press('Your assistant');
    assert.ok(m.text().includes('drawer words'));
    clean();
});

test('an approval card is decided for its own conversation', async () => {
    const reply = { text: 'I need your yes.', approval: { id: 'p1', title: 'Restart the router', risk: 'high' }, page: { title: 'Notes', link: '/workspace/notes' } };
    const { m, posts, press, submit, type, clean } = await show({ answer: (p) => (p.endsWith('/messages') ? { reply, data: { id: 'c-a1', title: 'First talk', can_talk: true }, assistant: NET, messages: span(63, 122), older: true, meter: null } : undefined) });
    await type('restart it');
    await submit('Send');
    assert.ok(m.text().includes('Restart the router'));
    assert.equal(m.find((n) => n.tag === 'a' && n.props.href === '/workspace/notes').length, 1);
    clean();
    await press('Approve');
    assert.deepEqual(posts, [['/workspace/overlay/decide', 'POST', { id: 'p1', approve: true, conversation: 'c-a1' }]]);
    clean();
});

test('a template fills the form, and an organization gets only the starts that fit it', async () => {
    const { m, calls, press, submit, clean, button } = await show({ open: { make: true } });
    clean();
    await press('Network administrator');
    await submit('Make the assistant');
    const body = calls.find((c) => c[0] === 'POST' && c[1] === '/assistants')[2];
    assert.deepEqual([body.name, body.template, body.tool_groups, body.keep, body.owner_kind], ['Network administrator', 'network', ['network'], 'kept', undefined]);
    assert.ok(body.directive.length > 40);
    await press('New assistant');
    assert.ok(button('Writer'));
    m.find((n) => n.tag === 'select')[0].props['onUpdate:modelValue']('organization:o1');
    await settle(4);
    assert.equal(button('Writer'), undefined);
});

test('a throwaway conversation starts with its first message, and one button keeps it', async () => {
    const T = { ...NET, id: 'a9', name: null, keep: 'throwaway' };
    let kept = false;
    const at = () => ({ data: { id: 'c9', title: 'Quick', updated_at: '2027-02-10T12:00:00Z', can_talk: true, can_manage: true }, assistant: { ...T, keep: kept ? 'kept' : 'throwaway' }, messages: [msg(1)], older: false, meter: null, reply: {} });
    const { m, calls, press, submit, type, clean, button } = await show({ answer: (p, method) => {
        if (p === '/conversations') return { data: { id: 'c9', assistant_id: 'a9' } };
        if (p.includes('c9')) return at();
        if (p === '/assistants/a9' && method === 'PATCH') { kept = true; return { data: T }; }

        return undefined;
    } });
    await press('Throwaway conversation');
    assert.ok(!calls.some((c) => c[0] === 'POST'), 'nothing is saved before the first message');
    await type('one question');
    await submit('Send');
    assert.deepEqual(calls.filter((c) => c[0] === 'POST').map((c) => c.slice(1)), [['/conversations', { keep: 'throwaway' }], ['/assistant-conversations/c9/messages', { message: 'one question' }]]);
    assert.ok(m.text().includes('deleted after 7 days without use'));
    await press('Keep it');
    assert.deepEqual(calls.find((c) => c[0] === 'PATCH'), ['PATCH', '/assistants/a9', { keep: 'kept' }]);
    assert.equal(button('Keep it'), undefined);
    clean();
});

test('the details show the setup, the memories, the size and the people, and only a change is saved', async () => {
    const { m, calls, posts, press, submit, clean } = await show();
    await press('Details');
    for (const words of ['The router is in the hall.', '500', 'The last summary was not made', 'Follow my setting', 'Local model (tiny)', 'Network tools']) assert.ok(m.text().includes(words), words);
    clean();
    const subject = m.find((n) => n.tag === 'input' && n.props.maxlength === '200')[0];
    subject.props['onUpdate:modelValue']('The machines at home');
    await settle(3);
    const form = m.find((n) => n.tag === 'form' && textIn(n).includes('What it is told every time'))[0];
    await form.props.onSubmit({ preventDefault: noop });
    await settle(12);
    assert.deepEqual(calls.find((c) => c[0] === 'PATCH'), ['PATCH', '/assistants/a1', { subject: 'The machines at home' }]);
    await press('Read');
    assert.deepEqual(posts.at(-1).slice(0, 2), ['/assistant-conversation/summaries/s1', 'GET']);
    assert.ok(m.text().includes('They set the router up.'));

    // A shared assistant that this person does not manage: its people show, and no change is offered.
    await press('Minutes');
    assert.ok(m.text().includes('Ben') && m.text().includes('The people of Harbor Club who use this assistant read what is said here.'));
    assert.equal(m.find((n) => n.tag === 'button' && textIn(n).includes('Delete this assistant')).length, 0);
    clean();
});

test('when the right ends, the conversation leaves the screen and the page says so', async () => {
    let out = false;
    const { m, calls, submit, type, clean } = await show({ open: { assistant: 'a2' }, answer: (p) => {
        if (out && p.startsWith('/assistants/shelf')) return { ...SHELF, data: [NET] };
        if (out && p.endsWith('/messages')) throw Object.assign(new Error('Conversation not found.'), { status: 404 });

        return undefined;
    } });
    assert.ok(has(m, 120));
    out = true;
    await type('are we done');
    await submit('Send');
    assert.ok(m.text().includes('Conversation not found.'));
    assert.ok(!has(m, 120), 'the shared words are gone from the screen');
    assert.ok(!m.text().includes('Harbor Club'));
    assert.ok(calls.at(-1)[1].startsWith('/assistants/shelf'));
    clean();
});
