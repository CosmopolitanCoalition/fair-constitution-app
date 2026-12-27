// node --experimental-vm-modules --test tests/js/flowBoxWalk.test.mjs
//
// Lane GF11: the five guides for the owner of a box (add-person, back-up-box, join-mesh,
// connect-account, voice-setup) on the flow page (Pages/Flows/Run.vue), walked step by step in
// practice and in real mode. The page is compiled and mounted in a vm with its real navigator, run
// client and screens; the network is a stub that answers each read service in the shape its PHP
// service answers (app/Services/Flows/Box).
//   - every step resolves to a screen, leaves its loading words, and draws no raw key or unfilled {name};
//   - a step reads once;
//   - a hand-over step shows a button to its page on this box, and no password, key, token or link;
//   - the numbers of a link request show, and the run keeps the request id;
//   - the words of the guides: "box", never "node"; no long dash; a sample name starts with "Sample";
//     a spoken line is under about 45 words; 2 or 3 check questions;
//   - the Learn by doing page lists the five under "This box".
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
const FLOWS = ['add-person', 'back-up-box', 'join-mesh', 'leave-mesh', 'map-data', 'mesh-status', 'connect-account', 'voice-setup'];
const CAT = englishCatalogue();
const BOX = Object.fromEntries(Object.entries(CAT).filter(([k]) => k.startsWith('c_flow_box.')).map(([k, v]) => [k.slice(11), v]));

