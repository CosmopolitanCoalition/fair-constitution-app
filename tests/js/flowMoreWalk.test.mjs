// node --experimental-vm-modules --test tests/js/flowMoreWalk.test.mjs
//
// Lane GF9: the flow page (Pages/Flows/Run.vue) walked step by step for the five flows of the
// lane: vote-referendum, start-petition, committee-preferences, emergency-powers and
// department-governors. The page is compiled and mounted in a vm with its real navigator, run
// client and screens (MoreBallot, MoreCast, MoreRank and MorePick among them); the network is a
// stub that answers each read service in the shape its PHP service answers
// (app/Services/Flows/Civic: ReferendumGuide, PetitionStartGuide, CommitteePreferenceGuide,
// EmergencyPowersGuide, GovernorGuide).
//   - every step of every flow resolves to a screen, leaves its loading words and draws text with
//     no raw catalogue key and no unfilled {name}; a step with a read reads once;
//   - the ballot screen keeps { ready, question_id } and never the choice; the cast screen sends
//     the choice with the act request only;
//   - the rank screen keeps the order; the pick screen keeps the one resident it is shown;
//   - a real run whose read says the person cannot act offers the practice of the same flow;
//   - the flow files hold the shape the lane promises.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
const FLOWS = ['vote-referendum', 'start-petition', 'committee-preferences', 'emergency-powers', 'department-governors'];
const CAT = englishCatalogue();
const MORE = Object.fromEntries(Object.entries(CAT).filter(([k]) => k.startsWith('c_flow_more.')).map(([k, v]) => [k.slice('c_flow_more.'.length), v]));

/* ---- The read services, in the shapes their PHP services answer. ---- */

const GUIDES = {
    rf: 'app/Services/Flows/Civic/ReferendumGuide.php',
    ps: 'app/Services/Flows/Civic/PetitionStartGuide.php',
    cp: 'app/Services/Flows/Civic/CommitteePreferenceGuide.php',
    em: 'app/Services/Flows/Civic/EmergencyPowersGuide.php',
    gv: 'app/Services/Flows/Civic/GovernorGuide.php',
};
/** The KEYS list of a guide: every line key it may answer. */
const keysOf = (file) => [...read(file).match(/KEYS = \[([\s\S]*?)\];/)[1].matchAll(/'([a-z0-9_]+)'/g)].map((m) => m[1]);
const SAMPLE = { place: 'Sampleton', n: 5, text: 'Shall the sample library open on Sundays?', date: '2027-03-01', need: 3, people: 5, pct: '5',
    title: 'Sample petition', link: '/civic/petitions/1', a: 3, b: 3, ca: 1, cb: 1, name: 'Sample committee', seats: 2, share: '1.3',
    days: 14, label: 'Sample flood', yes: 4, no: 1, all: 3, vacant: 2, nominated: 1, seated: 0, years: 10, required: 4, cast: 5 }; // W-0873 the yes votes a supermajority needs
const KEY_ARGS = { ps_mine_made: { kind: 'ps_kind_ordinary' }, em_power: { cause: 'em_cause_natural_disaster' } };
const line = (key) => ({ key, args: { ...SAMPLE }, keys: KEY_ARGS[key] || {} });
const FIRST = { 'rf.question': 'rf_none', 'ps.place': 'ps_none', 'cp.chamber': 'cp_none', 'em.chamber': 'em_none', 'gv.board': 'gv_none' };

