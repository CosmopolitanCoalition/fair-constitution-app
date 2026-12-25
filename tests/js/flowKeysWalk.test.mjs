// node --experimental-vm-modules --test tests/js/flowKeysWalk.test.mjs
//
// Rows W-1106, W-1107, W-0750, W-1046, W-1104, W-1105, W-0543, W-0606: the guides whose one missing part is
// a key or a sign-in of the person, on the flow page, walked step by step in practice and in real
// mode. The network is a stub with the shapes of app/Services/Flows/Box/KeysGuide.php.
//   - every step resolves to a screen, leaves its loading words, and draws no raw key;
//   - a job with a key opens its own page, and no guide has a field for a key;
//   - each guide has its button on its page.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
const FLOWS = ['discord-roles', 'site-search', 'move-site', 'take-payments', 'first-broadcast', 'second-account', 'toolkit-printing', 'open-accounts'];
const CAT = englishCatalogue();
const BOX = Object.fromEntries(Object.entries(CAT).filter(([k]) => k.startsWith('c_flow_keys.')).map(([k, v]) => [k.slice(12), v]));

/* ---- The read services, in the shapes their PHP services answer. ---- */
const PICKS = { 'keys.orgs': {}, 'books.orgs': {}, 'keys.sites': {}, 'keys.owners': { type: 'organization' } };
function reply(service) {
    const r = { service, status: 'read' };
    if (PICKS[service]) return { ...r, lines: [], items: [{ id: 'x-1', name: 'Garden club', keep: PICKS[service], line: { key: 'ke_item', args: { name: 'Garden club' } } }] };
    if (/^(keys|move|books)\.[a-z]+$/.test(service)) return { ...r, done: false, words: 'Not connected yet.', page: '/connections/payments' };
    throw new Error('no shape for ' + service);
}

const noop = () => {};
function network(def, run) {
    const log = [];
    const sent = [];
    const ok = (body) => ({ ok: true, status: 200, json: async () => body });
    async function fetch(url, opts = {}) {
        const method = opts.method || 'GET';
        const u = new URL(url, 'http://box');
        log.push(method + ' ' + u.pathname);
        if (method !== 'GET' && opts.body) sent.push([u.pathname, JSON.parse(opts.body)]);
        const step = u.pathname.match(/\/steps\/([a-z0-9-]+)$/)?.[1];
        if (method === 'GET' && step) return ok(reply(def.steps.find((x) => x.id === step).read.service, run.mode));
        const body = opts.body ? JSON.parse(opts.body) : {};
        if (u.pathname.endsWith('/answer')) {
            run.answers = { ...run.answers, [body.step]: body.answer };
            return ok({ ...run });
        }
        const act = u.pathname.match(/\/acts\/([a-z0-9-]+)$/)?.[1];
        if (act) {
            const rec = { status: 'accepted', practice: run.mode === 'practice', service: 'x', words: 'Done.' };
            run.acts = { ...run.acts, [act]: rec };
            return ok({ act: rec, again: false, ...run });
        }
        return ok({ ...run });
    }
    return { fetch, log, sent, reads: () => log.filter((l) => l.startsWith('GET ') && l.includes('/steps/')).length };
}

async function page(net) {
    const loader = createLoader({
        stubs: {
            '@/lib/csrf.js': { csrfFetch: (url, opts) => net.fetch(url, opts) },
            '@/i18n/index.js': { i18n: { global: { locale: { value: 'en' } } } },
            '@/firstStart/sound.js': { watchSpeech: noop, unlockAudio: noop, blip: noop, hush: noop, silence: noop, speak: async () => {} },
        },
        globals: {
            window: { addEventListener: noop, removeEventListener: noop, matchMedia: () => ({ matches: true }), location: { pathname: '/flows/x', assign: noop } },
            document: { documentElement: { classList: { add: noop, remove: noop }, dataset: {} }, getElementById: () => null },
            localStorage: { getItem: () => null, setItem: noop },
            navigator: { clipboard: { writeText: async () => {} } },
            URL,
            TextEncoder,
        },
    });
    const screens = {};
    for (const f of readdirSync(new URL('../../resources/js/Pages/Flows/screens/', import.meta.url))) {
        screens['./screens/' + f] = { default: await loader.load('resources/js/Pages/Flows/screens/' + f) };
    }
    loader.context.__glob = () => screens;
    return loader.load('resources/js/Pages/Flows/Run.vue');
}

