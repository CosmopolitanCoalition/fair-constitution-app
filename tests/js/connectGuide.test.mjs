/* Lane guide-core: the state of the guided setup of a service (lib/connectGuide.js) and the page that draws it. */
import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import * as cg from '../../resources/js/lib/connectGuide.js';

const store = () => { const m = new Map(); return { getItem: (k) => m.get(k) ?? null, setItem: (k, v) => m.set(k, String(v)), removeItem: (k) => m.delete(k), dump: () => [...m.values()].join('|') }; };
beforeEach(() => { globalThis.localStorage = store(); globalThis.sessionStorage = store(); });

const guide = (more = {}) => ({
    owner: { type: 'user', id: 'u1', label: 'Ann' }, service: 'facebook', name: 'Facebook Pages', need: ['A Page.'], note: null,
    provider_steps: [{ text: 'Open your app.' }],
    fields: [{ key: 'client_id', required: true, value: '', secret: false, kept: false }, { key: 'secret', required: true, value: '', secret: true, kept: false }],
    choose: [{ at: 0, field: 'page_id', prompt: 'Which Page?', value: '', saves: true, needs: [] }],
    uses: null, sign_in: true, signed_in: false, saved: false, tested: false, testable: true, account: null, secret_id: null, ...more,
});
const org = (more = {}) => guide({ owner: { type: 'organization', id: 'o1', label: 'Choir' }, uses: { offered: [{ key: 'read' }, { key: 'post' }], on: ['read', 'post'] }, ...more });
const ids = (g, n = 1) => cg.guideSteps(g, n).map((s) => s.id);

test('one thing on each step, in one order, for a person and for an organization', () => {
    assert.deepEqual(ids(guide()), ['need', 'provider', 'values', 'sign_in', 'choose-0', 'test', 'done']);
    assert.deepEqual(ids(guide(), 2), ['owner', 'need', 'provider', 'values', 'sign_in', 'choose-0', 'test', 'done']);
    assert.deepEqual(ids(guide({ saved: true }), 2)[0], 'need', 'a saved connection has its owner');
    assert.deepEqual(ids(org(), 2), ['need', 'provider', 'values', 'uses', 'sign_in', 'choose-0', 'test', 'done']);
    assert.deepEqual(ids(org({ need: [], provider_steps: [], sign_in: false, choose: [], testable: false, uses: { offered: [{ key: 'stream' }], on: ['stream'] } })), ['values', 'done']);
});

test('a step waits for the save and for the sign-in', () => {
    const at = (g, id) => cg.stepWaits(cg.guideSteps(g, 1).find((s) => s.id === id), g);
    assert.equal(at(guide(), 'values'), '');
    assert.equal(at(guide(), 'sign_in'), 'save');
    assert.equal(at(guide({ saved: true }), 'sign_in'), '');
    assert.equal(at(guide({ saved: true }), 'choose-0'), 'sign_in');
    assert.equal(at(guide({ saved: true, signed_in: true }), 'choose-0'), '');
    assert.equal(at(guide({ saved: true, sign_in: false }), 'test'), '');
});

test('the person comes back to the same step, and after the sign-in to the next one', () => {
    const open = (g, o) => cg.guideSteps(g, 1)[cg.resumeAt(cg.guideSteps(g, 1), g, o)].id;
    assert.equal(open(guide()), 'need');
    assert.equal(open(guide(), { kept: 'provider' }), 'provider');
    assert.equal(open(guide(), { ticks: ['need', 'provider'] }), 'values');
    assert.equal(open(guide(), { kept: 'test' }), 'need', 'a step that cannot open yet is not opened');
    assert.equal(open(guide({ saved: true }), { kept: 'sign_in' }), 'sign_in', 'a refused sign-in stays');
    assert.equal(open(guide({ saved: true, signed_in: true }), { kept: 'sign_in' }), 'choose-0');
    assert.equal(open(guide({ saved: true, signed_in: true }), { asked: 'choose', kept: 'done' }), 'choose-0');
    assert.equal(open(guide({ saved: true, signed_in: true, choose: [] }), { asked: 'choose', kept: 'done' }), 'values');
});

