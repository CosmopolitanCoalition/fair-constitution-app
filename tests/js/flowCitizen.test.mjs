// node --experimental-vm-modules --test tests/js/flowCitizen.test.mjs
//
// Lane GF5-B - the citizen path: become-resident, stand-for-office, advocate-first-case.
//   - the flow page (Pages/Flows/Run.vue) walked step by step in both modes, in a vm with its real
//     navigator and screens: every step resolves to a screen, leaves its loading words, shows no raw
//     key and no unfilled {name}, and reads once. The network answers each read service in the shape
//     its PHP service answers (app/Services/Flows/Civic: ResidencyGuide, CandidacyGuide, AdvocateGuide);
//   - every line key the guides name, and every w() key of the Cit screens, is in c_flow_citizen;
//   - the place screen in practice offers the sample town and answers its id and name; the election
//     screen answers why when nothing is open, and takes the one open election by itself;
//   - each flow has audience, group, learn, minutes, launch, an act label on every act, and ends
//     with three or four check questions;
//   - no screen asks for a street address.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { parse, compileScript } from '@vue/compiler-sfc';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
const FLOWS = ['become-resident', 'stand-for-office', 'advocate-first-case'];
const CAT = englishCatalogue();
const MINE = json('resources/js/i18n/locales/en/c_flow_citizen.json');
const DIR = 'resources/js/Pages/Flows/screens/';
const SCREENS = readdirSync(new URL('../../' + DIR, import.meta.url)).filter((f) => /^Cit[A-Z]\w*\.vue$/.test(f));
const GUIDES = ['ResidencyGuide', 'CandidacyGuide', 'AdvocateGuide'].map((g) => 'app/Services/Flows/Civic/' + g + '.php');

/** Every line key a guide names: the literals, and the keys its stage and ruling lines build. */
function guideKeys() {
    const keys = new Set();
    for (const f of GUIDES) for (const m of read(f).matchAll(/'((?:res|cand|adv|gate)_[a-z0-9_]*[a-z0-9])'/g)) keys.add(m[1]);
    const stages = read('app/Services/Flows/Civic/CandidacyGuide.php').match(/STAGES = \[([^\]]*)\]/)[1];
    for (const m of stages.matchAll(/'([a-z_]+)'/g)) keys.add('cand_mine_' + m[1]);
    for (const r of ['granted', 'denied', 'admitted', 'excluded']) keys.add('adv_ruling_' + r);
    keys.delete('adv_ruling_');
    keys.delete('cand_mine_');
    return [...keys];
}
const KEYS = guideKeys();
const line = (key, args = {}, keys = {}) => ({ key, args, keys });
const SAMPLE = { place: 'Sample town', places: 'Sample town, Sample region', days: 0, window: 30, n: 2, court: 'Sample town court',
    title: 'Sample case', docket: 'case-sample-1' };

/* ---- The read services, in the shapes their PHP services answer. ---- */
function facts(service, mode, subject) {
    const tag = mode === 'practice' ? { practice: true } : {};
    const lines = (prefix) => KEYS.filter((k) => k.startsWith(prefix) && !/^adv_ruling_|^adv_link_|^cand_link_/.test(k))
        .map((k) => line(k, SAMPLE, MINE[k]?.includes('{ruling}') ? { ruling: 'adv_ruling_granted' } : {}));
    switch (service) {
        case 'resident.rule': return { status: 'read', words: '', lines: lines('res_rule_').concat(lines('res_state_')), may_act: true, ...tag };
        case 'resident.places': return mode === 'practice'
            ? { status: 'read', search: false, places: [{ id: 'j-1', name: 'Sample town', parent: 'Sample region' }], ...tag }
            : { status: 'read', search: true, places: [] };
        case 'resident.home': return { status: 'read', words: '', lines: lines('res_home_'), state: 'confirmed', ...tag };
        case 'candidacy.open': return { status: 'read', words: '', open: true, offices: [
            { election_id: 'e-1', place: 'Sample town', kind: 'general', closes_at: '2027-01-31T12:00:00Z' },
            { election_id: 'e-2', place: 'Sample region', kind: 'special', closes_at: null }], ...tag };
        case 'candidacy.mine': return { status: 'read', words: '', lines: lines('cand_mine_').concat(lines('cand_phase_')),
            links: mode === 'practice' ? [] : [{ key: 'cand_link_page', href: '/candidates/c-1' }], ...tag };
        case 'advocate.gate': return { status: 'read', words: '', lines: lines('adv_gate_').concat([line('gate_practice')]),
            links: [{ key: 'adv_link_lesson', href: '/learn/advocate' }, { key: 'adv_link_register', href: '/judiciary/advocate' }],
            may_act: mode === 'practice', offer_practice: mode !== 'practice', ...tag };
        case 'advocate.case': return subject || mode === 'practice'
            ? { status: 'read', words: '', lines: lines('adv_case_').concat(lines('adv_docket_'), lines('adv_next_')), links: [], found: true, ...tag }
            : { status: 'read', words: '', lines: [line('adv_case_choose', SAMPLE)], found: false,
                links: [{ key: 'adv_link_case', args: { title: 'Sample case' }, href: '/flows/advocate-first-case?subject=case:x' }] };
        default: throw new Error('no shape for ' + service);
    }
}

