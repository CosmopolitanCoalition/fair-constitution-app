// node --experimental-vm-modules --test tests/js/savedChatPage.test.mjs
//
// Row W-1113: the Assistant page mounted, with a stub in place of the network. A long chat opens at its
// newest messages, "Show older messages" adds the page before them, and a message sent keeps both.
// The model list is the connections of the person. No raw key and no unfilled {name} shows.
import assert from 'node:assert/strict';
import test from 'node:test';
import { h } from 'vue';
import * as answeredBy from '../../resources/js/lib/answeredBy.js';
import * as savedChat from '../../resources/js/lib/savedChat.js';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

const noop = () => {};
const textIn = (n) => (n.text ?? '') + (n.children || []).map(textIn).join('');
const msg = (n) => ({ id: `m${n}`, role: n % 2 ? 'user' : 'assistant', body: `line ${n}.`, created_at: '2027-02-10T12:00:00Z' });
const span = (a, b) => Array.from({ length: b - a + 1 }, (_, i) => msg(a + i));
const data = { id: 'c1', title: 'Network', role_text: 'You are my network administrator.', brain: 'subkey:9', turns: 60, tokens_in: 5, tokens_out: 6, compacted_count: 40, fold_state: 'failed', summary: 'They planned.' };
const brains = [{ key: 'local', name: 'the local model', model: 'tiny' }, { key: 'rules', name: 'the built-in rules', model: null }];

async function show() {
    const calls = [];
    const wapi = async (path, method = 'GET', body = null) => {
        calls.push([method, path, body && JSON.parse(JSON.stringify(body))]);
        if (path === '/conversations') return { data: [{ id: 'c1', title: 'Network', channel: 'chat' }] };
        if (path.includes('?before=m61')) return { messages: span(1, 60), older: false };
        if (path.endsWith('/messages')) return { data, brains, messages: span(63, 122), older: true };
        if (method === 'PATCH') return { data, brains };

        return { data, brains, messages: span(61, 120), older: true };
    };
    const loader = createLoader({
        stubs: {
            '@/lib/workspaceApi': { wapi, parseTs: (v) => new Date(v) },
            '@/lib/answeredBy': { ...answeredBy },
            '@/lib/savedChat': { ...savedChat },
            '@/lib/spokenAct': { useSpoken: noop },
            '@/Components/Me/MePage.vue': { default: { setup: (_, { slots }) => () => h('main', null, [slots.actions?.(), slots.default?.()]) } },
        },
        globals: { window: { addEventListener: noop, removeEventListener: noop }, document: { documentElement: { lang: 'en' } } },
    });
    const m = mount(await loader.load('resources/js/Pages/Personal/Jarvis.vue'), {});
    await settle(8);
    const button = (words) => m.find((n) => n.tag === 'button' && textIn(n).includes(words))[0];
    const press = async (words) => { await button(words).props.onClick({ preventDefault: noop }); await settle(8); };

    return { m, calls, press, button };
}
const has = (m, n) => m.text().includes(`line ${n}.`);

test('a long chat opens at its newest messages and gives the older ones on request', async () => {
    const { m, calls, press, button } = await show();
    assert.deepEqual(m.errors, []);
    assert.ok(has(m, 120) && ! has(m, 60));
    assert.ok(m.text().includes('The last summary was not made. All messages are still here.'));
    await press('Show older messages');
    assert.deepEqual(calls.at(-1).slice(0, 2), ['GET', '/conversations/c1?before=m61']);
    assert.ok(has(m, 1) && has(m, 120));
    assert.equal(button('Show older messages'), undefined, 'the start of the chat is reached');

    // A message sent: the pages that were read stay on the screen.
    const input = m.find((n) => n.tag === 'input' && n.props.class === 'field-input')[0];
    input.props['onUpdate:modelValue']('hello');
    await settle(4);
    await m.find((n) => n.tag === 'form').at(-1).props.onSubmit({ preventDefault: noop });
    await settle(8);
    assert.deepEqual(calls.find((c) => c[0] === 'POST'), ['POST', '/conversations/c1/messages', { message: 'hello' }]);
    assert.ok(has(m, 1) && has(m, 122));
    assert.equal(button('Show older messages'), undefined);
    assert.deepEqual([...m.text().matchAll(/\bc_[a-z]+\.[a-z0-9_]+|\{[a-z_]+\}/g)].map((x) => x[0]), []);
});

test('the chat settings list the connections of the person, and a new role leaves a lost connection alone', async () => {
    const { m, calls, press } = await show();
    await press('Chat settings');
    const options = m.find((n) => n.tag === 'option').map(textIn);
    assert.deepEqual(options, ['Follow my setting', 'Local model (tiny)', 'Built-in rules, no model', 'subkey:9']);
    await m.find((n) => n.tag === 'form')[0].props.onSubmit({ preventDefault: noop });
    await settle(6);
    assert.deepEqual(calls.at(-1), ['PATCH', '/conversations/c1', { role_text: 'You are my network administrator.' }]);
});
