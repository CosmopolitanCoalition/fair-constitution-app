// node --experimental-vm-modules --test tests/js/flowHomeWalk.test.mjs
//
// Lane GF5-C: the four home and personal flows (make-routine, pair-screen, invite-household,
// calendar-event) on the flow page (Pages/Flows/Run.vue), walked step by step in practice and in
// real mode. The page is compiled and mounted in a vm with its real navigator, run client and
// screens; the network is a stub that answers each read service in the shape its PHP service
// answers (app/Services/Flows/Home: RoutineGuide, ScreenPairGuide, HouseholdInviteGuide, CalendarGuide).
//   - every step resolves to a screen, leaves its loading words, and draws no raw key or unfilled {name};
//   - a step reads once;
//   - the pair screen names the sample screen and its code in practice, never in real mode;
//   - the invite link shows as text and as a QR code, and says in practice that it does not work;
//   - the words of the flows: "box", never "node"; no long dash; a sample name starts with "Sample";
//   - the Learn by doing page lists the four under "Home and personal".
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
const FLOWS = ['make-routine', 'pair-screen', 'invite-household', 'calendar-event', 'bluetooth-speaker', 'work-list', 'make-assistant', 'map-presence'];
const CAT = englishCatalogue();
const HOME = Object.fromEntries(Object.entries(CAT).filter(([k]) => k.startsWith('c_flow_home.')).map(([k, v]) => [k.slice(12), v]));

/* ---- The read services, in the shapes their PHP services answer. ---- */
function reply(service, mode) {
    const tag = mode === 'practice' ? { practice: true } : {};
    switch (service) {
        case 'routines.last': return { service, status: 'read', words: 'Sample good morning. You have no tasks due today.' };
        case 'screens.where': return { service, status: 'read', address: 'http://box.local/pair', note: null,
            ...(mode === 'practice' ? { practice: true, sample_name: 'Sample screen', sample_code: 'SAMP-LE22' } : {}) };
        case 'screens.read': return { service, status: 'read', words: 'Your screens: Sample screen (signing in).' };
        case 'bluetooth.look': return { service, status: 'read', lines: [], items: [
            { id: '02:00:00:00:00:01', name: 'Sample speaker', line: { key: 'bs_pick_item', args: { name: 'Sample speaker' } }, lines: [{ key: 'bs_pick_kind', args: { kind: 'speaker' } }] },
            { id: '02:00:00:00:00:02', name: 'Sample headset', line: { key: 'bs_pick_item', args: { name: 'Sample headset' } }, lines: [{ key: 'bs_pick_kind', args: { kind: 'headset' } }] }] };
        case 'household.link': return { service, status: 'read', found: true, url: 'http://box.local/i/abc123', name: 'Sample guest', role: 'adult',
            expires_at: '2026-12-25T12:00:00Z', note: 'lan', household: 'Sample home', ...tag };
        case 'calendar.day': return { service, status: 'read', words: 'Your calendar:\n- Fri 18 Dec 17:00  Sample event A' };
        case 'worklists.read': return { service, status: 'read', words: 'Garden: 1 open task. G-1 Dig the bed.' };
        case 'assistants.read': return { service, status: 'read', words: 'Editor: Texts and drafts. It keeps its own memories.' };
        case 'mapchoice.read': return { service, status: 'read', words: 'Shown on the map as the area Sample town.' };
        default: throw new Error('no shape for ' + service);
    }
}