/* ---- The page in a vm, with a stub network (the pattern of flowPageWalk.test.mjs). ---- */
const noop = () => {};
function network(def, run) {
    const log = [];
    const reply = (body) => ({ ok: true, status: 200, json: async () => body });
    async function fetch(url, opts = {}) {
        const method = opts.method || 'GET';
        const u = new URL(url, 'http://box');
        log.push(method + ' ' + u.pathname);
        const step = u.pathname.match(/\/steps\/([a-z0-9-]+)$/)?.[1];
        if (method === 'GET' && step) {
            const s = def.steps.find((x) => x.id === step);
            return reply(facts(s.read.service, run.mode, run.subject));
        }
        if (method === 'GET' && u.pathname === '/civic/jurisdictions/search') {
            return reply({ results: [{ id: 'j-9', name: 'Riverton', slug: 'riverton', adm_level: 4, parent_name: 'North County' }] });
        }
        const body = opts.body ? JSON.parse(opts.body) : {};
        if (u.pathname.endsWith('/answer')) {
            run.answers = { ...run.answers, [body.step]: body.answer };
            return reply({ ...run });
        }
        const act = u.pathname.match(/\/acts\/([a-z0-9-]+)$/)?.[1];
        if (act) {
            const rec = { status: 'accepted', practice: run.mode === 'practice', name: 'Sample form', form: 'F-IND-003' };
            run.acts = { ...run.acts, [act]: rec };
            return reply({ act: rec, again: false, ...run });
        }
        return reply({ ...run });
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
            fetch: (url, opts) => net.fetch(url, opts),
        },
    });
    const screens = {};
    for (const f of readdirSync(new URL('../../' + DIR, import.meta.url))) {
        screens['./screens/' + f] = { default: await loader.load(DIR + f) };
    }
    loader.context.__glob = () => screens;
    return loader.load('resources/js/Pages/Flows/Run.vue');
}

const runOf = (id, at, mode, extra = {}) => ({ id: 'run-1', flow: id, version: 1, mode, subject: '', at, answers: {}, acts: {}, pass: 1, finished: false, path: [], ...extra });
const LOADING = new Set(['c_flow', 'c_flow_citizen'].flatMap((ns) => Object.entries(CAT).filter(([k]) => k.startsWith(ns + '.') && /(^|_)loading$/.test(k.slice(ns.length + 1))).map(([, v]) => v)));

function rawKeys(text) {
    const out = [];
    for (const m of text.matchAll(/\b(?:c_[a-z0-9_]+\.)?[a-z][a-z0-9]*(?:_[a-z0-9]+)+\b/g)) out.push(m[0]);
    for (const m of text.matchAll(/\{[a-z_]+\}/g)) out.push(m[0]);
    return out;
}

for (const id of FLOWS) {
    const def = json('resources/flows/' + id + '.json');
    for (const mode of ['practice', 'real']) {
        test(`${id} (${mode}): every step resolves, leaves its loading words, reads once and shows no raw key`, async () => {
            const problems = [];
            for (const s of def.steps) {
                const run = runOf(id, s.id, mode, mode === 'real' && id === 'advocate-first-case' ? { subject: 'case:0b6d2c1e-1111-4222-8333-944455556666' } : {});
                const net = network(def, run);
                const P = await page(net);
                const m = mount(P, { definition: def, run: { ...run } });
                await settle(12);
                const text = m.text();
                const where = `${id}/${s.id} (${s.kind}${s.screen ? ' ' + s.screen : ''})`;
                if (m.errors.length) problems.push(where + ': ' + m.errors.map((e) => e.message).join('; '));
                if (!m.find((n) => n.props.id === 'fs-h').length) problems.push(where + ': no screen title (the screen did not resolve)');
                for (const w of LOADING) if (text.includes(w)) problems.push(where + ': still shows "' + w + '"');
                const raw = rawKeys(text);
                if (raw.length) problems.push(where + ': raw text ' + raw.join(', '));
                if (net.reads() !== (s.read ? 1 : 0)) problems.push(where + ': ' + net.reads() + ' reads');
                m.unmount();
            }
            assert.deepEqual(problems, []);
        });
    }
}

test('the place screen: practice offers the sample town and answers its id and name; no street address is asked', async () => {
    const def = json('resources/flows/become-resident.json');
    const run = runOf('become-resident', 'place', 'practice');
    const net = network(def, run);
    const P = await page(net);
    const m = mount(P, { definition: def, run: { ...run } });
    await settle(12);
    assert.match(m.text(), /Sample town, in Sample region/);
    assert.match(m.text(), new RegExp(MINE.res_place_practice));
    const opt = m.find((n) => n.props.role === 'radio')[0];
    assert.ok(opt, 'one choice');
    (opt.props.onPick || opt.props.onClick)();
    await settle(8);
    assert.deepEqual(run.answers.place, { jurisdiction_id: 'j-1', name: 'Sample town' });
    m.unmount();
    // No screen draws a field for a street address (the words of the template; comments may say so).
    for (const f of SCREENS) assert.doesNotMatch(read(DIR + f).split('<template>').slice(1).join(''), /street|postcode|zip|address/i, f);
});