test('the place is kept for each owner and account, and a key is never kept', () => {
    const g = guide();
    cg.keepPlace(g, 'values', ['need'], { guild_id: '7' });
    assert.deepEqual(cg.keptPlace(g), { step: 'values', ticks: ['need'], picks: { guild_id: '7' } }, 'the server a later list needs is kept too');
    assert.deepEqual(cg.keptPlace(org()), { step: '', ticks: [], picks: {} });
    cg.keepDraft(g, { client_id: '555', secret: 'made-up-secret' });
    assert.deepEqual(cg.keptDraft(g), { client_id: '555' });
    assert.ok(!(localStorage.dump() + sessionStorage.dump()).includes('made-up-secret'));
    cg.forgetPlace(g);
    assert.deepEqual([cg.keptPlace(g).step, cg.keptDraft(g)], ['', {}]);
    globalThis.localStorage = undefined;
    assert.deepEqual(cg.keptPlace(g), { step: '', ticks: [], picks: {} }, 'a browser with no store works');
});

test('what is sent: a person, a new account, a changed account and one choice', () => {
    assert.deepEqual(cg.missing(guide(), { client_id: ' ', secret: '' }), ['client_id', 'secret']);
    assert.deepEqual(cg.missing(guide({ fields: [{ key: 'secret', required: true, secret: true, kept: true }] }), {}), []);
    const saved = guide({ saved: true, secret_id: 's1', choose: [{ at: 0, field: 'page_id', value: '1001', saves: true }] });
    saved.fields[0].value = '555';
    assert.deepEqual(cg.saveBody(saved, { client_id: ' 556 ', secret: '' }), { config: { page_id: '1001', client_id: '556' }, secret_id: 's1', secret_value: null });
    assert.deepEqual(cg.choiceBody(saved, 'page_id', '1002'), { config: { client_id: '555', page_id: '1002' }, secret_id: 's1' });
    assert.deepEqual(cg.saveBody(org(), { client_id: '555', secret: 'made-up' }, ' Main '), { service: 'facebook', name: 'Main', config: { client_id: '555' }, client_secret: 'made-up' });
    const one = org({ account: { id: 'a1', name: 'Main' } });
    assert.equal(cg.saveBody(one, { client_id: '555' }, 'Main').service, undefined);
    assert.deepEqual(cg.choiceBody(one, 'page_id', '1002'), { config: { page_id: '1002' }, names: { page_id: '' } });
    assert.deepEqual([cg.guideUrls(org()).method, cg.guideUrls(one).method, cg.guideUrls(one).signIn], ['POST', 'PATCH', '/organizations/o1/accounts/a1/connect?from=guide']);
    assert.equal(cg.choicesUrl(one, { at: 1 }, { guild_id: '7', x: '' }), '/organizations/o1/accounts/a1/choices?choice=1&picks%5Bguild_id%5D=7');
    assert.deepEqual(cg.openChoices(guide()).map((c) => c.field), ['page_id']);
});

test('the services of an organization stand in groups and are found by words', () => {
    const s = [{ id: 'a', name: 'Alpha', does: 'Posts.', group: 'social' }, { id: 'b', name: 'Beta', does: 'Live.', group: 'live' }];
    assert.deepEqual(cg.serviceGroups(s, { accounts: 'Accounts', live: 'Live', social: 'Social' }).map((g) => g.id), ['live', 'social']);
    assert.deepEqual(cg.serviceGroups(s, { live: 'Live', social: 'Social' }, 'post').map((g) => g.services[0].id), ['a']);
});

const vue = readFileSync(new URL('../../resources/js/Components/Connect/ConnectGuide.vue', import.meta.url), 'utf8');
const section = readFileSync(new URL('../../resources/js/Components/Organizations/OrgAccountsSection.vue', import.meta.url), 'utf8');

