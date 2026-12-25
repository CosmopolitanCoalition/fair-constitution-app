// node --experimental-vm-modules --test tests/js/assistantRecordPage.test.mjs
//
// Row W-1113: the public record of the assistants of a community, mounted for a reader with no account,
// and the form with which a manager puts the next person in charge of a sensitive matter.
import assert from 'node:assert/strict';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

globalThis.document ??= { activeElement: null };
const textIn = (n) => (n.text ?? '') + (n.children || []).map(textIn).join('');
const box = { setup: (_, { slots }) => () => h('section', null, [slots.intro?.(), slots.actions?.(), slots.default?.()]) };
const Link = { props: ['href'], setup: (p, { slots }) => () => h('a', { href: p.href }, slots.default?.()) };
const load = async (file, props, wapi = null) => {
    const loader = createLoader({
        stubs: {
            '@/lib/workspaceApi': { wapi, parseTs: (v) => new Date(v) },
            '@/Layouts/AppShellV2.vue': { default: box },
            '@/Components/Community/CivicPage.vue': { default: { props: ['title', 'area'], setup: (p, { slots }) => () => h('main', null, [h('h1', null, p.title), slots.intro?.(), slots.actions?.(), slots.default?.()]) } },
            '@inertiajs/vue3': { Link, router: {}, usePage: () => ({ props: {}, url: '/' }), Head: { render: () => null } },
        },
        globals: { URLSearchParams, window: {}, document: { documentElement: { lang: 'en' } } },
    });
    const m = mount(await loader.load(file), props);
    await settle(12);
    assert.deepEqual(m.errors, []);
    return m;
};

test('a reader with no account reads the messages, goes to older ones and sees no word of a sensitive matter', async () => {
    const m = await load('resources/js/Pages/Jurisdictions/AssistantRecord.vue', {
        place: { id: 'p1', name: 'Riverton', slug: 'riverton' },
        assistants: [{ id: 'a1', name: 'Helper', subject: 'Bridges' }],
        open: { id: 'a1', name: 'Helper', subject: 'Bridges', directive: 'Explain the bridges.', conversations: [{ id: 'c1', readable: true, title: 'The bridge', updated_at: '2027-02-10T12:00:00Z' }, { id: 'c2', readable: false, title: null, updated_at: null }] },
        conversation: { id: 'c1', title: 'The bridge', older: true, newest: false, messages: [{ id: 'm9', role: 'user', text: 'When does it open?', speaker: 'Bo', at: '2027-02-10T12:00:00Z' }, { id: 'm10', role: 'assistant', text: 'At nine.', speaker: null, at: '2027-02-10T12:00:01Z' }] },
    });
    const words = textIn(m.root);
    for (const w of ['Assistants of Riverton', 'Explain the bridges.', 'Bo · ', 'When does it open?', 'Helper · ', 'At nine.', 'Sensitive']) assert.ok(words.includes(w), w);
    assert.doesNotMatch(words, /c_assistants\.|\{\w+\}/);
    const links = m.find((n) => n.tag === 'a').map((n) => n.props.href);
    assert.ok(links.includes('/jurisdictions/riverton/assistants?assistant=a1&conversation=c1&before=m9'));
    assert.ok(links.includes('/jurisdictions/riverton/assistants?assistant=a1&conversation=c1'));
    assert.ok(!links.some((l) => l.includes('c2')));
    assert.equal(m.find((n) => ['form', 'textarea', 'input'].includes(n.tag)).length, 0, 'the record is read only');
});

test('a manager puts the next person in charge of a matter with nobody in charge', async () => {
    const posts = [];
    let vacant = true;
    const wapi = async (path, method = 'GET', body = null) => {
        if (method === 'POST') { posts.push([path, body]); vacant = false; return {}; }
        if (path.endsWith('/people')) return { data: [{ id: 'u2', name: 'Ben', relation: 'officer', can_manage: true }, { id: 'u3', name: 'Dee', relation: 'member', can_manage: false }] };
        return { data: [{ id: 'c1', sensitive: false, can_read: true }, { id: 'c9', sensitive: true, can_read: false, ...(vacant ? { charge_open: true, since: '2027-02-10T12:00:00Z' } : {}) }] };
    };
    const thread = { assistant: { id: 'a1', owner: { name: 'Harbor Club' }, can_manage: true, can_talk: false, public_record: false }, conversation: null, messages: [] };
    const m = await load('resources/js/Components/Assistant/Sessions/AssistantPeople.vue', { thread }, wapi);
    assert.match(textIn(m.root), /A matter with nobody in charge.*Who is in charge now\?/);
    const select = m.find((n) => n.tag === 'select')[0];
    assert.ok(!textIn(select).includes('Dee'), 'only a person who manages the assistant can be named');
    select.props['onUpdate:modelValue']('u2');
    await settle(4);
    await m.find((n) => n.tag === 'form')[0].props.onSubmit({ preventDefault() {} });
    await settle(12);
    assert.deepEqual(JSON.parse(JSON.stringify(posts)), [['/assistants/a1/conversations/c9/charge', { person: 'u2' }]]);
    assert.doesNotMatch(textIn(m.root), /nobody in charge/);
});
