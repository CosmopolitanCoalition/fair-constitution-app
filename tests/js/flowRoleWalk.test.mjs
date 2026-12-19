// node --experimental-vm-modules --test tests/js/flowRoleWalk.test.mjs
//
// Lane GF14: the flow page (Pages/Flows/Run.vue) walked step by step for the five role flows:
// file-case, budget-act, nominate-judge, department-report and schedule-election. The page is
// compiled and mounted in a vm with its real navigator, run client and screens (ExoFacts and Org2Pick
// among them); the network is a stub that answers each read service in the shape its PHP service
// answers (app/Services/Flows/Civic: CaseFilingGuide, BudgetActGuide, JudgeNominationGuide,
// DepartmentReportGuide, ElectionScheduleGuide).
//   - every step of every flow resolves to a screen, leaves its loading words and draws text with
//     no raw catalogue key and no unfilled {name}; a step with a read reads once;
//   - the pick screen keeps { id, name } of the resident to nominate;
//   - a real run whose read says the person cannot act offers the practice of the same flow;
//   - the flow files hold the shape the lane promises, and each page of an act places the cards.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
const FLOWS = ['file-case', 'budget-act', 'nominate-judge', 'department-report', 'schedule-election'];
const CAT = englishCatalogue();
const ROLES = Object.fromEntries(Object.entries(CAT).filter(([k]) => k.startsWith('c_flow_roles.')).map(([k, v]) => [k.slice('c_flow_roles.'.length), v]));

const GUIDES = {
    fc: 'app/Services/Flows/Civic/CaseFilingGuide.php',
    bg: 'app/Services/Flows/Civic/BudgetActGuide.php',
    jn: 'app/Services/Flows/Civic/JudgeNominationGuide.php',
    dr: 'app/Services/Flows/Civic/DepartmentReportGuide.php',
    es: 'app/Services/Flows/Civic/ElectionScheduleGuide.php',
};
const keysOf = (file) => [...read(file).match(/KEYS = \[([\s\S]*?)\];/)[1].matchAll(/'([a-z0-9_]+)'/g)].map((m) => m[1]);
const SAMPLE = { court: 'Sample court', place: 'Sampleton', name: 'Sample resident', n: 3, no: 'case-1', title: 'Sample claim', label: 'Sample year',
    total: '1200', yes: 3, no_: 0, need: 2, years: 10, date: '2027-01-01', opens: '2027-01-01', cutoff: '2027-01-31', ranked: '2027-01-31',
    closes: '2027-02-14', approval: 30, window: 14 };
SAMPLE.no = 0;
const KEY_ARGS = { fc_doc_state: { state: 'fc_state_filed' }, dr_filed: { kind: 'dr_kind_periodic_short' }, es_election: { kind: 'es_kind_general' },
    es_state: { state: 'es_state_scheduled' } };
const line = (key) => ({ key, args: { ...SAMPLE }, keys: KEY_ARGS[key] || {} });
const FIRST = { 'fc.court': 'fc_none', 'bg.chamber': 'bg_none', 'jn.court': 'jn_none', 'dr.department': 'dr_none', 'es.election': 'es_none' };
const PICKS = { 'jn.people': ['jn_person', {}] };

function facts(service, mode, subject, count = 3) {
    const guide = service.split('.')[0];
    const tag = mode === 'practice' ? { practice: true } : {};
    const found = mode === 'practice' || Boolean(subject);
    if (FIRST[service] && !found) {
        return { service, status: 'read', words: '', found: false, may_act: false, offer_practice: true, why: 'no_seat', items: [], lines: [line(FIRST[service]), line('gate_practice')] };
    }
    if (PICKS[service]) {
        const [key, keep] = PICKS[service];
        const items = [...Array(count).keys()].map((i) => ({ id: 'i' + i, name: 'Sample ' + i, line: line(key), keep }));
        return { service, status: 'read', items, lines: [line('jn_people_some')], ...tag };
    }
    const lines = keysOf(GUIDES[guide]).map(line);
    return { service, status: 'read', words: '', found: true, may_act: true, lines, ...tag };
}