test('the page: one heading, every outside link in a new tab, no password box, no fixed text', () => {
    assert.equal((vue.match(/<h[1-6]\b/g) || []).length, 1);
    assert.match(vue, /<h2 id="cg-h" ref="heading" tabindex="-1">/);
    for (const [link] of vue.matchAll(/<a [^>]*:href="(?:s|f|step\.choice)\.[a-z_]+"[^>]*>/g)) assert.match(link, /target="_blank" rel="noopener noreferrer"/);
    assert.ok(!/type="password"/.test(vue + section));
    const words = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_connectguide.json', import.meta.url), 'utf8'));
    const used = new Set([...(vue + section).matchAll(/c_connectguide\.([a-z_]+)'/g)].map((m) => m[1]));
    for (const k of used) assert.ok(k in words, k);
    for (const k of ['owner', 'need', 'provider', 'values', 'uses', 'sign_in', 'choose', 'test', 'done']) assert.ok(`s_${k}` in words, k);
    for (const k of Object.keys(words)) assert.ok(used.has(k) || /^(s_|h_|wait_)/.test(k), `${k} is used by no page`);
});

test('the accounts of an organization open the guide, and the section has no form of its own for an account', () => {
    assert.match(section, /\/connections\/services\/\$\{s\.id\}\/setup\?owner=organization/);
    assert.ok(!/client_secret|<select/.test(section));
});

/* ---- The page itself, mounted with the texts of the Facebook file. */
const FILE = JSON.parse(readFileSync(new URL('../../resources/guides/connect/facebook.json', import.meta.url), 'utf8'));
const facebook = (more = {}) => guide({
    need: FILE.need, provider_steps: FILE.provider_steps.map((s) => ({ ...s, copies: !!s.copy, copy: s.copy === 'redirect_uri' ? 'https://box.example.org/back' : s.copy })),
    fields: [{ key: 'client_id', ...FILE.fields.client_id, required: true, value: '555', secret: false, kept: false }, { key: 'secret', ...FILE.fields.secret, required: true, value: '', secret: true, kept: !!more.saved }],
    choose: [{ at: 0, field: 'page_id', prompt: FILE.choose[0].prompt, fallback_where: FILE.choose[0].fallback_where, fallback_link: FILE.choose[0].fallback_link, value: '', saves: true, needs: [] }],
    test_ok: FILE.test.ok, done: FILE.done, done_links: FILE.done_links, does: 'Pages.', ...more,
});

async function page(g, answers, search = '') {
    const { h, reactive } = await import('vue');
    const { createLoader, mount, settle } = await import('./lib/sfcMount.mjs');
    const calls = [], props = reactive({ guide: g });
    const loader = createLoader({
        stubs: {
            '@inertiajs/vue3': { Link: { props: ['href'], setup: (p, { slots }) => () => h('a', { href: p.href }, slots.default?.()) }, usePage: () => ({ props: {} }),
                router: { reload: ({ onFinish }) => onFinish(), visit: (to, { onFinish }) => { calls.push(['VISIT', to]); onFinish(); } } },
            '@/lib/csrf': { csrfFetch: async (url, o) => { calls.push([o.method, url, o.body && JSON.parse(o.body)]); const a = answers(url, o.method); return { ok: (a.http || 200) < 400, status: a.http || 200, json: async () => a.body }; } },
        },
        globals: { window: { location: { search } }, localStorage, sessionStorage, URLSearchParams, navigator: {} },
    });
    const m = mount(await loader.load('resources/js/Components/Connect/ConnectGuide.vue'), () => ({ guide: props.guide }));
    await settle();
    const press = async (words) => {
        const b = m.find((n) => (n.tag === 'button' && !(n.props.class || '').includes('wz-step')) && deep(n).includes(words))[0];
        assert.ok(b, `no button "${words}" in: ${m.text()}`);
        await b.props.onClick?.({ preventDefault() {} });
        await settle();
    };
    const submit = async () => { await m.find((n) => n.tag === 'form')[0].props.onSubmit({ preventDefault() {}, stopPropagation() {} }); await settle(); };
    return { m, calls, props, press, submit, settle };
}
const deep = (n) => (n.type === 'text' ? n.text : n.children.map(deep).join(''));

test('a new person walks from what is needed to the values; each step at Meta has its link and its Copy button', async () => {
    const { m, press, submit, calls } = await page(facebook(), () => ({ http: 422, body: { message: 'App ID is required.' } }));
    assert.deepEqual(m.errors, []);
    assert.match(m.text(), /What you need before you start/);
    await press('Next');
    assert.match(m.text(), /Do these steps at Facebook Pages/);
    const out = m.find((n) => n.tag === 'a' && n.props.target === '_blank');
    assert.deepEqual(out.map((a) => a.props.href), FILE.provider_steps.map((s) => s.link).filter(Boolean));
    assert.match(m.text(), /https:\/\/box\.example\.org\/back/);
    await press('I did these steps');
    assert.match(m.text(), /App ID.*Where to find it.*App secret/);
    await submit();
    assert.match(m.text(), /Fill in this box/, 'an empty key is named at its box');
    assert.equal(calls.length, 0);
    assert.deepEqual(m.errors, []);
});

test('after the sign-in the person picks a Page by its name, tests it and reads the reason of a refusal', async () => {
    const g = facebook({ saved: true, signed_in: true, secret_id: 's1' });
    cg.keepPlace(g, 'sign_in', []);
    let ok = false;
    const w = await page(g, (url) => (url.includes('/choices') ? { body: { ok: true, items: [{ id: '1001', name: 'River Page' }], message: null } }
        : url.endsWith('/check') ? { body: ok ? { ok: true, message: '' } : { ok: false, message: 'The provider answered with 400.', said: 'No permission.', fix: 'Sign in again.' } } : { http: 204, body: null }));
    assert.match(w.m.text(), /Which Page does Statecraft use for posts and live video\?.*River Page/);
    await w.submit();
    assert.deepEqual(w.calls.find((c) => c[0] === 'PUT')[2], { config: { client_id: '555', page_id: '1001' }, secret_id: 's1', names: { page_id: 'River Page' } });
    assert.match(w.m.text(), /Test the connection/);
    await w.press('Test now');
    assert.match(w.m.text(), /Facebook Pages said: No permission\..*What to do:.*Sign in again\./);
    ok = true;
    await w.press('Test now');
    assert.match(w.m.text(), new RegExp(FILE.test.ok));
    await w.press('Next');
    assert.match(w.m.text(), /Facebook Pages is connected.*Write a post in Statecraft/);
    assert.deepEqual(w.m.errors, []);
});

test('an organization saves a new account and goes on with its uses', async () => {
    const o = org(), g = facebook({ owner: o.owner, uses: { offered: [{ key: 'read', label: 'Read the account' }, { key: 'post', label: 'Publish posts' }], on: ['read'] } });
    g.fields[1].required = false;
    cg.keepPlace(g, 'values', ['need', 'provider']);
    const w = await page(g, () => ({ http: 201, body: { id: 'a1' } }));
    assert.match(w.m.text(), /For Choir.*Name of the account in this organization/);
    const visit = w.submit();
    w.props.guide = { ...g, saved: true, account: { id: 'a1', name: 'Facebook Pages' } };
    await visit;
    assert.deepEqual([w.calls[0][0], w.calls[0][1], w.calls[0][2].service], ['POST', '/organizations/o1/accounts', 'facebook']);
    assert.ok(w.calls.some((c) => c[0] === 'VISIT' && c[1].endsWith('owner=organization&id=o1&account=a1')));
    assert.match(w.m.text(), /What may the organization use this account for\?.*Publish posts/);
    assert.deepEqual(w.m.errors, []);
});

test('an empty list says what to do, a failed sign-in is told as one, and a key with no test is not said to work', async () => {
    const g = facebook({ saved: true, signed_in: true, choose: [{ ...facebook().choose[0], value: '1001' }] });
    const w = await page(g, (url) => (url.includes('/choices') ? { body: { ok: true, items: [], message: null } } : { body: { ok: true, reason: 'no_test', message: 'The key is saved.' } }), '?at=choose');
    assert.match(w.m.text(), /gave an empty list\. Sign in again and allow everything/);
    assert.equal(w.m.find((n) => n.tag === 'details')[0].props.open, true);
    await w.press('Choose later');
    await w.press('Test now');
    assert.match(w.m.text(), /The key is saved\./);
    assert.ok(!w.m.text().includes(FILE.test.ok));

    const again = await page(facebook({ saved: true, signed_in: true, sign_in_failed: true, sign_in_fix: 'Copy the App secret again.' }), () => ({ body: {} }));
    assert.match(again.m.text(), /Sign in at Facebook Pages/);
    await again.press('Check the values');
    assert.match(again.m.text(), /Enter the values/);

    const open = await page(facebook({ saved: true, signed_in: true, tested: true }), () => ({ body: {} }), '?at=done');
    assert.match(open.m.text(), /Not chosen yet: Which Page/, 'the last step names a choice that is open');
    assert.deepEqual([...w.m.errors, ...again.m.errors, ...open.m.errors], []);
});

/* ---- A service that is used in two ways: LinkedIn, the own profile or a Page. */
const LI = JSON.parse(readFileSync(new URL('../../resources/guides/connect/linkedin.json', import.meta.url), 'utf8'));
const linkedin = (more = {}) => guide({
    service: 'linkedin', name: 'LinkedIn', ask: { ...LI.ask, value: 'profile' }, need: LI.need,
    provider_steps: LI.provider_steps.map((s) => ({ ...s, copies: !!s.copy, copy: s.copy ? 'https://box.example.org/back' : null })),
    fields: [{ key: 'client_id', ...LI.fields.client_id, required: true, value: more.saved ? 'old' : '', secret: false, kept: false }, { key: 'secret', ...LI.fields.secret, required: true, value: '', secret: true, kept: !!more.saved }],
    choose: [{ at: 0, field: 'page_id', for: 'page', prompt: LI.choose[0].prompt, fallback_where: LI.choose[0].fallback_where, value: '', saves: true, needs: [] }],
    test_ok: LI.test.ok, done: LI.done, done_links: LI.done_links, does: 'Posts.', secret_id: more.saved ? 's1' : null, ...more,
});

test('the first question decides the steps, and another answer later starts the values again', () => {
    const own = cg.answered(linkedin(), {}), pg = cg.answered(linkedin(), { post_as: 'page' });
    assert.deepEqual(ids(own), ['ask', 'need', 'provider', 'values', 'sign_in', 'test', 'done']);
    assert.deepEqual(ids(pg), ['ask', 'need', 'provider', 'values', 'sign_in', 'choose-0', 'test', 'done']);
    assert.ok(!JSON.stringify(own.provider_steps).includes('Community Management API'));
    assert.ok(!JSON.stringify(pg.provider_steps).includes('Share on LinkedIn'), 'the two apps are not mixed');
    assert.deepEqual(cg.saveBody(pg, { client_id: '7', secret: 'made-up' }).config, { post_as: 'page', client_id: '7' });

    const g = linkedin({ saved: true, signed_in: true, tested: true });
    assert.equal(cg.answered(g, {}).signed_in, true);
    const moved = cg.answered(g, { post_as: 'page' });
    assert.deepEqual([moved.saved, moved.signed_in, moved.tested, moved.fields[0].value, moved.fields[1].kept], [false, false, false, '', false]);
    assert.deepEqual(cg.missing(moved, { client_id: '', secret: '' }), ['client_id', 'secret']);
});

test('the person chooses a LinkedIn Page first, reads the steps for a Page, and the answer is saved with the values', async () => {
    const { m, press, submit, calls } = await page(linkedin(), () => ({ http: 204, body: null }));
    assert.deepEqual(m.errors, []);
    assert.match(m.text(), /Where do your posts go on LinkedIn\?.*My own profile.*A LinkedIn Page/);
    const radio = m.find((n) => n.tag === 'input' && n.props.value === 'page')[0];
    (radio.props['onUpdate:modelValue'] || radio.props.onChange)('page');
    await submit();
    assert.match(m.text(), /Until LinkedIn says yes/);
    await press('Next');
    assert.match(m.text(), /Community Management API/);
    assert.ok(!m.text().includes('Share on LinkedIn'));
    await press('I did these steps');
    assert.equal(calls.length, 0);
    assert.deepEqual(m.errors, []);
});

test('a change of the answer clears the values of the other app, and the way back brings the saved ones', async () => {
    const { m, press, submit } = await page(linkedin({ saved: true }), () => ({ http: 204, body: null }));
    const choose = async (way) => {
        const radio = m.find((n) => n.tag === 'input' && n.props.value === way)[0];
        (radio.props['onUpdate:modelValue'] || radio.props.onChange)(way);
        await submit();
    };
    const go = async (label) => { m.find((n) => n.tag === 'button' && deep(n).includes(label))[0].props.onClick(); await new Promise((r) => setTimeout(r, 5)); };
    const shown = () => cg.keptDraft(linkedin()).client_id;
    await go('Where posts go');
    await choose('page');
    await press('Next'); await press('I did these steps');
    assert.equal(shown(), '');
    await go('Where posts go');
    await choose('profile');
    await go('Bring the values back');
    assert.equal(shown(), 'old');
    assert.deepEqual(m.errors, []);
});

async function whole(path, props, body, search = '') {
    const { h } = await import('vue');
    const { createLoader, mount, settle } = await import('./lib/sfcMount.mjs');
    const slots = (tag) => ({ default: { setup: (p, { slots: s }) => () => h(tag, [s.intro?.(), s.default?.()]) } });
    const loader = createLoader({
        stubs: {
            '@inertiajs/vue3': { Link: { props: ['href'], setup: (p, { slots: s }) => () => h('a', { href: p.href }, s.default?.()) }, usePage: () => ({ props: {} }), router: { reload() {}, visit() {} } },
            '@/lib/csrf': { csrfFetch: async () => ({ ok: true, status: 200, json: async () => body }) },
            '@/lib/workspaceApi': { parseTs: (v) => v }, '@/Components/Me/MePage.vue': slots('main'), '@/Components/Frame/FrameCard.vue': slots('section'),
            '@/Components/Sharing/QrCode.vue': slots('i'), '@/lib/setupHelp.json': { default: { services: {} } }, '@/lib/accountsKeys.js': { OWNER_ICON: {}, OWNER_SPACE: {} },
            '@/lib/setupRecipes': { RECIPES: {}, NODE_RECIPES: {}, COMMON_KINDS: [] },
        },
        globals: { window: { location: { search } }, localStorage, sessionStorage, URLSearchParams, navigator: {} },
    });
    const m = mount(await loader.load(path), props);
    await settle();
    return { m, settle };
}

test('the setup page of a service opens for an organization with no connection of the person', async () => {
    const o = org();
    const { m } = await whole('resources/js/Pages/Personal/ServiceSetup.vue', { family: 'service', recipe: 'facebook', provider: null, guide: facebook({ owner: o.owner, uses: o.uses }) });
    assert.deepEqual(m.errors, []);
    assert.match(m.text(), /Pages\..*For Choir.*What you need before you start/);
});

test('the section of the organization: a list of services that opens guides, the test, the settings and the payments', async () => {
    const id = 'o1', account = { id: 'a1', name: 'Main', service_name: 'Facebook Pages', kind: 'oauth', connected: true, connected_by: 'Ann', uses: ['read'], uses_offered: ['read', 'post'], note: null, testable: true, settings: { client_id: '555', page_id: '1001' }, guide: '/connections/services/facebook/setup?owner=organization&id=o1&account=a1' };
    const view = { can_manage: true, can_use: true, payments_href: '/connections/payments?owner_type=organization&owner_id=o1', uses: [{ key: 'read' }, { key: 'post' }, { key: 'stream' }], groups: { live: 'Live', social: 'Social' },
        services: [{ id: 'facebook', name: 'Facebook Pages', does: 'Posts.', group: 'social', note: null }], accounts: [account, { ...account, id: 'a2', name: 'Key', kind: 'key', testable: false }] };
    const { m, settle } = await whole('resources/js/Components/Organizations/OrgAccountsSection.vue', { organizationId: id }, view);
    assert.deepEqual(m.errors, []);
    assert.equal(m.find((n) => n.tag === 'button' && deep(n).includes('Test the account')).length, 1);
    assert.ok(m.find((n) => n.tag === 'a' && n.props.href === account.guide + '&at=choose').length);
    assert.ok(m.find((n) => n.props.href === view.payments_href).length);
    assert.ok(!m.text().includes('555') && m.text().includes('1001'), 'the chosen Page is shown and the app id is not');
    // The test of an account can read its name: the list is read again, and the place of a post shows one time.
    Object.assign(account, { goes_to: 'This goes out on the Facebook Page 1001.' });
    view.ok = true;
    await m.find((n) => n.tag === 'button' && deep(n).includes('Test the account'))[0].props.onClick();
    await settle();
    assert.equal(m.text().split('Page 1001').length - 1, 1);
    await m.find((n) => n.tag === 'button' && deep(n).includes('Connect an account'))[0].props.onClick();
    await settle();
    assert.ok(m.find((n) => n.tag === 'a' && n.props.href === '/connections/services/facebook/setup?owner=organization&id=o1').length);
    assert.match(m.text(), /WhatsApp is not in this list/);
    assert.deepEqual(m.errors, []);
});
