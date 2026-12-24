// node --experimental-vm-modules --test tests/js/discordRolesPicker.test.mjs
//
// Wave S, lane social: the officer links a level to a Discord role by name. The box reads the
// servers and the roles with the bot of the organization. When Discord gives no list, the officer
// types the IDs. The component mounts with stub modules and a made-up answer of the server.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import * as Vue from 'vue';
import { compileScript, parse } from '@vue/compiler-sfc';

const FILE = 'resources/js/Components/Organizations/DiscordRoles.vue';
const source = readFileSync(new URL(`../../${FILE}`, import.meta.url), 'utf8');
const element = (tag, text = '') => Vue.markRaw({ tag, text, children: [], parent: null, props: {} });
const renderer = Vue.createRenderer({
    createElement: (tag) => element(tag), createText: (t) => element('#text', t), createComment: (t) => element('#comment', t),
    insert(el, parent, anchor) {
        el.parent = parent;
        const at = anchor ? parent.children.indexOf(anchor) : -1;
        if (at >= 0) parent.children.splice(at, 0, el); else parent.children.push(el);
    },
    remove(el) { if (el.parent) el.parent.children.splice(el.parent.children.indexOf(el), 1); },
    patchProp(el, key, old, value) { el.props[key] = value; },
    setText: (el, t) => { el.text = t; }, setElementText: (el, t) => { el.text = t; el.children = []; },
    parentNode: (el) => el.parent, nextSibling: (el) => el.parent?.children[el.parent.children.indexOf(el) + 1] ?? null,
});
const nodes = (n) => [n, ...n.children.flatMap(nodes)];
const text = (el) => (el.text || el.children.map(text).join('')).trim();
const settle = async () => { for (let i = 0; i < 20; i++) await new Promise((r) => setImmediate(r)); };

async function mount(answer) {
    const calls = [];
    const slot = (props, { slots }) => Vue.h('div', [slots.default?.(), slots.control?.({ id: props.id, describedBy: null })]);
    const Field = { props: ['id', 'label', 'hint'], setup: (props, ctx) => () => Vue.h('div', { label: props.label }, [slot(props, ctx)]) };
    const Btn = { setup: (_, { slots, attrs }) => () => Vue.h('button', attrs, slots.default?.()) };
    const Link = { props: ['href'], setup: (p, { slots }) => () => Vue.h('a', { href: p.href }, slots.default?.()) };
    const { descriptor, errors } = parse(source, { filename: FILE });
    assert.deepEqual(errors, []);
    const context = vm.createContext({ console, encodeURIComponent });
    const mod = new vm.SourceTextModule(compileScript(descriptor, { id: 'dr', inlineTemplate: true }).content, { context });
    await mod.link((name) => {
        const values = name === 'vue' ? { ...Vue, vModelText: {}, vModelSelect: {} }
            : name === 'vue-i18n' ? { useI18n: () => ({ t: (k) => k }) }
            : name === '@/lib/csrf' ? { csrfFetch: async (url, o = {}) => { calls.push(url); const [ok, body] = answer(url, o); return { ok, json: async () => body }; } }
            : name === '@inertiajs/vue3' ? { Link }
            : { default: name.endsWith('Field.vue') ? Field : name.endsWith('Btn.vue') ? Btn : { render: () => null } };
        return new vm.SyntheticModule(Object.keys(values), function () { for (const [k, v] of Object.entries(values)) this.setExport(k, v); }, { context });
    });
    await mod.evaluate();
    const at = element('root');
    renderer.createApp(mod.namespace.default, { organization: { id: 'o1', officer: true } }).mount(at);
    nodes(at).find((n) => n.tag === 'details').props.onToggle({ target: { open: true } });
    await settle();
    const field = (label) => nodes(at).filter((n) => n.props.label === `c_zo_sites.${label}`);
    const choices = (label) => nodes(field(label)[0]).filter((n) => n.tag === 'option').map(text);
    return { at, calls, field, choices };
}
const view = (levels, accounts = [{ id: 'bot1', name: 'Club bot', roles_on: true }]) => ({ ready: true, member: false, mine: {}, manage: true, levels, accounts, given: 0, problems: [] });
const level = (over = {}) => ({ id: 'l1', name: 'Gold', guild_id: '', role_id: '', account_id: '', ...over });

test('one bot and one server are taken, and the role is chosen by name', async () => {
    const page = await mount((url) => [true, url.includes('guild_id=g1') ? { items: [{ id: 'r2', name: 'Gold friend' }, { id: 'r1', name: 'Silver friend' }], message: '' }
        : url.includes('/choices') ? { items: [{ id: 'g1', name: 'Garden server' }], message: '' } : view([level()])]);
    assert.deepEqual(page.calls, ['/organizations/o1/discord-roles', '/organizations/o1/discord-roles/choices?account_id=bot1&guild_id=', '/organizations/o1/discord-roles/choices?account_id=bot1&guild_id=g1']);
    assert.deepEqual(page.choices('dr_f_server'), ['c_zo_sites.dr_server_choose', 'Garden server']);
    assert.deepEqual(page.choices('dr_f_role_name'), ['c_zo_sites.dr_role_choose', 'Gold friend', 'Silver friend']);
    assert.equal(page.field('dr_f_guild').length, 0, 'no ID is typed when the list is there');
    assert.equal(text(nodes(page.at).find((n) => n.tag === 'summary')), 'c_zo_sites.dr_title_officer');
});

test('a saved role that Discord did not name stays in the list', async () => {
    const page = await mount((url) => [true, url.includes('/choices') ? { items: [{ id: 'x1', name: 'Other' }], message: '' } : view([level({ guild_id: 'g9', role_id: 'r9', account_id: 'bot1' })])]);
    assert.deepEqual(page.choices('dr_f_server'), ['c_zo_sites.dr_server_choose', 'Other', 'g9']);
    assert.deepEqual(page.choices('dr_f_role_name'), ['c_zo_sites.dr_role_choose', 'Other', 'r9']);
});

test('when Discord refuses, the reason shows and the IDs can be typed', async () => {
    const page = await mount((url) => (url.includes('/choices') ? [true, { items: [], message: 'Discord refused the bot token.' }] : [true, view([level()])]));
    assert.ok(nodes(page.at).some((n) => text(n) === 'Discord refused the bot token.'));
    assert.equal(page.field('dr_f_guild').length, 1);
    assert.equal(page.field('dr_f_role').length, 1);
});

test('with no bot account the page links to the accounts of the organization', async () => {
    const page = await mount(() => [true, view([level()], [])]);
    assert.ok(nodes(page.at).some((n) => n.tag === 'a' && n.props.href === '/organizations/o1?section=accounts#org-accounts'));
    assert.equal(page.calls.length, 1);
});