const noop = () => {};
function network(def, run, count = 3) {
    const log = [];
    const reply = (body) => ({ ok: true, status: 200, json: async () => body });
    async function fetch(url, opts = {}) {
        const method = opts.method || 'GET';
        const u = new URL(url, 'http://box');
        log.push(method + ' ' + u.pathname);
        const step = u.pathname.match(/\/steps\/([a-z0-9-]+)$/)?.[1];
        if (method === 'GET' && step) {
            const s = def.steps.find((x) => x.id === step);
            return reply(facts(s.read.service, run.mode, run.subject, count));
        }
        const body = opts.body ? JSON.parse(opts.body) : {};
        if (u.pathname.endsWith('/answer')) {
            run.answers = { ...run.answers, [body.step]: body.answer };
            return reply({ ...run });
        }
        const act = u.pathname.match(/\/acts\/([a-z0-9-]+)$/)?.[1];
        if (act) {
            const rec = { status: 'accepted', practice: run.mode === 'practice', name: 'Sample form', form: 'F-IND-007' };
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
const LOADING = new Set(['c_flow', 'c_flow_roles'].flatMap((ns) => Object.entries(CAT).filter(([k]) => k.startsWith(ns + '.') && /(^|_)loading$/.test(k)).map(([, v]) => v)));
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

test('the pick screen keeps the resident it is shown, and lists several to choose from', async () => {
    const def = json('resources/flows/nominate-judge.json');
    for (const count of [1, 3]) {
        const run = runOf('nominate-judge', 'nominee', 'practice');
        const net = network(def, run, count);
        const P = await page(net);
        const m = mount(P, { definition: def, run: { ...run } });
        await settle(12);
        const options = m.find((n) => n.props.role === 'radio');
        assert.equal(options.length, count, m.text());
        if (count === 1) assert.deepEqual(run.answers.nominee, { id: 'i0', name: 'Sample 0' });
        else {
            assert.equal(run.answers.nominee, undefined, 'of several, the person picks');
            options[1].props.onClick?.();
            await settle(12);
            assert.deepEqual(run.answers.nominee, { id: 'i1', name: 'Sample 1' });
        }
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
        assert.ok(m.text().includes(ROLES.gate_practice), id);
        m.unmount();
    }
});

test('the line keys of the five guides and the words of the screens the flows use exist', () => {
    const keys = Object.values(GUIDES).flatMap(keysOf);
    assert.deepEqual(keys.filter((k) => !(k in ROLES)), []);
    for (const f of ['Org2Pick', 'ExoFacts']) {
        const used = [...read('resources/js/Pages/Flows/screens/' + f + '.vue').matchAll(/(?:w|flow\.t)\('([a-z0-9_]+)'/g)].map((m) => m[1]);
        assert.deepEqual(used.filter((k) => !(k in ROLES) && !CAT['c_flow.' + k]), [], f);
    }
    for (const id of FLOWS) {
        const def = json('resources/flows/' + id + '.json');
        for (const o of def.offer || []) assert.ok(ROLES[o.reason], id + ': offer reason');
    }
    // The first guide (by id) that offers itself to a member of a chamber names the chamber's place.
    assert.match(ROLES.bg_offer_role, /^You hold a seat in the chamber of \{place\}\./);
});

test('the flow files: who, where, what is learnt, an act label on every act, three or four check questions, plain words', () => {
    for (const id of FLOWS) {
        const def = json('resources/flows/' + id + '.json');
        assert.equal(def.catalogue, 'c_flow_roles', id);
        assert.ok(def.audience.length && !def.audience.includes('anyone'), id + ': audience');
        assert.ok(CAT['c_flow_launch.group_' + def.group.replace(/-/g, '_')], id + ': the group has its name');
        assert.ok(ROLES[def.learn] && Number.isInteger(def.minutes), id + ': learn, minutes');
        assert.ok(def.launch.some((l) => l.subject), id + ': a launch on the page of its act');
        assert.deepEqual(def.modes, ['real', 'practice'], id);
        assert.ok(def.spoken_names.length >= 2, id + ': spoken names');
        assert.ok(def.keywords.length >= 1 && def.keywords.length <= 8, id + ': keywords');
        for (const s of def.steps.filter((x) => x.kind === 'act')) assert.ok(ROLES[s.act.label], id + '/' + s.id + ': act label');
        const check = def.steps.find((x) => x.kind === 'check');
        assert.ok(check && check.questions.length >= 3 && check.questions.length <= 4, id + ': check questions');
        assert.ok(check.questions.some((q) => q.options[0].value !== q.answer), id + ': the right answer is not always first');
        for (const s of def.steps) assert.ok(ROLES[s.say].split(/\s+/).length <= 45, id + '/' + s.id + ': the assistant line is short');
        for (const s of def.steps.filter((x) => x.handsFree)) assert.ok(['info', 'choice'].includes(s.kind), id + '/' + s.id);
        const why = def.launch.length ? Object.keys(CAT).filter((k) => k.startsWith('c_flow_launch.why_' + id.replace(/-/g, '_') + '_')) : [];
        assert.ok(why.length >= 1, id + ': the launch card says why the real flow does not start');
    }
    for (const [k, v] of Object.entries(ROLES)) {
        assert.doesNotMatch(v, /[—–]/, k);
        assert.doesNotMatch(v, /\bnodes?\b/i, k);
    }
    // Every page that offers one of the acts places the flows' cards.
    for (const [file, surface] of [['resources/js/Pages/Judiciary/CaseDocket.vue', 'judiciary.docket.file'],
        ['resources/js/Pages/PublicFinance/Show.vue', 'finance.budget'],
        ['resources/js/Pages/Judiciary/Home.vue', 'judiciary.home.nominate'],
        ['resources/js/Pages/Executive/DepartmentReporting.vue', 'executive.department.report'],
        ['resources/js/Pages/Elections/BoardConsole.vue', 'elections.board']]) {
        assert.ok(read(file).includes('surface="' + surface + '"'), file);
    }
});
