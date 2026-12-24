/* Repairs after the live check of the demo: the accounts page of an organization and the guided setup. */
import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import * as cg from '../../resources/js/lib/connectGuide.js';
import { spaceOfUrl } from '../../resources/js/lib/spaces.js';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import * as shell from '../../resources/js/lib/displayShell.js';
import * as backoff from '../../resources/js/lib/pollBackoff.js';

const store = () => { const m = new Map(); return { getItem: (k) => m.get(k) ?? null, setItem: (k, v) => m.set(k, String(v)), removeItem: (k) => m.delete(k) }; };
beforeEach(() => { globalThis.localStorage = store(); globalThis.sessionStorage = store(); });
const { h, reactive } = await import('vue');
const link = { props: ['href'], setup: (p, { slots }) => () => h('a', { href: p.href }, slots.default?.()) };
const all = (n) => [n, ...n.children.flatMap(all)];

test('a guided setup shows the space of its owner', () => {
    const at = '/connections/services/facebook/setup';
    assert.equal(spaceOfUrl(at), 'me');
    assert.equal(spaceOfUrl(at + '?owner=organization&id=o1&account=a1'), 'organizations');
    assert.equal(spaceOfUrl('/connections/payments?owner_type=organization&owner_id=o1'), 'organizations');
    assert.equal(spaceOfUrl('/connections/payments/stripe/setup?owner_type=household&owner_id=h1'), 'household');
    assert.equal(spaceOfUrl(at + '?owner=user'), 'me');
});

test('the head of the page names the same space as the frame', async () => {
    const head = async (url) => {
        const loader = createLoader({ stubs: { '@inertiajs/vue3': { Head: { render: () => null }, Link: link, usePage: () => ({ url, props: {} }) } }, globals: { URLSearchParams } });
        const m = mount(await loader.load('resources/js/Components/Me/MePage.vue'), { title: 'Connect Facebook' });
        await settle();
        assert.deepEqual(m.errors, []);
        return [m.find((n) => String(n.props.class).includes('me-page'))[0].props.class, m.text()];
    };
    const [cls, text] = await head('/connections/services/facebook/setup?owner=organization&id=o1');
    assert.match(cls, /sp-organizations/);
    assert.match(text, /^\s*Organizations/);
    assert.match((await head('/connections/services/facebook/setup'))[0], /sp-me/);
});

test('the title and the text of an alert are two lines', async () => {
    const alerts = [{ id: 'n1', level: 'info', title: 'A guide for your new role', body: 'You act for an organization.' }];
    const loader = createLoader({
        stubs: { '@/lib/displayShell': shell, '@/lib/pollBackoff': backoff, '@/lib/voiceSounds.js': { playSound() {} }, '@/Components/Timers/TimerStrip.vue': { default: { render: () => null } } },
        globals: { fetch: async () => ({ ok: true, json: async () => ({ alerts }) }), localStorage, AbortSignal: {}, window: { addEventListener() {}, removeEventListener() {} },
            document: { visibilityState: 'visible', addEventListener() {}, removeEventListener() {} } },
    });
    const m = mount(await loader.load('resources/js/Components/Display/DisplayAlerts.vue'), {});
    await settle();
    const lines = m.find((n) => n.tag === 'p').map((p) => all(p).filter((n) => n.type === 'text').map((n) => n.text).join('').trim());
    assert.ok(lines.some((l) => l.endsWith('A guide for your new role')), lines.join('|'));
    assert.ok(lines.includes('You act for an organization.'));
    m.unmount();
});

