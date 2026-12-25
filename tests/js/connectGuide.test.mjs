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
const signup = readFileSync(new URL('../../resources/js/Components/Connect/SignupStep.vue', import.meta.url), 'utf8'); // W-1120: the step "I have no account yet"
const section = readFileSync(new URL('../../resources/js/Components/Organizations/OrgAccountsSection.vue', import.meta.url), 'utf8');

test('the page: one heading, every outside link in a new tab, no password box, no fixed text', () => {
    assert.equal((vue.match(/<h[1-6]\b/g) || []).length, 1);
    assert.match(vue, /<h2 id="cg-h" ref="heading" tabindex="-1">/);
    for (const [link] of vue.matchAll(/<a [^>]*:href="(?:s|f|step\.choice)\.[a-z_]+"[^>]*>/g)) assert.match(link, /target="_blank" rel="noopener noreferrer"/);
    assert.ok(!/type="password"/.test(vue + section + signup));
    const words = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_connectguide.json', import.meta.url), 'utf8'));
    const used = new Set([...(vue + section + signup).matchAll(/c_connectguide\.([a-z0-9_]+)'/g)].map((m) => m[1]));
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

async function page(g, answers, search = '', more = {}) {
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
    const m = mount(await loader.load('resources/js/Components/Connect/ConnectGuide.vue'), () => ({ guide: props.guide, ...more }));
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

const twoParts = (more = {}) => guide({
    kind: 'payments', service: 'stripe', name: 'Stripe', sign_in: false, choose: [], test_ok: 'Stripe accepts the key.', done: ['People can pay you.'], done_links: [],
    provider_steps: [{ text: 'Copy the secret key.' }, { text: 'Go back to Statecraft.' }, { text: 'Paste the address.', copies: true, copy: null, after: true }],
    fields: [{ key: 'key', label: 'Secret key', required: true, value: '', secret: true, kept: false }, { key: 'signing', label: 'Signing secret', required: true, value: '', secret: true, kept: false, after: true }], ...more,
});

test('a guide in two parts: the address comes after the first save, and the test waits for the second one', () => {
    const g = twoParts(), at = (x, id) => cg.stepWaits(cg.guideSteps(x, 1).find((s) => s.id === id), x);
    assert.deepEqual(ids(g), ['need', 'provider', 'values', 'provider-2', 'values-2', 'test', 'done']);
    assert.deepEqual([at(g, 'provider-2'), at(g, 'test')], ['save', 'save']);
    const half = twoParts({ saved: true, fields: g.fields.map((f) => ({ ...f, kept: !f.after })) });
    assert.deepEqual([at(half, 'provider-2'), at(half, 'values-2'), at(half, 'test'), at(half, 'done')], ['', '', 'save_2', 'save_2']);
    assert.equal(cg.guideSteps(half, 1)[cg.resumeAt(cg.guideSteps(half, 1), half, { ticks: ['need', 'provider'] })].id, 'provider-2', 'the person comes back to the second part');
    const step = cg.guideSteps(half, 1).find((s) => s.id === 'values-2');
    assert.deepEqual(cg.missing(half, {}, { step }), ['signing']);
    assert.deepEqual(cg.saveBody(half, { signing: ' made-up ' }, '', { step }), { owner_type: 'user', owner_id: 'u1', signing: 'made-up' });
    assert.deepEqual([cg.guideUrls(g).save, cg.testBody(g)], ['/connections/payments/accounts/stripe', { owner_type: 'user', owner_id: 'u1', guide: true }]);
    const choir = twoParts({ owner: { type: 'organization', id: 'o1', label: 'Choir' } });
    assert.equal(cg.isOrgAccount(choir), false, 'payments of an organization have no account name and no uses');
    assert.equal(cg.saveBody(choir, { key: 'x' }).owner_type, 'organization');
});

test('the person saves the key, copies the address, saves the last value and tests', async (t) => {
    globalThis.document = { activeElement: null }; // Vue asks which box has the focus when a typed value changes
    t.after(() => { delete globalThis.document; });
    cg.keepPlace(twoParts(), 'values', ['need', 'provider']);
    let good = true;
    const w = await page(twoParts(), (url) => ({ body: url.endsWith('/check') ? (good ? { ok: true, message: 'Accepted. No notice yet.', fix: 'Make a test payment.' } : { ok: false, message: 'Refused.', fix: 'Copy the key again.' }) : {} }));
    assert.match(w.m.text(), /Enter the values.*Secret key/);
    assert.ok(!w.m.text().includes('Signing secret'));
    const type = async (words) => { w.m.find((n) => n.tag === 'input')[0].props.onInput?.({ target: { value: words } }); w.m.find((n) => n.tag === 'input')[0].props['onUpdate:modelValue']?.(words); await w.settle(); };
    await type('sk_test_madeup0000');
    const first = w.submit();
    const g = twoParts();
    w.props.guide = { ...g, saved: true, provider_steps: g.provider_steps.map((s) => (s.copies ? { ...s, copy: 'https://box.example.org/pay/notice/x' } : s)), fields: g.fields.map((f) => ({ ...f, kept: !f.after })) };
    await first;
    assert.deepEqual(w.calls[0], ['PUT', '/connections/payments/accounts/stripe', { owner_type: 'user', owner_id: 'u1', key: 'sk_test_madeup0000' }]);
    assert.match(w.m.text(), /Now do these steps at Stripe.*https:\/\/box\.example\.org\/pay\/notice\/x/);
    assert.ok(!w.m.text().includes('Copy the secret key.'), 'the steps of the first part are done');
    await w.press('I did these steps');
    await type('made-up-signing');
    const second = w.submit();
    w.props.guide = { ...w.props.guide, fields: w.props.guide.fields.map((f) => ({ ...f, kept: true })) };
    await second;
    assert.deepEqual(w.calls.filter((c) => c[0] === 'PUT')[1][2], { owner_type: 'user', owner_id: 'u1', signing: 'made-up-signing' });
    await w.press('Test now');
    assert.match(w.m.text(), /Stripe accepts the key\..*What to do:.*Make a test payment/);
    assert.ok(cg.keptPlace(w.props.guide).ticks.includes('test'));
    good = false;
    await w.press('Test now');
    assert.match(w.m.text(), /It does not work yet\..*What to do:.*Copy the key again/);
    assert.ok(!cg.keptPlace(w.props.guide).ticks.includes('test'), 'a refused test is not marked as done');
    assert.deepEqual(w.m.errors, []);
});

test('an outside money connection says what the box never does, and a key file is chosen and never shown', async (t) => {
    globalThis.document = { activeElement: null };
    t.after(() => { delete globalThis.document; });
    const PEM = '-----BEGIN PRIVATE KEY-----\nTUFERVVQ\n-----END PRIVATE KEY-----'; // made up
    const bank = (more = {}) => guide({ kind: 'payments', service: 'standin_bank', name: 'Stand-in Bank', rule: 'This box never holds your money.', sign_in: false, choose: [], done: ['You see it.'], done_links: [],
        fields: [{ key: 'server', label: 'Server address', required: true, value: '', secret: false, kept: false, placeholder: 'https://' }, { key: 'key', label: 'Key file', required: true, value: '', secret: true, file: true, kept: false }], ...more });
    const first = await page(bank(), () => ({ body: {} }));
    assert.match(first.m.text(), /This box never holds your money\./);

    cg.keepPlace(bank(), 'values', ['need', 'provider']);
    const w = await page(bank(), () => ({ body: {} }));
    assert.match(w.m.text(), /Key file.*No file is chosen\./);
    assert.equal(w.m.find((n) => n.props.type === 'password').length, 0);
    const input = w.m.find((n) => n.tag === 'input' && n.props.type === 'file')[0];
    const choose = async (name, text, size = text.length) => { await input.props.onChange({ target: { files: [{ name, size, text: async () => text }] } }); await w.settle(); };
    await choose('photo.pem', 'not a key');
    assert.match(w.m.text(), /This is not a private key file\./);
    await choose('large.pem', PEM, 9000);
    assert.match(w.m.text(), /This file is too large/);
    await choose('list.json', '{"name":"a"}');
    assert.match(w.m.text(), /This is not a private key file\./);
    await choose('exchange.json', JSON.stringify({ name: 'organizations/a/apiKeys/b', privateKey: PEM }));
    assert.match(w.m.text(), /The file exchange\.json is chosen\./);
    await choose('app.pem', PEM);
    assert.match(w.m.text(), /The file app\.pem is chosen\. Its text stays hidden\./);
    assert.ok(!w.m.text().includes('TUFERVVQ'));
    assert.ok(!(localStorage.dump() + sessionStorage.dump()).includes('TUFERVVQ'), 'the key is not kept in the browser');
    w.m.find((n) => n.tag === 'input' && n.props.type === 'text')[0].props['onUpdate:modelValue']?.('https://pay.example.test');
    await w.settle();
    await w.submit();
    assert.deepEqual(w.calls[0], ['PUT', '/connections/payments/accounts/standin_bank', { owner_type: 'user', owner_id: 'u1', server: 'https://pay.example.test', key: PEM }]);

    const kept = bank({ saved: true, fields: bank().fields.map((f) => ({ ...f, kept: !!f.file, value: f.file ? '' : 'https://pay.example.test' })) });
    const again = await page(kept, () => ({ body: {} }), '?at=values');
    assert.match(again.m.text(), /A key file is kept\. Choose no file to keep it\./);
    assert.deepEqual([...first.m.errors, ...w.m.errors, ...again.m.errors], []);
});

test('a person uses a key they stored before; an organization and payments do not get the list', async () => {
    const secrets = [{ id: 's7', name: 'My old key' }];
    cg.keepPlace(facebook(), 'values', ['need', 'provider']);
    const w = await page(facebook(), () => ({ http: 204, body: null }), '', { secrets });
    assert.match(w.m.text(), /Or use a key you stored before.*My old key/);
    const list = w.m.find((n) => n.tag === 'select')[0];
    list.props['onUpdate:modelValue']('s7');
    await w.settle();
    await w.submit();
    assert.deepEqual(w.calls[0][2], { config: { client_id: '555' }, secret_id: 's7', secret_value: null });
    const o = org(), g = facebook({ owner: o.owner, uses: o.uses });
    cg.keepPlace(g, 'values', []);
    assert.ok(!(await page(g, () => ({ body: {} }), '', { secrets })).m.text().includes('My old key'));
    cg.keepPlace(twoParts(), 'values', []);
    assert.ok(!(await page(twoParts(), () => ({ body: {} }), '', { secrets })).m.text().includes('My old key'));
    assert.deepEqual(w.m.errors, []);
});

test('a mailbox: the save opens the page of the stored password, and the device remembers it until the end', async () => {
    const box = (more = {}) => guide({ kind: 'mailbox', service: 'mail_imap', name: 'your mail provider', sign_in: false, choose: [], done: [], done_links: [],
        fields: [{ key: 'host', label: 'Mail server', required: true, value: 'mail.example.test' }, { key: 'secret', label: 'Password', required: true, value: '', secret: true, kept: false }], ...more });
    const secrets = [{ id: 'm1', name: 'a@example.test' }];
    cg.keepPlace(box(), 'values', ['need', 'provider']);
    const w = await page(box(), () => ({ body: { id: 'm1' } }), '', { secrets });
    assert.match(w.m.text(), /Or use a mailbox you stored before/);
    w.m.find((n) => n.tag === 'select')[0].props['onUpdate:modelValue']('m1');
    await w.settle();
    await w.press('Use this one');
    assert.deepEqual(w.calls, [['VISIT', '/connections/setup/mail_imap?mailbox=m1']]);
    const again = await page(box(), () => ({ body: {} }), '', { secrets });
    assert.deepEqual(again.calls, [['VISIT', '/connections/setup/mail_imap?mailbox=m1']], 'the person comes back to the same mailbox');
    assert.deepEqual(cg.testBody(box({ secret_id: 'm1' })), { secret_id: 'm1' });
    assert.deepEqual([...w.m.errors, ...again.m.errors], []);
});

test('the pages around the guide: payments open it, the bot opens its roles, a stream key is not sent to a check', () => {
    const read = (p) => readFileSync(new URL(`../../resources/js/${p}`, import.meta.url), 'utf8');
    const pay = read('Pages/Personal/Payments.vue');
    assert.match(pay, /`\/connections\/payments\/\$\{p\.id\}\/setup\?/);
    assert.ok(!/SecretInput|signing: /.test(pay), 'the keys are entered in the guide only');
    assert.match(pay, /css\/cga\/box-space\.css/, 'the cards of the page keep their look');
    assert.match(section, /a\.connected && a\.service_id === 'discord_bot'.*#discord-roles-\$\{organizationId\}/);
    assert.match(read('Components/Organizations/DiscordRoles.vue'), /foldId = `discord-roles-\$\{props\.organization\.id\}`/);
    assert.match(read('Pages/Personal/Services.vue'), /p\.reach === 'stream' \? 'svc_saved_stream' : p\.reach \? 'cns_svc_saved'/);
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
            '@/Components/Sharing/WhoCanSee.vue': slots('i'), '@/Components/Flows/FlowStart.vue': slots('i'),
            '@/composables/useSetupSubmit': { useSetupSubmit: () => ({ error: { value: '' }, busy: { value: false }, send() {} }) },
            '@inertiajs/vue3': { Head: () => null, Link: { props: ['href'], setup: (p, { slots: s }) => () => h('a', { href: p.href }, s.default?.()) }, usePage: () => ({ props: {} }), router: { reload() {}, visit() {} } },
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

test('the setup page shows the guide of a payment provider and of a mailbox, and not the old steps', async () => {
    const pay = await whole('resources/js/Pages/Personal/ServiceSetup.vue', { family: 'service', recipe: 'stripe', provider: null, guide: twoParts({ owner: { type: 'household', id: 'h1', label: 'Our home' } }) });
    assert.deepEqual(pay.m.errors, []);
    assert.match(pay.m.text(), /For Our home.*What you need before you start/);
    const box = guide({ kind: 'mailbox', service: 'mail_imap', name: 'your mail provider', sign_in: false, choose: [], done: [], done_links: [], fields: [{ key: 'host', label: 'IMAP server', required: true, value: '' }, { key: 'secret', label: 'App password', required: true, value: '', secret: true }] });
    const mail = await whole('resources/js/Pages/Personal/ServiceSetup.vue', { family: 'node', recipe: 'mail_imap', guide: box, mailboxes: [{ id: 'm1', name: 'Mine' }] });
    assert.deepEqual(mail.m.errors, []);
    assert.match(mail.m.text(), /What you need before you start/);
    assert.equal(mail.m.find((n) => (n.props.class || '').includes?.('wz-layout')).length, 1, 'one list of steps');
});

test('the payments page shows each provider with its state and opens the guide for the chosen holder', async () => {
    const provider = { id: 'stripe', name: 'Stripe', modes: [], events: [] };
    const view = { holder: { type: 'organization', id: 'o1', label: 'Choir' }, audiences: ['public'], kinds: ['payment_link'], handles: [], buttons: [], reports: [], providers: [provider, { ...provider, id: 'paypal', name: 'PayPal' }],
        accounts: [{ id: 'p1', provider: 'stripe', mode: 'test', key_hint: '0000', signing_set: false, notice_url: 'https://box.example.org/pay/notice/x', payer_names: false, running: 0 }] };
    const { m } = await whole('resources/js/Pages/Personal/Payments.vue', { holders: [view.holder], view });
    assert.deepEqual(m.errors, []);
    for (const p of ['stripe', 'paypal']) assert.ok(m.find((n) => n.tag === 'a' && n.props.href === `/connections/payments/${p}/setup?owner_type=organization&owner_id=o1`).length, p);
    assert.equal(m.find((n) => n.tag === 'button' && deep(n).includes('Test the key now')).length, 1, 'only a connected provider has a test');
});

test('a crypto address is text with its coin and a copy button, and a provider that signs nothing asks for no signing value', async () => {
    const view = { holder: { type: 'user', id: 'u1', label: 'Ann' }, audiences: ['private'], kinds: ['crypto'], handles: [{ id: 'h1', kind: 'crypto', label: 'Coins', text: 'Bitcoin: bc1qexample', url: null }], buttons: [], reports: [],
        providers: [{ id: 'mollie', name: 'Mollie', modes: [], events: [], signing: false }], accounts: [{ id: 'p1', provider: 'mollie', mode: 'test', key_hint: '0000', signing_set: false, notice_at: null, running: 0 }] };
    const { m } = await whole('resources/js/Pages/Personal/Payments.vue', { holders: [view.holder], view });
    assert.deepEqual(m.errors, []);
    assert.match(m.text(), /Bitcoin.*bc1qexample.*Use this address only for Bitcoin/);
    assert.equal(m.find((n) => n.tag === 'bdi' && n.props.dir === 'ltr' && deep(n).includes('bc1qexample')).length, 1);
    assert.equal(m.find((n) => n.tag === 'button' && n.props['aria-label'] === 'Copy the address of Coins').length, 1);
    assert.match(m.text(), /No payment notice arrived yet\. Make a test payment\./);
    assert.doesNotMatch(m.text(), /signing (value|secret)/i);
});

test('the pay page names the provider of the button', async () => {
    const { m } = await whole('resources/js/Pages/Pay/Button.vue', { button: { id: 'b1', name: 'Seeds', owner: 'Ann', provider: 'btcpay', provider_name: 'BTCPay Server', amount: '5.00', currency: 'EUR', interval: 'once', suggested: [] } });
    assert.deepEqual(m.errors, []);
    assert.match(m.text(), /Continue to BTCPay Server/);
});
