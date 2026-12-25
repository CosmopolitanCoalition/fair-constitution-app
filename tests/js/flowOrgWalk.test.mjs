// node --experimental-vm-modules --test tests/js/flowOrgWalk.test.mjs
//
// Lane GF12: the flow page (Pages/Flows/Run.vue) walked step by step for the six flows inside an
// organization: join-organization, board-election, worker-representation, make-agreement,
// endorse-candidate and issue-trade-shares (W-0897). The page is compiled and mounted in a vm with its real navigator, run client
// and screens (Org2Pick, BallotRank, BallotCast, BallotCount and ExoFacts among them); the network
// is a stub that answers each read service in the shape its PHP service answers
// (app/Services/Flows/Civic: MembershipGuide, BoardElectionGuide, WorkerSeatGuide, AgreementGuide,
// EndorsementGuide).
//   - every step of every flow resolves to a screen, leaves its loading words and draws text with
//     no raw catalogue key and no unfilled {name}; a step with a read reads once;
//   - the pick screen keeps { id, name } and the values of the item under `keep`;
//   - the board ballot keeps only that the person is ready; the cast sends the ranking sealed;
//   - a real run whose read says the person cannot act offers the practice of the same flow;
//   - the flow files hold the shape the lane promises, and the worker numbers are never written.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
const FLOWS = ['join-organization', 'board-election', 'worker-representation', 'make-agreement', 'endorse-candidate', 'issue-trade-shares', 'sign-document'];
const CAT = englishCatalogue();
const ORG = Object.fromEntries(Object.entries(CAT).filter(([k]) => k.startsWith('c_flow_org.')).map(([k, v]) => [k.slice('c_flow_org.'.length), v]));

const GUIDES = {
    join: 'app/Services/Flows/Civic/MembershipGuide.php',
    boardvote: 'app/Services/Flows/Civic/BoardElectionGuide.php',
    workers: 'app/Services/Flows/Civic/WorkerSeatGuide.php',
    agree: 'app/Services/Flows/Civic/AgreementGuide.php',
    endorse: 'app/Services/Flows/Civic/EndorsementGuide.php',
    shares: 'app/Services/Flows/Civic/ShareGuide.php', // W-0897
    paper: 'app/Services/Flows/Civic/SignDocumentGuide.php', // W-1115
};
const keysOf = (file) => [...read(file).match(/KEYS = \[([\s\S]*?)\];/)[1].matchAll(/'([a-z0-9_]+)'/g)].map((m) => m[1]);
const SAMPLE = { name: 'Sample workshop', org: 'Sample workshop', seats: 2, owners: 3, workers: 2, n: 1200, min: 'M', par: 'P', names: 'Sample A, Sample B',
    next: 1500, place: 'Sampleton', title: 'Sample garden share', body: 'Sample clause text.',
    units: '50', total: '150', pct: '33.33', price: '2', code: 'SMPL0', buyer: 'Sample buyer', done: 1, all: 2, state: 'Waiting for signatures.' }; // W-0897 the shares and the trade
const KEY_ARGS = { jo_org: { type: 'jo_type_business' }, jo_org_takes: { kind: 'jo_kind_member' }, be_race_item: { side: 'be_side_owner' },
    be_seats_race: { side: 'be_side_worker' }, ag_change_item: { kind: 'ag_change_edit' } };
const line = (key) => ({ key, args: { ...SAMPLE }, keys: KEY_ARGS[key] || {} });
const FIRST = { 'join.orgs': 'jo_none', 'boardvote.races': 'be_none', 'workers.employers': 'wr_none', 'endorse.candidacies': 'en_none', 'shares.companies': 'sh_none', 'paper.waiting': 'sd_none_waiting' };
const PICKS = {
    'join.orgs': ['jo_org', {}], 'boardvote.races': ['be_race_item', { jurisdiction_id: 'j-1', election_id: 'e-1' }],
    'workers.employers': ['wr_employer', { vote: true, race_id: 'r-1', jurisdiction_id: 'j-1' }], 'agree.people': ['ag_person', {}],
    'agree.changes': ['ag_change_item', {}], 'endorse.candidacies': ['en_item', { checked: true }], 'endorse.requests': ['en_req_item', { candidacy_id: 'c-1' }],
    'shares.companies': ['sh_company', {}],
    'paper.waiting': ['sd_item', {}], 'paper.sendable': ['sd_item', { type: 'resident' }],
};