/* ---- The read services, in the shapes their PHP services answer. ---- */
function reply(service, mode) {
    switch (service) {
        case 'people.box': return { service, status: 'read', mode: 'invite', words: 'This box takes new accounts by invite. One person has an account here: you.' };
        case 'people.page': return { service, status: 'read', page: '/settings/relationships', done: true,
            words: 'The invite link for Sample Friend is ready. It works until 2026-12-26. Open the Relationships page, copy the link, and send it to them yourself.' };
        case 'backup.state': return { service, status: 'read', may_act: true, target_set: false, page: '/node/backups',
            words: 'There is no people backup yet. No second place is set. The backups stay on this box only.' + (mode === 'practice' ? ' This is practice. Nothing starts.' : '') };
        case 'mesh.state': return { service, status: 'read', may_act: true, enabled: true, linked: 0, waiting: 1, page: '/node/sharing', words: 'This box is not linked to another box yet. One request waits.' };
        case 'leave.state': return { service, status: 'read', may_act: true, links: 1, boxes: ['Sample box'], page: '/node/sharing', words: 'This box is linked with Sample box.' };
        case 'mesh.digits': return { service, status: 'read', id: 'req-1', box: 'Sample box', digits: '1234 5678 9012 3456 7890 1234', can_confirm: true, page: '/node/sharing' };
        case 'outside.state': return { service, status: 'read', kind: 'microsoft', page: '/connections/services/microsoft/setup', done: false,
            words: 'Your Microsoft account is not connected yet. Open its setup page, finish it there, then come back here.' };
        case 'voice.voices': return { service, status: 'read', mine: null, items: [
            { id: 'en_US-ljspeech-high', name: 'American English, voice of a woman, calm, for reading', about: 'us_woman_reader', mine: false },
            { id: 'en_GB-northern_english_male-medium', name: 'British English, voice of a man', about: 'gb_man', mine: false }] };
        case 'mapdata.state': return { service, status: 'read', can: true, page: '/node/bundles', words: 'This box does not hold the map data yet.' };
        case 'meshstatus.read': return { service, status: 'read', may_act: true, page: '/settings/mesh-health', words: '1 of 2 linked boxes answers. This needs your attention: Sample box does not answer.' };
        case 'voice.wake': return { service, status: 'read', words: 'On a speaker of this box, say the wake word first.' };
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
/** The answers that put every step of a flow on the path: each branch once. */
const ALL = {
    'add-person': { invite: { status: 'accepted' } },
    'back-up-box': { second: { value: 'now' }, often: { value: 'weekly' }, plan: { status: 'accepted' }, make: { status: 'accepted' }, verify: { status: 'accepted' } },
    'join-mesh': { allow: { status: 'accepted' }, side: { value: 'ask' }, digits: { id: 'req-1' }, match: { value: 'same' } },
    'leave-mesh': { box: { box: 'Sample box' }, end: { status: 'refused' } },
    'map-data': { do: { value: 'get' }, get: { status: 'accepted' }, share: { status: 'accepted' } },
    'mesh-status': { do: { value: 'ask' }, ask: { status: 'accepted' } },
    'connect-account': { which: { value: 'microsoft' }, test: { status: 'accepted' } },
    'voice-setup': { how: { value: 'voice' }, length: { value: 'short' } },
};
const NOT = new Set(['not-made', 'not-yet', 'not-asked', 'not-ended']);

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
                const answers = NOT.has(s.id) ? {} : ALL[id];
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

test('a hand-over opens its page on this box and shows no password, key, token or link', async () => {
    for (const [id, at, page] of [['add-person', 'handover', '/settings/relationships'], ['back-up-box', 'target', '/node/backups'], ['connect-account', 'handover', '/connections/services/microsoft/setup']]) {
        const { m } = await show(id, at, 'real');
        const links = m.find((n) => n.tag === 'a');
        assert.deepEqual(links.map((a) => a.props.href), [page], id);
        assert.equal(links[0].props.target, '_blank', id);
        assert.ok(m.text().includes(BOX.bx_secret), id + ': the page takes the secret');
        assert.doesNotMatch(m.text(), /https?:\/\/|\/i\/[a-z0-9]/i, id + ': no link in the guide');
        assert.equal(m.find((n) => n.tag === 'input').length, 0, id + ': no field');
        m.unmount();
    }
});

test('join-mesh: the numbers show and the run keeps the request id', async () => {
    const { m, net } = await show('join-mesh', 'digits', 'practice', { allow: { status: 'accepted' } });
    assert.match(m.text(), /1234 5678 9012 3456 7890 1234/);
    assert.match(m.text(), /Sample box/);
    assert.ok(net.log.some((l) => l.startsWith('PUT') && l.endsWith('/answer')), 'the screen keeps { id }');
    m.unmount();
});

test('the words of the box guides: plain, "box" never "node", no long dash, short spoken lines', () => {
    for (const [k, v] of Object.entries(BOX)) {
        assert.doesNotMatch(v, /\bnodes?\b/i, k);
        assert.doesNotMatch(v, /[\u2013\u2014]/, k);
        if (k.endsWith('_say') || k.endsWith('_spoken')) assert.ok(v.split(/\s+/).length <= 45, k + ': a spoken line under about 45 words');
    }
    for (const id of FLOWS) {
        const def = json('resources/flows/' + id + '.json');
        assert.equal(def.catalogue, 'c_flow_box');
        assert.equal(def.group, 'box');
        assert.ok(def.modes.includes('practice') && def.practice, id + ': practice');
        // Nothing offers the end of a link: the owner starts that guide.
        if (id !== 'leave-mesh') assert.ok(def.offer?.length, id + ': an offer rule');
        for (const s of def.steps.filter((x) => x.kind === 'act')) {
            assert.ok(BOX[s.act.label], id + '/' + s.id + ': act label');
            assert.ok(!s.handsFree, id + '/' + s.id + ': an act ends on a screen');
        }
        for (const s of def.steps.filter((x) => x.kind === 'input')) {
            for (const f of s.fields) assert.doesNotMatch(f.name, /pass|secret|key|token|code/, id + '/' + s.id + ': a guide asks for no secret');
        }
        const check = def.steps.find((x) => x.kind === 'check');
        assert.ok(check && check.questions.length >= 2 && check.questions.length <= 3, id + ': 2 or 3 check questions');
        const sc = json('resources/flows/scenarios/' + def.practice + '.json');
        for (const t of sc.world || []) for (const v of Object.values(t.with || {})) if (typeof v === 'string' && /[A-Za-z]/.test(v)) assert.match(v, /^Sample /, def.practice);
        for (const w of sc.prove || []) for (const v of Object.values(w.answers?.who || {})) if (typeof v === 'string' && !v.includes('@') && /[A-Z]/.test(v)) assert.match(v, /^Sample /, def.practice);
        assert.ok((sc.prove || []).length >= 2, def.practice + ': proof walks');
    }
});

test('the Learn by doing page lists the five under "This box"', async () => {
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
    assert.deepEqual(heads, ['This box']);
    for (const id of FLOWS) assert.ok(m.text().includes(BOX[json('resources/flows/' + id + '.json').title]), id);
});
