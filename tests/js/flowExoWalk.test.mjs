// node --experimental-vm-modules --test tests/js/flowExoWalk.test.mjs
//
// Lane GF6-B: the flow page (Pages/Flows/Run.vue) walked step by step for the four flows of the
// executive, the election board, organizations and bills: executive-order, certify-election,
// start-organization and propose-bill. The page is compiled and mounted in a vm with its real
// navigator, run client and screens (ExoFacts and ExoPick among them); the network is a stub that
// answers each read service in the shape its PHP service answers (app/Services/Flows/Civic:
// ExecutiveOrderGuide, CertifyElectionGuide, OrganizationFoundingGuide, BillProposalGuide).
//   - every step of every flow resolves to a screen, leaves its loading words and draws text with
//     no raw catalogue key and no unfilled {name}; a step with a read reads once;
//   - the pick screen keeps the one instrument it is shown, and lists several to choose from;
//   - a real run whose read says the person cannot act offers the practice of the same flow;
//   - the flow files hold the shape the lane promises: audience, group, learn, minutes, launch,
//     an act label on every act, three or four check questions, plain words ("box", never "node").
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
const FLOWS = ['executive-order', 'certify-election', 'start-organization', 'propose-bill'];
const CAT = englishCatalogue();
const EXO = Object.fromEntries(Object.entries(CAT).filter(([k]) => k.startsWith('c_flow_exo.')).map(([k, v]) => [k.slice('c_flow_exo.'.length), v]));

/* ---- The read services, in the shapes their PHP services answer. ---- */

const GUIDES = {
    exo: 'app/Services/Flows/Civic/ExecutiveOrderGuide.php',
    cert: 'app/Services/Flows/Civic/CertifyElectionGuide.php',
    org: 'app/Services/Flows/Civic/OrganizationFoundingGuide.php',
    bill: 'app/Services/Flows/Civic/BillProposalGuide.php',
};
/** The KEYS list of a guide: every line key it may answer. */
const keysOf = (file) => [...read(file).match(/KEYS = \[([\s\S]*?)\];/)[1].matchAll(/'([a-z0-9_]+)'/g)].map((m) => m[1]);
const SAMPLE = { place: 'Sampleton', n: 5, title: 'Sample act', reason: 'Sample reason', citation: 'Art. III', no: 'EO-2027-01', record: 'EO-2027-01: Sample',
    name: 'Sample person', date: '2027-03-01', seats: 2, total: 7, quota: 3, names: 'Sample A, Sample B', min: 100, par: 2000, workers: 100,
    owners: 3, vacant: 3, cause: 'Sample cause', text: 'Sample text', // W-0876 the cause of an audit, W-0878 the text of a version
    org: 'Sample workshop', task: 'Sample task' }; // W-0894 a helper of an organization and the kind of task
const line = (key, keys = {}) => ({ key, args: { ...SAMPLE }, keys });
const FIRST = { 'exo.office': 'exo', 'cert.board': 'cert', 'bill.chamber': 'bill' };