test('the election screen: nothing open answers why; one open election is the choice', async () => {
    const def = json('resources/flows/stand-for-office.json');
    const CitOffice = { run: runOf('stand-for-office', 'office', 'real') };
    const net = network(def, CitOffice.run);
    const real = net.fetch;
    net.fetch = async (url, opts) => (String(url).includes('/steps/office')
        ? { ok: true, status: 200, json: async () => ({ status: 'read', open: false, why: 'not_resident', offices: [] }) } : real(url, opts));
    const P = await page(net);
    const m = mount(P, { definition: def, run: { ...CitOffice.run } });
    await settle(12);
    assert.deepEqual(CitOffice.run.answers.office, { why: 'not_resident' });
    assert.match(m.text(), new RegExp(MINE.cand_office_not_resident));
    assert.match(m.text(), new RegExp(MINE.cand_try_practice));
    m.unmount();

    const one = runOf('stand-for-office', 'office', 'practice');
    const net2 = network(def, one);
    net2.fetch = async (url, opts) => (String(url).includes('/steps/office')
        ? { ok: true, status: 200, json: async () => ({ status: 'read', open: true, practice: true, offices: [{ election_id: 'e-1', place: 'Sample town', kind: 'general', closes_at: null }] }) }
        : network(def, one).fetch(url, opts));
    const P2 = await page(net2);
    const m2 = mount(P2, { definition: def, run: { ...one } });
    await settle(12);
    assert.deepEqual(one.answers.office, { why: 'open', election_id: 'e-1', place: 'Sample town' });
    assert.match(m2.text(), /Sample town, general election/);
    m2.unmount();
});

test('every line key of the guides and every w() key of the Cit screens is in c_flow_citizen', () => {
    assert.ok(KEYS.length > 60, 'the guide keys are found');
    assert.deepEqual(KEYS.filter((k) => !(k in MINE)), []);
    assert.ok(SCREENS.length >= 3, SCREENS.join(', '));
    const missing = [];
    for (const f of SCREENS) {
        const src = read(DIR + f);
        const { descriptor, errors } = parse(src, { filename: f });
        assert.deepEqual(errors, [], f);
        compileScript(descriptor, { id: f });
        for (const m of src.matchAll(/\bw\('([a-z0-9_]+)'/g)) if (!(m[1] in MINE)) missing.push(f + ': ' + m[1]);
        for (const m of src.matchAll(/'((?:res|cand|adv)_[a-z0-9_]+)'/g)) if (!(m[1] in MINE)) missing.push(f + ': ' + m[1]);
    }
    assert.deepEqual(missing, []);
    // The scripted moves of the sample judge say what they did in the catalogue's words.
    for (const mv of json('resources/flows/scenarios/sample-advocate-case.json').moves) assert.ok(MINE[mv.label], mv.label);
});

test('each flow: audience, group, learn, minutes, launch, an act label on every act, three or four check questions', () => {
    const launch = json('resources/js/i18n/locales/en/c_flow_launch.json');
    for (const id of FLOWS) {
        const def = json('resources/flows/' + id + '.json');
        assert.equal(def.catalogue, 'c_flow_citizen', id);
        assert.ok(def.audience.length && def.learn in MINE && def.minutes > 0 && def.launch.length, id);
        assert.ok(('group_' + def.group) in launch, id + ' group');
        for (const s of def.steps.filter((x) => x.kind === 'act')) {
            assert.ok(MINE[s.act.label], id + '/' + s.id);
            assert.notEqual(s.handsFree, true, id + '/' + s.id);
        }
        const last = def.steps[def.steps.length - 1];
        assert.equal(last.kind, 'check', id);
        assert.ok(last.questions.length >= 3 && last.questions.length <= 4, id);
        assert.equal(def.modes.includes('practice') && typeof def.practice, 'string', id);
    }
    // The advocate's filings are services that file the real forms (work row W-0885: the registration, the case
    // for the client, the motion, the evidence, the brief); the two declarations are services that file the real forms.
    const adv = json('resources/flows/advocate-first-case.json');
    const acts = read('app/Services/Flows/FlowActs.php');
    const formsOf = (service) => acts.match(new RegExp("'" + service.replace('.', '\\.') + "' => \\[.*'forms' => \\[([^\\]]*)\\]"))?.[1];
    assert.deepEqual(adv.steps.filter((s) => s.kind === 'act').map((s) => formsOf(s.act.service)),
        ["'F-IND-015'", "'F-ADV-001'", "'F-ADV-002'", "'F-ADV-003'", "'F-ADV-004'"]);
    assert.match(acts, /'resident\.declare' => \[.*'forms' => \['F-IND-003', 'F-IND-006'\]\]/);
    assert.match(acts, /'candidacy\.declare' => \[.*'forms' => \['F-IND-011'\]\]/);
});