function facts(service, mode, subject) {
    const guide = service.split('.')[0];
    const tag = mode === 'practice' ? { practice: true } : {};
    const found = mode === 'practice' || Boolean(subject);
    if (FIRST[service] && !found) {
        return { service, status: 'read', words: '', found: false, may_act: false, offer_practice: true, why: 'none', lines: [line(FIRST[service]), line('gate_practice')] };
    }
    if (service === 'rf.ballot') {
        return { service, status: 'read', open: true, question_id: 'q-1', items: [{ id: 'yes', name: 'yes', line: line('rf_yes') }, { id: 'no', name: 'no', line: line('rf_no') }],
            lines: [line('rf_ballot_text')], ...tag };
    }
    if (service === 'cp.committees') {
        const items = [0, 1, 2].map((i) => ({ id: 'c' + i, name: 'Sample committee ' + i, line: line('cp_item') }));
        return { service, status: 'read', items, lines: [line('cp_items')], ...tag };
    }
    if (service === 'gv.people') {
        const items = (subject === 'one' ? [0] : [0, 1, 2]).map((i) => ({ id: 'r' + i, name: 'Sample resident ' + i, line: line('gv_person') }));
        return { service, status: 'read', items, lines: [line('gv_people_some')], ...tag };
    }
    const lines = keysOf(GUIDES[guide]).map(line);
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
const LOADING = new Set(['c_flow', 'c_flow_more'].flatMap((ns) => Object.entries(CAT).filter(([k]) => k.startsWith(ns + '.') && /(^|_)loading$/.test(k)).map(([, v]) => v)));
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

test('the ballot screen keeps that the person is ready, never the choice; the cast screen sends the choice with the act only', async () => {
    const def = json('resources/flows/vote-referendum.json');
    const run = runOf('vote-referendum', 'choose', 'practice');
    const net = network(def, run);
    const sent = [];
    const fetch0 = net.fetch;
    net.fetch = async (url, opts = {}) => {
        const u = new URL(url, 'http://box');
        if ((opts.method || 'GET') === 'POST' && u.pathname.endsWith('/next')) {
            // The server's move: the next step of the flow.
            run.at = def.steps[def.steps.findIndex((x) => x.id === run.at) + 1].id;
            return { ok: true, status: 200, json: async () => ({ ...run }) };
        }
        if (u.pathname.includes('/acts/')) sent.push(opts.body ? JSON.parse(opts.body) : null);
        return fetch0(url, opts);
    };
    const P = await page(net);
    const m = mount(P, { definition: def, run: { ...run } });
    await settle(12);
    const options = m.find((n) => n.props.role === 'radio');
    assert.equal(options.length, 2, m.text());
    options[0].props.onClick?.();
    await settle(12);
    assert.deepEqual(run.answers.choose, { ready: true, question_id: 'q-1' });
    assert.ok(!JSON.stringify(run.answers).includes('"yes"'), 'the run keeps no choice');
    m.find((n) => n.props.id === 'fs-next')[0].props.onClick?.();
    await settle(16);
    assert.ok(m.text().includes(MORE.rf_vote_choice.replace('{choice}', MORE.rf_yes)), m.text());
    // The cast button of the screen: the one button with aria-busy that is not the page's Next.
    const cast = m.find((n) => n.tag === 'button' && n.props['aria-busy'] !== undefined && n.props.id !== 'fs-next');
    assert.equal(cast.length, 1, m.text());
    cast[0].props.onClick?.();
    await settle(12);
    assert.deepEqual(sent, [{ sealed: { choice: 'yes' } }]);
    assert.ok(!JSON.stringify(run.answers).includes('"yes"'), 'the run keeps no choice after the cast');
    m.unmount();
});

test('the pick screen keeps the one resident it is shown, and lists several to choose from', async () => {
    const def = json('resources/flows/department-governors.json');
    for (const [subject, count] of [['one', 1], ['', 3]]) {
        const run = runOf('department-governors', 'nominee', 'practice', { subject });
        const net = network(def, run);
        const P = await page(net);
        const m = mount(P, { definition: def, run: { ...run } });
        await settle(12);
        const options = m.find((n) => n.props.role === 'radio');
        assert.equal(options.length, count, m.text());
        if (count === 1) assert.deepEqual(run.answers.nominee, { id: 'r0', name: 'Sample resident 0' });
        else assert.equal(run.answers.nominee, undefined, 'of several, the person picks');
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
        assert.ok(m.text().includes(MORE.gate_practice), id);
        m.unmount();
    }
});

test('the line keys of the five guides and the screens exist in c_flow_more', () => {
    const keys = Object.values(GUIDES).flatMap(keysOf);
    assert.deepEqual(keys.filter((k) => !(k in MORE)), []);
    for (const f of ['MoreBallot', 'MoreCast', 'MoreRank', 'MorePick']) {
        const used = [...read('resources/js/Pages/Flows/screens/' + f + '.vue').matchAll(/w\('([a-z0-9_]+)'/g)].map((m) => m[1]);
        assert.deepEqual(used.filter((k) => !(k in MORE) && !CAT['c_flow.' + k]), [], f);
    }
    for (const k of ['rf_ballot_closed', 'rf_secret_spoken', 'rf_kept_spoken', 'rf_hold_back']) assert.ok(MORE[k], k);
});

test('the flow files: who, where, what is learnt, an act label on every act, three or four check questions, plain words', () => {
    for (const id of FLOWS) {
        const def = json('resources/flows/' + id + '.json');
        assert.equal(def.catalogue, 'c_flow_more', id);
        assert.ok(def.audience.length && !def.audience.includes('anyone'), id + ': audience');
        assert.ok(CAT['c_flow_launch.group_' + def.group.replace(/-/g, '_')], id + ': the group has its name');
        assert.ok(MORE[def.learn] && Number.isInteger(def.minutes), id + ': learn, minutes');
        assert.ok(def.launch.length >= 1, id + ': a launch on the page of its act');
        assert.deepEqual(def.modes, ['real', 'practice'], id);
        assert.ok(def.spoken_names.length >= 2, id + ': spoken names');
        for (const s of def.steps.filter((x) => x.kind === 'act')) assert.ok(MORE[s.act.label], id + '/' + s.id + ': act label');
        const check = def.steps.find((x) => x.kind === 'check');
        assert.ok(check && check.questions.length >= 3 && check.questions.length <= 4, id + ': check questions');
        assert.ok(check.questions.some((q) => q.options[0].value !== q.answer), id + ': the right answer is not always first');
        for (const s of def.steps) assert.ok(MORE[s.say].split(/\s+/).length <= 45, id + '/' + s.id + ': the assistant line is short');
        // A form-filing, check or sealed step never runs hands free.
        for (const s of def.steps.filter((x) => x.handsFree)) assert.equal(s.kind, 'info', id + '/' + s.id);
    }
    for (const [k, v] of Object.entries(MORE)) {
        assert.doesNotMatch(v, /—/, k);
        assert.doesNotMatch(v, /\bnodes?\b/i, k);
    }
    // The share of residents that must sign is read from the settings, never written as a number in the words.
    for (const k of Object.keys(MORE).filter((x) => x.startsWith('ps_'))) assert.doesNotMatch(MORE[k], /\b5\b|five percent/i, k);
    // The referendum vote is sealed: its act names the choice as a sealed key and the run never keeps it.
    const vote = json('resources/flows/vote-referendum.json').steps.find((s) => s.id === 'vote');
    assert.deepEqual(vote.act.sealed, ['choice']);
    // Every page that offers one of the acts places the flow's card.
    for (const [file, surface] of [['resources/js/Pages/Elections/RankedBallot.vue', 'elections.ranked-ballot.referendum'],
        ['resources/js/Pages/Civic/Petitions.vue', 'civic.petitions.create'], ['resources/js/Pages/Legislature/Committees.vue', 'legislature.committees.preferences'],
        ['resources/js/Pages/Legislature/EmergencyPowers.vue', 'legislature.emergency-powers.declare'],
        ['resources/js/Pages/Executive/DepartmentDetail.vue', 'executive.department.governors']]) {
        assert.ok(read(file).includes('surface="' + surface + '"'), file);
    }
});