const runOf = (id, at, mode, extra = {}) => ({ id: 'run-1', flow: id, version: 1, mode, subject: '', at, answers: {}, acts: {}, pass: 1, finished: false, path: [], ...extra });
const LOADING = new Set([BOX.bx_loading, CAT['c_flow.loading']]);
function rawKeys(text) {
    const out = [];
    for (const m of text.matchAll(/\b(?:c_[a-z0-9_]+\.)?[a-z][a-z0-9]*(?:_[a-z0-9]+)+\b/g)) out.push(m[0]);
    for (const m of text.matchAll(/\{[a-z_]+\}/g)) out.push(m[0]);
    return out;
}
const answersFor = (id, step) => ({ org: { id: 'x-1', name: 'Garden club' }, site: { id: 'x-1', name: 'Garden club' }, owner: { id: 'x-1', type: 'organization', name: 'Garden club' },
    use: { value: 'gift' }, way: { value: ['arrive', 'keys', 'names', 'live'].includes(step) ? 'in' : 'out' }, which: { value: json('resources/flows/' + id + '.json').steps.find((s) => s.id === 'which')?.options[0].value }, test: { status: step === 'not-yet' ? 'refused' : 'accepted' } });

async function show(id, at, mode, answers = answersFor(id, at)) {
    const def = json('resources/flows/' + id + '.json');
    const run = runOf(id, at, mode, { answers: { ...answers } });
    const net = network(def, run);
    const P = await page(net);
    const m = mount(P, { definition: def, run: { ...run } });
    await settle(12);
    return { m, net, def };
}

for (const id of FLOWS) {
    for (const mode of ['practice', 'real']) {
        test(`${id} (${mode}): every step resolves, leaves its loading words and shows no raw key`, async () => {
            const def = json('resources/flows/' + id + '.json');
            const problems = [];
            for (const s of def.steps) {
                const answers = answersFor(id, s.id);
                const { m, net } = await show(id, s.id, mode, answers);
                const text = m.text();
                const where = `${id}/${s.id} (${s.kind}${s.screen ? ' ' + s.screen : ''})`;
                if (m.errors.length) problems.push(where + ': ' + m.errors.map((e) => e.message).join('; '));
                if (!m.find((n) => n.props.id === 'fs-h').length) problems.push(where + ': no screen title');
                for (const w of LOADING) if (w && text.includes(w)) problems.push(where + ': still shows "' + w + '"');
                const raw = rawKeys(text);
                if (raw.length) problems.push(where + ': raw text ' + raw.join(', '));
                if (net.reads() !== (s.read ? 1 : 0)) problems.push(where + ': ' + net.reads() + ' reads');
                m.unmount();
            }
            assert.deepEqual(problems, []);
        });
    }
}

test('a job with a key opens its own page, and no guide has a field', async () => {
    for (const [id, step] of [['discord-roles', 'bot'], ['site-search', 'account'], ['move-site', 'keys'], ['take-payments', 'provider'], ['first-broadcast', 'key'], ['second-account', 'second'], ['toolkit-printing', 'account']]) {
        const { m } = await show(id, step, 'real');
        assert.ok(m.find((n) => n.tag === 'a' && n.props.href === '/connections/payments').length, id);
        assert.equal(m.find((n) => n.tag === 'input').length, 0, id);
        assert.ok(m.text().includes(BOX.bx_secret), id);
        m.unmount();
        assert.ok(json('resources/flows/' + id + '.json').steps.every((s) => !s.fields && !s.act?.sealed), id);
    }
});

test('each guide has its button on its page', () => {
    for (const [file, surface, flow] of [['Components/Organizations/DiscordRoles', 'organizations.discord-roles', 'discord-roles'], ['Components/Sites/SearchServicesCard', 'sites.search', 'site-search'], ['Components/Sites/ToolkitPrintCard', 'sites.toolkits', 'toolkit-printing'],
        ['Components/Sites/SiteMoveOut', 'sites.move', 'move-site'], ['Pages/Personal/Sites', 'settings.sites', 'move-site'],
        ['Pages/Organizations/OpenAccounts', 'organizations.open-accounts', 'open-accounts'], ['Pages/Personal/Payments', 'connections.payments', 'take-payments'], ['Pages/Personal/StreamIn', 'broadcasts.send', 'first-broadcast']]) {
        assert.ok(read('resources/js/' + file + '.vue').includes(`surface="${surface}" flow="${flow}"`), file);
        assert.ok(json('resources/flows/' + flow + '.json').launch.some((l) => l.surface === surface), flow);
    }
    // W-1107: the setup of the search account stays on the card when a connection exists.
    assert.equal(read('resources/js/Components/Sites/SearchServicesCard.vue').split('/connections/services/search_console/setup').length, 3);
});

test('the words: "box", never "node", no long dash, short spoken lines', () => {
    for (const [k, v] of Object.entries(BOX)) {
        assert.doesNotMatch(v, /\bnodes?\b/i, k);
        assert.doesNotMatch(v, /[\u2013\u2014]/, k);
        if (k.endsWith('_say')) assert.ok(v.split(/\s+/).length <= 45, k);
    }
});