const noop = () => {};
function network(def, run) {
    const log = [];
    const ok = (body) => ({ ok: true, status: 200, json: async () => body });
    async function fetch(url, opts = {}) {
        const method = opts.method || 'GET';
        const u = new URL(url, 'http://box');
        log.push(method + ' ' + u.pathname);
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
    return { fetch, log, reads: () => log.filter((l) => l.startsWith('GET ') && l.includes('/steps/')).length };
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
const LOADING = new Set(Object.entries(HOME).filter(([k]) => /_loading$/.test(k)).map(([, v]) => v).concat([CAT['c_flow.loading']]));
function rawKeys(text) {
    const out = [];
    for (const m of text.matchAll(/\b(?:c_[a-z0-9_]+\.)?[a-z][a-z0-9]*(?:_[a-z0-9]+)+\b/g)) out.push(m[0]);
    for (const m of text.matchAll(/\{[a-z_]+\}/g)) out.push(m[0]);
    return out;
}
/** The answers that put every step of a flow on the path: each branch once. */
const ALL = {
    'make-routine': { steps: { values: ['say', 'events'] }, start: { value: 'voice' }, save: { status: 'accepted' }, run: { status: 'accepted' } },
    'pair-screen': { pair: { status: 'accepted' } },
    'bluetooth-speaker': { pick: { id: '02:00:00:00:00:01', name: 'Sample speaker' }, pair: { status: 'accepted' } },
    'invite-household': { invite: { status: 'accepted' } },
    'calendar-event': { book: { status: 'accepted' } },
    'work-list': { save: { status: 'accepted' } },
    'make-assistant': { save: { status: 'accepted' } },
    'map-presence': { level: { value: 'area' }, who: { value: 'public' }, sure: { value: 'yes' }, name: { value: 'yes' }, save: { status: 'accepted' } },
};

async function show(id, at, mode, answers = ALL[id]) {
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
                const answers = s.id === 'not-saved' || s.id === 'not-paired' || s.id === 'not-made' ? {} : ALL[id];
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

test('pair-screen: practice names the sample screen and its code; real mode shows the address only', async () => {
    const p = await show('pair-screen', 'where', 'practice');
    assert.match(p.m.text(), /Sample screen shows the code SAMP-LE22/);
    assert.match(p.m.text(), /http:\/\/box\.local\/pair/);
    const qr = p.m.find((n) => n.tag === 'svg' && String(n.props['aria-label'] || '').endsWith('http://box.local/pair'));
    assert.equal(qr.length, 1, 'the address as a QR code');
    assert.ok(qr[0].children.some((c) => c.tag === 'path' && String(c.props.d || '').length > 20), 'the QR code has its modules');
    p.m.unmount();
    const r = await show('pair-screen', 'where', 'real');
    assert.doesNotMatch(r.m.text(), /SAMP-LE22/);
    assert.match(r.m.text(), /http:\/\/box\.local\/pair/);
    r.m.unmount();
});

test('invite-household: the link as text and QR code; practice says the link does not work', async () => {
    const p = await show('invite-household', 'link', 'practice');
    const text = p.m.text();
    assert.match(text, /http:\/\/box\.local\/i\/abc123/);
    assert.ok(text.includes(HOME.hi_link_practice));
    assert.ok(text.includes(HOME.hi_link_note_lan));
    assert.match(text, /Send this link to Sample guest yourself/);
    assert.equal(p.m.find((n) => n.tag === 'svg' && String(n.props['aria-label'] || '').endsWith('http://box.local/i/abc123')).length, 1, 'the link as a QR code');
    assert.ok(p.m.find((n) => n.tag === 'button' && n.children.some((c) => c.text === HOME.home_copy)).length === 1, 'a copy button');
    p.m.unmount();
    const r = await show('invite-household', 'link', 'real');
    assert.ok(!r.m.text().includes(HOME.hi_link_practice));
    r.m.unmount();
});

test('the words of the home flows: plain, "box" never "node", no long dash, every act button its own words', () => {
    for (const [k, v] of Object.entries(HOME)) {
        assert.doesNotMatch(v, /\bnodes?\b/i, k);
        assert.doesNotMatch(v, /[\u2013\u2014]/, k);
    }
    for (const id of FLOWS) {
        const def = json('resources/flows/' + id + '.json');
        assert.equal(def.catalogue, 'c_flow_home');
        assert.equal(def.group, 'home');
        assert.ok(def.modes.includes('practice') && def.practice, id + ': practice');
        for (const s of def.steps.filter((x) => x.kind === 'act')) {
            assert.ok(HOME[s.act.label], id + '/' + s.id + ': act label');
            assert.ok(!s.handsFree, id + '/' + s.id + ': an act ends on a screen');
        }
        const check = def.steps.find((x) => x.kind === 'check');
        assert.ok(check && check.questions.length >= 2 && check.questions.length <= 3, id + ': 2 or 3 check questions');
        const sc = json('resources/flows/scenarios/' + def.practice + '.json');
        for (const t of sc.world || []) for (const v of Object.values(t.with || {})) if (typeof v === 'string' && /[A-Za-z]/.test(v) && !/^\d/.test(v)) assert.match(v, /^Sample /, def.practice);
        assert.ok((sc.prove || []).length >= 2, def.practice + ': proof walks');
    }
});

test('the Learn by doing page lists the four under "Home and personal"', async () => {
    const stubs = {
        '@/Layouts/AppShellV2.vue': { default: {} },
        '@/Components/Frame/EmptyState.vue': { default: { props: ['title', 'icon', 'body'], setup: (p) => () => h('p', null, p.title) } },
        '@/Components/Community/CivicPage.vue': {
            default: { props: ['surface', 'title', 'area'], setup(p, { slots }) { return () => h('main', null, [h('h1', null, p.title), slots.intro?.(), slots.default?.()]); } },
        },
    };
    const loader = createLoader({ stubs, globals: { fetch: async () => ({ ok: false }) } });
    const Page = await loader.load('resources/js/Pages/Learn/Flows.vue');
    const cards = FLOWS.map((id) => {
        const d = json('resources/flows/' + id + '.json');
        return { id, catalogue: d.catalogue, title: d.title, learn: d.learn, minutes: d.minutes, group: d.group, audience: d.audience, label: null,
            real: true, may_act: true, why: null, subject: '', href: '/flows/' + id, practice: true, practice_href: '/flows/' + id + '?mode=practice', practice_done: null };
    });
    const m = mount(Page, { flows: cards, signed_in: true });
    await settle();
    assert.equal(m.errors.length, 0, String(m.errors[0]));
    const heads = m.find((n) => n.tag === 'h2').map((n) => n.children.map((c) => c.text).join('').trim());
    assert.deepEqual(heads, ['Home and personal']);
    for (const id of FLOWS) assert.ok(m.text().includes(HOME[json('resources/flows/' + id + '.json').title]), id);
});