function facts(service, mode, subject) {
    const guide = service.split('.')[0];
    const tag = mode === 'practice' ? { practice: true } : {};
    const found = mode === 'practice' || Boolean(subject);
    if (FIRST[service] && !found) {
        const none = { exo: 'eo_none', cert: 'cert_none', bill: 'pb_none' }[FIRST[service]];
        return { service, status: 'read', words: '', found: false, may_act: false, offer_practice: true, why: 'none', lines: [line(none), line('gate_practice')] };
    }
    if (service === 'org.place' && mode !== 'practice') {
        return { service, status: 'read', words: '', found: true, may_act: false, offer_practice: true, why: 'not_resident', lines: [line('org_no_place'), line('gate_practice')] };
    }
    if (service === 'exo.bases') {
        const items = (subject === 'one' ? [0] : [0, 1]).map((i) => ({ id: 'b' + i, type: 'law', name: 'Sample law ' + i, line: line('eo_base_law') }));
        return { service, status: 'read', items, lines: [line('eo_bases_some')], ...tag };
    }
    const file = { exo: GUIDES.exo, cert: GUIDES.cert, org: GUIDES.org, bill: GUIDES.bill }[guide];
    const lines = keysOf(file).map((k) => (k === 'pb_bill_state' ? line(k, { state: 'pb_state_introduced' }) : line(k)));
    return { service, status: 'read', words: '', found: true, may_act: mode === 'practice', offer_practice: mode !== 'practice', lines, ...tag };
}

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
        const body = opts.body ? JSON.parse(opts.body) : {};
        if (u.pathname.endsWith('/answer')) {
            run.answers = { ...run.answers, [body.step]: body.answer };
            return reply({ ...run });
        }
        const act = u.pathname.match(/\/acts\/([a-z0-9-]+)$/)?.[1];
        if (act) {
            const rec = { status: 'accepted', practice: run.mode === 'practice', name: 'Sample form', form: 'F-SPK-001' };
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
const LOADING = new Set(['c_flow', 'c_flow_exo'].flatMap((ns) => Object.entries(CAT).filter(([k]) => k.startsWith(ns + '.') && /(^|_)loading$/.test(k)).map(([, v]) => v)));
function rawKeys(text) {
    const out = [];
    for (const m of text.matchAll(/\b(?:c_[a-z0-9_]+\.)?[a-z][a-z0-9]*(?:_[a-z0-9]+)+\b/g)) out.push(m[0]);
    for (const m of text.matchAll(/\{[a-z_]+\}/g)) out.push(m[0]);
    return out;
}

for (const id of FLOWS) {
    const def = json('resources/flows/' + id + '.json');
    const subjectKind = def.launch.find((l) => l.subject)?.subject;
    const modes = [['practice', ''], ['real', '']];
    if (subjectKind) modes.push(['real', subjectKind + ':0b6d2c1e-1111-4222-8333-944455556666']);
    for (const [mode, subject] of modes) {
        test(`${id} (${mode}${subject ? ', named' : ''}): every step resolves, leaves its loading words and shows no raw key`, async () => {
            const problems = [];
            for (const s of def.steps) {
                const run = runOf(id, s.id, mode, { subject });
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
                const reads = net.reads();
                if (reads !== (s.read ? 1 : 0)) problems.push(where + ': ' + reads + ' reads');
                m.unmount();
            }
            assert.deepEqual(problems, []);
        });
    }
}

test('the pick screen keeps the one instrument it is shown, and lists several to choose from', async () => {
    const def = json('resources/flows/executive-order.json');
    for (const [subject, count] of [['one', 1], ['', 2]]) {
        const run = runOf('executive-order', 'basis', 'practice', { subject });
        const net = network(def, run);
        const P = await page(net);
        const m = mount(P, { definition: def, run: { ...run } });
        await settle(12);
        const options = m.find((n) => n.props.role === 'radio');
        assert.equal(options.length, count, m.text());
        if (count === 1) assert.deepEqual(run.answers.basis, { id: 'b0', type: 'law', name: 'Sample law 0' });
        else assert.equal(run.answers.basis, undefined, 'of several, the person picks');
        m.unmount();
    }
});

test('a real run the person cannot act in offers the practice of the same flow', async () => {
    for (const id of FLOWS) {
        const def = json('resources/flows/' + id + '.json');
        const first = def.steps.find((s) => s.read);
        const run = runOf(id, first.id, 'real');
        const net = network(def, run);
        const P = await page(net);
        const m = mount(P, { definition: def, run: { ...run } });
        await settle(12);
        const links = m.find((n) => n.tag === 'a' && String(n.props.href || '').endsWith('?mode=practice'));
        assert.equal(links.length, 1, id + ': ' + m.text());
        assert.ok(m.text().includes(EXO.gate_practice), id);
        m.unmount();
    }
});

test('the line keys of the four guides exist in c_flow_exo', () => {
    const keys = Object.values(GUIDES).flatMap(keysOf);
    assert.deepEqual(keys.filter((k) => !(k in EXO)), []);
    const states = [...read('app/Models/Bill.php').matchAll(/const STATUS_[A-Z_]+ = '([a-z_]+)'/g)].map((m) => m[1]);
    assert.ok(states.length >= 9, 'the bill states are read');
});

test('the flow files: who, where, what is learnt, an act label on every act, three or four check questions, plain words', () => {
    for (const id of FLOWS) {
        const def = json('resources/flows/' + id + '.json');
        assert.equal(def.catalogue, 'c_flow_exo', id);
        assert.ok(def.audience.length && !def.audience.includes('anyone'), id + ': audience');
        assert.ok(['executive', 'elections', 'founder', 'legislator'].includes(def.group), id + ': group');
        assert.ok(CAT['c_flow_launch.group_' + def.group.replace(/-/g, '_')], id + ': the group has its name');
        assert.ok(EXO[def.learn] && Number.isInteger(def.minutes), id + ': learn, minutes');
        assert.ok(def.launch.length >= 1, id + ': a launch on the page of its act');
        assert.deepEqual(def.modes, ['real', 'practice'], id);
        assert.ok(def.spoken_names.length >= 2, id + ': spoken names');
        for (const s of def.steps.filter((x) => x.kind === 'act')) assert.ok(EXO[s.act.label], id + '/' + s.id + ': act label');
        const check = def.steps.find((x) => x.kind === 'check');
        assert.ok(check && check.questions.length >= 3 && check.questions.length <= 4, id + ': check questions');
        assert.ok(check.questions.some((q) => q.options[0].value !== q.answer), id + ': the right answer is not always first');
        // The assistant line stays short: a long line overflows its column.
        for (const s of def.steps) assert.ok(EXO[s.say].split(/\s+/).length <= 45, id + '/' + s.id + ': the assistant line is short');
    }
    for (const [k, v] of Object.entries(EXO)) {
        assert.doesNotMatch(v, /—/, k);
        assert.doesNotMatch(v, /\bnodes?\b/i, k);
    }
    // The co-determination thresholds are read from the settings, never written as numbers in the words.
    for (const k of Object.keys(EXO).filter((x) => x.startsWith('org_codet'))) assert.doesNotMatch(EXO[k], /\b(100|2,?000)\b/, k);
    // Every page that offers one of the acts places the flow's card.
    for (const [file, surface] of [['resources/js/Pages/Executive/Actions.vue', 'executive.actions.order'], ['resources/js/Pages/Elections/BoardConsole.vue', 'elections.board'],
        ['resources/js/Pages/Organizations/Registry.vue', 'organizations.start'], ['resources/js/Pages/Legislature/Bills.vue', 'legislature.bills.introduce']]) {
        assert.ok(read(file).includes('surface="' + surface + '"'), file);
    }
});