test('the accounts stand first, and the blocks below wait for the list', async () => {
    const file = 'resources/js/Pages/Organizations/OrgDetail.vue', drawn = [], stubs = {};
    const ready = {};
    for (const [, name, spec] of readFileSync(file, 'utf8').matchAll(/^import (\w+) from '([^']+\.vue)'/gm)) {
        stubs[spec] = { default: { inheritAttrs: false, setup: (_, { slots, attrs }) => { drawn.push(name); ready[name] = attrs.onReady; return () => h('i', { block: name }, slots.default?.()); } } };
    }
    const page = reactive({ url: '/organizations/o1?section=accounts', props: { auth: { user: { id: 'u1' } }, flash: {}, errors: {} } });
    stubs['@inertiajs/vue3'] = { Link: link, Head: { render: () => null }, usePage: () => page, router: { get() {}, post() {} }, useForm: (d) => reactive({ ...d, processing: false, errors: {} }) };
    const loader = createLoader({ stubs, globals: { document: {}, window: { location: { search: '?section=accounts' } }, URLSearchParams, localStorage } });
    const m = mount(await loader.load(file), {
        surface: { forms: [] }, organization: { id: 'o1', name: 'Guild', status: 'active', purpose: '', agent: null }, machine: [],
        ownership: { structure: 'member_owned', isCgc: false, stakes: [], memberCounts: {}, structureHistory: [] }, board: null,
        endorsements: { incoming: [], granted: [], total: 0 }, documents: [], contracts: [], myMembership: null, myWorker: null, jobs: [],
        can: { manage: true, join: false, registerWorker: false, cosign: false, steerEconomy: false },
    });
    await settle();
    const late = ['ReachSection', 'SupportHandles', 'OrgCredentialGrantsSection', 'OrgAssetsSection'];
    assert.ok(drawn.includes('OrgAccountsSection'), drawn.join());
    assert.deepEqual(drawn.filter((n) => late.includes(n)), []);
    ready.OrgAccountsSection();
    await settle();
    // The numbers of followers grow when they load. The pay buttons under them come after that.
    assert.deepEqual(drawn.filter((n) => late.includes(n)), ['ReachSection']);
    ready.ReachSection();
    await settle();
    const order = m.find((n) => n.props.block).map((n) => n.props.block).filter((n) => late.includes(n) || n === 'OrgAccountsSection');
    assert.deepEqual(order, ['OrgAccountsSection', ...late]);
});

const choice = (more = {}) => ({ at: 0, field: 'page_id', prompt: 'Which Page?', value: '1001', saves: true, refused: false, needs: [], ...more });
const guide = (more = {}) => ({
    owner: { type: 'organization', id: 'o1', label: 'Choir' }, service: 'facebook', name: 'Facebook Pages', need: [], note: null, provider_steps: [], fields: [], choose: [choice()],
    uses: null, sign_in: true, signed_in: true, saved: true, tested: false, testable: true, account: { id: 'a1', name: 'Main' }, secret_id: null, does: '', test_ok: 'It works.', done: 'Ready.', done_links: [], ...more,
});
const stepOf = (g) => cg.guideSteps(g, 1).find((s) => s.kind === 'choose');

test('the tick of a choice follows the last answer of the service', () => {
    assert.equal(cg.stepDone(stepOf(guide()), guide(), []), true);
    const no = guide({ choose: [choice({ refused: true })] });
    assert.equal(cg.stepDone(stepOf(no), no, ['choose-0']), false, 'an old tick of this device does not count');
    assert.deepEqual(cg.openChoices(no).map((c) => c.field), ['page_id']);
    assert.deepEqual(cg.openChoices(guide()), []);
});

test('a refused Page ID loses its tick after the test, and the page says which value was refused', async () => {
    const props = reactive({ guide: guide() });
    cg.keepPlace(props.guide, 'test', ['choose-0']);
    const loader = createLoader({
        stubs: {
            '@inertiajs/vue3': { Link: link, usePage: () => ({ props: {} }), router: { visit() {}, reload: ({ onFinish }) => { props.guide = guide({ choose: [choice({ refused: true })] }); onFinish(); } } },
            '@/lib/csrf': { csrfFetch: async () => ({ ok: true, status: 200, json: async () => ({ ok: false, message: 'The provider answered with 400.', items: [] }) }) },
        },
        globals: { window: { location: { search: '' } }, localStorage, sessionStorage, URLSearchParams, navigator: {} },
    });
    const m = mount(await loader.load('resources/js/Components/Connect/ConnectGuide.vue'), () => ({ guide: props.guide }));
    await settle();
    const words = (n) => all(n).filter((x) => x.type === 'text').map((x) => x.text).join('');
    const press = async (w) => { const b = m.find((n) => n.tag === 'button' && words(n).includes(w)); assert.ok(b.length, w + ': ' + m.text()); await b.at(-1).props.onClick(); await settle(); };
    await press('Test now');
    assert.match(m.text(), /The service refused this choice at the last test: Which Page\?/);
    await press('Choose now');
    assert.match(m.text(), /Facebook Pages refused 1001 at the last test/);
    assert.deepEqual(m.errors, []);
});