function facts(service, mode, subject, count = 3) {
    const guide = service.split('.')[0];
    const tag = mode === 'practice' ? { practice: true } : {};
    const found = mode === 'practice' || Boolean(subject);
    if (FIRST[service] && !found) {
        return { service, status: 'read', words: '', found: false, may_act: false, offer_practice: true, why: 'none', items: [], lines: [line(FIRST[service]), line('gate_practice')] };
    }
    if (PICKS[service]) {
        const [key, keep] = PICKS[service];
        const items = [...Array(count).keys()].map((i) => ({ id: 'i' + i, name: 'Sample ' + i, line: line(key), lines: [line(key)], keep }));
        return { service, status: 'read', found: true, may_act: true, open: true, items, lines: [], ...tag };
    }
    if (service === 'boardvote.ballot' || service === 'workers.ballot') {
        return { service, status: 'read', open: true, race_id: 'r-1', seats: 2,
            candidates: [0, 1, 2].map((i) => ({ id: 'c' + i, name: 'Sample candidate ' + i })), lines: [line('be_ballot_lines')], ...tag };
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
const LOADING = new Set(['c_flow', 'c_flow_org'].flatMap((ns) => Object.entries(CAT).filter(([k]) => k.startsWith(ns + '.') && /(^|_)loading$/.test(k)).map(([, v]) => v)));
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

test('the pick screen keeps the one item it is shown with the values it carries, and lists several to choose from', async () => {
    const def = json('resources/flows/board-election.json');
    for (const count of [1, 3]) {
        const run = runOf('board-election', 'race', 'practice');
        const net = network(def, run, count);
        const P = await page(net);
        const m = mount(P, { definition: def, run: { ...run } });
        await settle(12);
        const options = m.find((n) => n.props.role === 'radio');
        assert.equal(options.length, count, m.text());
        if (count === 1) assert.deepEqual(run.answers.race, { id: 'i0', name: 'Sample 0', jurisdiction_id: 'j-1', election_id: 'e-1' });
        else {
            assert.equal(run.answers.race, undefined, 'of several, the person picks');
            options[2].props.onClick?.();
            await settle(12);
            assert.deepEqual(run.answers.race, { id: 'i2', name: 'Sample 2', jurisdiction_id: 'j-1', election_id: 'e-1' });
        }
        m.unmount();
    }
});

test('the board ballot keeps only that the person is ready; the cast sends the ranking sealed with the act', async () => {
    const def = json('resources/flows/board-election.json');
    const run = runOf('board-election', 'rank', 'practice', { answers: { race: { id: 'r-1', name: 'Sample', jurisdiction_id: 'j-1' } } });
    const net = network(def, run);
    const sent = [];
    const fetch0 = net.fetch;
    net.fetch = async (url, opts = {}) => {
        const u = new URL(url, 'http://box');
        if ((opts.method || 'GET') === 'POST' && u.pathname.endsWith('/next')) {
            run.at = def.steps[def.steps.findIndex((x) => x.id === run.at) + 1].id;
            return { ok: true, status: 200, json: async () => ({ ...run }) };
        }
        if (u.pathname.includes('/acts/')) sent.push(opts.body ? JSON.parse(opts.body) : null);
        return fetch0(url, opts);
    };
    const P = await page(net);
    const m = mount(P, { definition: def, run: { ...run } });
    await settle(12);
    // The ranker moves focus after a press; the node tree of the test has no query, so it finds nothing to focus.
    for (const el of m.find((n) => String(n.props.class || '').split(' ').includes('br'))) el.querySelector = () => null;
    const add = m.find((n) => n.tag === 'button' && String(n.props['aria-label'] || '') === ORG.rank_add_name.replace('{name}', 'Sample candidate 1'));
    assert.equal(add.length, 1, m.text());
    add[0].props.onClick?.();
    await settle(12);
    assert.deepEqual(run.answers.rank, { ready: true });
    assert.ok(!JSON.stringify(run.answers).includes('c1'), 'the run keeps no name of the ranking');
    m.find((n) => n.props.id === 'fs-next')[0].props.onClick?.();
    await settle(16);
    const cast = m.find((n) => n.tag === 'button' && n.props['aria-busy'] !== undefined && n.props.id !== 'fs-next');
    assert.equal(cast.length, 1, m.text());
    cast[0].props.onClick?.();
    await settle(12);
    assert.deepEqual(sent, [{ sealed: { rankings: ['c1'] } }]);
    assert.ok(!JSON.stringify(run.answers).includes('c1'), 'the run keeps no ranking after the cast');
    m.unmount();
});

test('a real run the person cannot act in offers the practice of the same flow', async () => {
    for (const id of FLOWS.filter((f) => f !== 'make-agreement')) {
        const def = json('resources/flows/' + id + '.json');
        const first = def.steps.find((s) => s.read);
        const run = runOf(id, first.id, 'real');
        const net = network(def, run);
        const P = await page(net);
        const m = mount(P, { definition: def, run: { ...run } });
        await settle(12);
        const links = m.find((n) => n.tag === 'a' && String(n.props.href || '').endsWith('?mode=practice'));
        assert.equal(links.length, 1, id + ': ' + m.text());
        assert.ok(m.text().includes(ORG.gate_practice), id);
        m.unmount();
    }
});

test('the line keys of the six guides and the screens the flows use exist in c_flow_org', () => {
    const keys = Object.values(GUIDES).flatMap(keysOf);
    assert.deepEqual(keys.filter((k) => !(k in ORG)), []);
    for (const f of ['Org2Pick', 'BallotRank', 'BallotCast', 'BallotCount', 'BallotRanker', 'BallotRounds']) {
        const used = [...read('resources/js/Pages/Flows/screens/' + f + '.vue').matchAll(/w\('([a-z0-9_]+)'/g)].map((m) => m[1]);
        assert.deepEqual(used.filter((k) => !(k in ORG) && !CAT['c_flow.' + k]), [], f);
    }
});

test('the flow files: who, where, what is learnt, an act label on every act, three or four check questions, plain words', () => {
    for (const id of FLOWS) {
        const def = json('resources/flows/' + id + '.json');
        assert.equal(def.catalogue, 'c_flow_org', id);
        assert.ok(def.audience.length && !def.audience.includes('anyone'), id + ': audience');
        assert.ok(CAT['c_flow_launch.group_' + def.group.replace(/-/g, '_')], id + ': the group has its name');
        assert.ok(ORG[def.learn] && Number.isInteger(def.minutes), id + ': learn, minutes');
        assert.ok(def.launch.length >= 1, id + ': a launch on the page of its act');
        assert.deepEqual(def.modes, ['real', 'practice'], id);
        assert.ok(def.spoken_names.length >= 2, id + ': spoken names');
        for (const s of def.steps.filter((x) => x.kind === 'act')) assert.ok(ORG[s.act.label], id + '/' + s.id + ': act label');
        const check = def.steps.find((x) => x.kind === 'check');
        assert.ok(check && check.questions.length >= 3 && check.questions.length <= 4, id + ': check questions');
        assert.ok(check.questions.some((q) => q.options[0].value !== q.answer), id + ': the right answer is not always first');
        for (const s of def.steps) assert.ok(ORG[s.say].split(/\s+/).length <= 45, id + '/' + s.id + ': the assistant line is short');
        // A step that files a form, or a sealed one, never runs hands free.
        for (const s of def.steps.filter((x) => x.handsFree)) assert.ok(['info', 'choice'].includes(s.kind), id + '/' + s.id);
    }
    for (const [k, v] of Object.entries(ORG)) {
        assert.doesNotMatch(v, /—/, k);
        assert.doesNotMatch(v, /\bnodes?\b/i, k);
    }
    // The worker thresholds are read from the settings, never written as numbers in the words.
    for (const [k, v] of Object.entries(ORG)) assert.doesNotMatch(v, /\b100\b|\b2,?000\b/, k);
    // The two board ballots are sealed: the ranking goes with the act only.
    for (const id of ['board-election', 'worker-representation']) {
        assert.deepEqual(json('resources/flows/' + id + '.json').steps.find((s) => s.id === 'cast').act.sealed, ['rankings'], id);
    }
    // Every page that offers one of the acts places the flows' cards.
    for (const [file, surface] of [['resources/js/Pages/Organizations/OrgDetail.vue', 'organizations.detail'],
        ['resources/js/Pages/Organizations/BoardElections.vue', 'organizations.board'],
        ['resources/js/Pages/Organizations/CoDetermination.vue', 'organizations.co-determination'],
        ['resources/js/Pages/Economy/ResidentAgreements.vue', 'economy.resident-agreements'],
        ['resources/js/Pages/Social/PersonProfile.vue', 'people.candidacy.endorse']]) {
        assert.ok(read(file).includes('surface="' + surface + '"'), file);
    }
});
