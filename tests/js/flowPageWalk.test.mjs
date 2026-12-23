// node --experimental-vm-modules --test tests/js/flowPageWalk.test.mjs
//
// The flow page (Pages/Flows/Run.vue) walked step by step, for the four civic flows. The page is
// compiled and mounted in a vm with its real navigator, run client and screens; the network is a
// stub that answers each read service in the shape its PHP service answers
// (app/Services/Flows/Civic: ChamberVoteGuide, CourtHearingGuide, BallotFlow, BoardFlow).
//   - every step of every flow resolves to a screen, leaves its loading words and draws text with
//     no raw catalogue key and no unfilled {name};
//   - a step reads once: no second read on mount, none when the sound button is pressed;
//   - Next while a read is under way does nothing (no "Choose or fill in first"), and the read lands;
//   - a practice act says "Practice: checking", shows busy, and Back and Next wait on it;
//   - the page walks the same path as the server (facts.subject.named);
//   - the step title draws no focus ring.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';
import { createNavigator } from '../../resources/js/flows/navigator.js';
import { pathFor } from '../../resources/js/flows/engine.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
const FLOWS = ['ranked-ballot', 'board-chair-vote', 'chamber-vote', 'court-hearing'];
const CAT = englishCatalogue();
const nsOf = (ns) => Object.fromEntries(Object.entries(CAT).filter(([k]) => k.startsWith(ns + '.')).map(([k, v]) => [k.slice(ns.length + 1), v]));

/* ---- The read services, in the shapes their PHP services answer. ---- */

const SAMPLE = { hours: 24, date: '2027-03-01', time: '14:00', title: 'Sample bill', place: 'Sampleton', n: 5, q: 3, p: 4, more: 1, yes: 3, no: 1, abstain: 1, need: 4,
    left: 2, r: 4, docket: 'D-1', court: 'Sample court', for: 4, against: 1, cast: 1 };

/** Every line key a guide names, with the keys its dynamic lines build (a status, a ruling, an outcome). */
function guideKeys(file, prefixes) {
    const src = read(file);
    // The string literals of the guide that name a line; court_name is a column of judiciaries.
    const keys = new Set([...src.matchAll(/'((?:leg|court|gate)_[a-z0-9_]*[a-z0-9])'/g)].map((m) => m[1]).filter((k) => k !== 'court_name'));
    for (const [prefix, values] of Object.entries(prefixes)) for (const v of values) keys.add(prefix + v);
    return [...keys];
}
const constants = (file, re) => [...read(file).matchAll(re)].map((m) => m[1]);
const COURT_STATES = constants('app/Models/CourtCase.php', /const STATUS_[A-Z_]+ = '([a-z_]+)'/g);
const OUTCOMES = constants('app/Models/Verdict.php', /const OUTCOME_[A-Z_]+ = '([a-z_]+)'/g);
const CHAMBER_KEYS = guideKeys('app/Services/Flows/Civic/ChamberVoteGuide.php', { leg_value_: ['yes', 'no', 'abstain'] });
const COURT_KEYS = guideKeys('app/Services/Flows/Civic/CourtHearingGuide.php',
    { court_state_: COURT_STATES, court_ruling_: ['granted', 'denied', 'admitted', 'excluded'], court_outcome_: OUTCOMES });

/** A line as ChamberVoteGuide::line makes it; a {value}/{ruling}/{outcome} name takes a catalogue key. */
function lineOf(key, cat) {
    const keys = {};
    for (const [name, prefix] of [['value', 'leg_value_'], ['ruling', 'court_ruling_'], ['outcome', 'court_outcome_']]) {
        if ((cat[key] || '').includes('{' + name + '}')) keys[name] = Object.keys(cat).find((k) => k.startsWith(prefix));
    }
    return { key, args: { ...SAMPLE }, keys };
}
const sayable = (k) => !/^(leg_value_|court_state_|court_ruling_|court_outcome_)/.test(k);

function facts(service, mode, subject) {
    const civicA = nsOf('c_flow_civic_a');
    const found = mode === 'practice' || Boolean(subject);
    if (service.startsWith('chamber.') || service === 'court.docket' || service === 'court.floor') {
        const court = service.startsWith('court.');
        const base = { service, status: 'read', words: '', found, who: court ? ['R-19', 'R-20'] : ['R-09'] };
        if (!found) return { ...base, lines: [lineOf(court ? 'court_none' : 'leg_floor_none', civicA), lineOf('gate_practice', civicA)], may_act: false, offer_practice: true };
        const keys = (court ? COURT_KEYS : CHAMBER_KEYS).filter(sayable);
        return { ...base, lines: keys.map((k) => lineOf(k, civicA)), may_act: true, ...(mode === 'practice' ? { practice: true } : {}) };
    }
    const tag = mode === 'practice' ? { practice: true } : {};
    const race = { status: 'read', race_id: 'race-1', election_id: 'el-1', jurisdiction_id: 'j-1', place: 'Sampleton', seats: 5, closes_at: '2026-12-31T12:00:00Z', ...tag };
    const members = [
        { id: 's1', name: 'Ada', side: 'owner', mine: true }, { id: 's2', name: 'Bo', side: 'owner', mine: false },
        { id: 's3', name: 'Cy', side: 'worker', mine: false },
    ];
    const count = { seats: 1, quota: 0, total: 3, elected: ['Ada'], rounds: [
        { n: 1, action: 'elect', who: 'Ada', tallies: [{ name: 'Ada', votes: 2 }, { name: 'Bo', votes: 1 }], transfer: null },
    ] };
    switch (service) {
        case 'ballot.race': return { service, ...race, open: true, many: false, candidates: [{ id: 'c1', name: 'Ada' }, { id: 'c2', name: 'Bo' }] };
        case 'ballot.races': return { service, status: 'read', races: [race, { ...race, race_id: 'race-2', place: 'Otherton' }], ...tag };
        // Work row W-0864: the practice board is at parity (2,000 workers, 3 owner seats, 3 worker seats).
        case 'board.seats': return mode === 'practice'
            ? { service, status: 'read', organization_id: 'org-1', organization: 'Sample Works', board_id: 'b-1', my_side: 'worker',
                owner_seats: 3, workers: 2000, first_worker_seat_at: 100, parity_at: 2000, worker_seats_by_rule: 3, next_worker_seat_at: null,
                members, open: true, vote_open: true, ...tag }
            : { service, status: 'read', organization_id: 'org-1', organization: 'Sample Works', board_id: 'b-1', my_side: 'owner',
                owner_seats: 2, workers: 150, first_worker_seat_at: 100, parity_at: 2000, worker_seats_by_rule: 1, next_worker_seat_at: 500,
                members, open: true, vote_open: true, ...tag };
        case 'board.result': return { service, status: 'read', cast: 3, serving: 3, state: 'closed', outcome: 'adopted', winner: 'Ada', count, ...tag };
        default: throw new Error('no shape for ' + service);
    }
}

/* ---- The page in a vm, with a stub network. ---- */

const noop = () => {};
function network(def, run, { delay = 0, actDelay = 0 } = {}) {
    const log = [];
    let release = null;
    const gate = () => (delay === 'hold' ? new Promise((r) => { release = r; }) : new Promise((r) => setTimeout(r, delay)));
    const reply = (body) => ({ ok: true, status: 200, json: async () => body });
    async function fetch(url, opts = {}) {
        const method = opts.method || 'GET';
        const u = new URL(url, 'http://box');
        log.push(method + ' ' + u.pathname);
        const step = u.pathname.match(/\/steps\/([a-z0-9-]+)$/)?.[1];
        if (method === 'GET' && step) {
            await gate();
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
            await new Promise((r) => setTimeout(r, actDelay));
            const rec = { status: 'accepted', practice: run.mode === 'practice', name: 'Sample form', form: 'F-LEG-004' };
            run.acts = { ...run.acts, [act]: rec };
            return reply({ act: rec, again: false, ...run });
        }
        return reply({ ...run });
    }
    return { fetch, log, release: () => release?.(), reads: () => log.filter((l) => l.startsWith('GET ') && l.includes('/steps/')).length };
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

/* The words a screen shows while it waits, in every catalogue of the four flows. */
const LOADING = new Set(['c_flow', 'c_flow_civic_a', 'c_flow_civic_b']
    .flatMap((ns) => Object.entries(nsOf(ns)).filter(([k]) => /(^|_)loading$/.test(k)).map(([, v]) => v)));

function rawKeys(text) {
    const out = [];
    for (const m of text.matchAll(/\b(?:c_[a-z0-9_]+\.)?[a-z][a-z0-9]*(?:_[a-z0-9]+)+\b/g)) out.push(m[0]);
    for (const m of text.matchAll(/\{[a-z_]+\}/g)) out.push(m[0]);
    return out;
}

for (const id of FLOWS) {
    const def = json('resources/flows/' + id + '.json');
    for (const mode of ['practice', 'real']) {
        test(`${id} (${mode}): every step resolves, leaves its loading words and shows no raw key`, async () => {
            const problems = [];
            for (const s of def.steps) {
                const run = runOf(id, s.id, mode);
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

test('W-0864: the practice board at 2,000 workers shows the worker side equal to the owner side', async () => {
    const def = json('resources/flows/board-chair-vote.json');
    const sample = json('resources/flows/scenarios/sample-board.json').world[0].with;
    assert.ok(sample.workers >= 2000, 'the sample workforce is at the parity threshold');
    assert.equal(sample.worker_side.length, sample.owners.length, 'the sample board seats as many workers as owners');
    for (const [mode, parity] of [['practice', true], ['real', false]]) {
        const run = runOf('board-chair-vote', 'board', mode);
        const net = network(def, run);
        const P = await page(net);
        const m = mount(P, { definition: def, run: { ...run } });
        await settle(12);
        const text = m.text();
        if (parity) {
            assert.match(text, /The board is at parity: the worker side and the owner side each hold 3 seats\./);
            assert.match(text, /By that rule this board has 3 worker seats\./);
            assert.doesNotMatch(text, /The next worker seat comes at/);
        } else {
            assert.doesNotMatch(text, /The board is at parity/);
        }
        m.unmount();
    }
});

test('the page reads a step once: no second read on mount, none when sound is toggled', async () => {
    const def = json('resources/flows/chamber-vote.json');
    const run = runOf('chamber-vote', 'floor', 'practice');
    const net = network(def, run, { delay: 5 });
    const P = await page(net);
    const m = mount(P, { definition: def, run: { ...run } });
    await settle(12);
    assert.equal(net.reads(), 1);
    const button = m.find((n) => n.props['aria-pressed'] !== undefined)[0];
    button.props.onClick();
    await settle(6);
    button.props.onClick();
    await settle(6);
    assert.equal(net.reads(), 1, 'the sound button reads nothing');
    assert.match(m.text(), /The question: shall the bill "Sample bill" pass\?/);
    m.unmount();
});

test('the navigator asks once per step while nothing changes, and asks again after a change', async () => {
    let calls = 0;
    let answerOf = null;
    const api = {
        read: async () => { calls++; await new Promise((r) => setTimeout(r, 5)); return { words: 'w' + calls }; },
        answer: async (step, values) => { answerOf = values; return { ...run, answers: { [step]: values } }; },
    };
    const def = json('resources/flows/chamber-vote.json');
    const run = runOf('chamber-vote', 'floor', 'practice');
    const nav = createNavigator({ definition: def, run, api });
    const [a, b] = await Promise.all([nav.read(), nav.read()]);
    assert.equal(calls, 1, 'two reads under way at once are one request');
    assert.equal(a, b);
    await nav.read();
    assert.equal(calls, 1, 'a step read already, with nothing changed, is not read again');
    await nav.answer({ value: 'yes' });
    assert.deepEqual(answerOf, { value: 'yes' });
    await nav.read();
    assert.equal(calls, 2, 'a changed answer makes the next read ask again');
});

test('Next while the step still reads does nothing, and the read lands', async () => {
    const def = json('resources/flows/ranked-ballot.json');
    const run = runOf('ranked-ballot', 'race', 'practice');
    const net = network(def, run, { delay: 'hold' });
    const P = await page(net);
    const m = mount(P, { definition: def, run: { ...run } });
    await settle(4);
    const next = m.find((n) => n.props.id === 'fs-next')[0];
    assert.equal(next.props['aria-disabled'], 'true');
    assert.equal(next.props['aria-busy'], 'true');
    next.props.onClick();
    next.props.onClick();
    await settle(4);
    assert.ok(!m.text().includes(CAT['c_flow.need_pick']), 'no need-pick words');
    assert.ok(!net.log.some((l) => l.startsWith('POST') && l.endsWith('/next')), 'no move while the read runs');
    net.release();
    await settle(12);
    assert.match(m.text(), /Sampleton/);
    assert.equal(net.reads(), 1);
    m.unmount();
});

test('a practice act says "Practice: checking", shows busy, and Back and Next wait on it', async () => {
    const def = json('resources/flows/chamber-vote.json');
    const run = runOf('chamber-vote', 'cast', 'practice', { answers: { branch: { value: 'pass' }, value: { value: 'yes' } } });
    const net = network(def, run, { actDelay: 30 });
    const P = await page(net);
    const m = mount(P, { definition: def, run: { ...run } });
    await settle(4);
    const button = () => m.find((n) => n.tag === 'button' && n.props.class === 'fs-btn fs-btn--primary' || (n.tag === 'button' && /fs-btn--busy/.test(JSON.stringify(n.props.class))))
        .find((n) => n.props.id !== 'fs-next');
    button().props.onClick();
    await settle(2);
    const b = button();
    assert.match(m.text(), /Practice: checking/);
    assert.equal(b.props['aria-busy'], 'true');
    const next = m.find((n) => n.props.id === 'fs-next')[0];
    assert.equal(next.props['aria-disabled'], 'true');
    const back = m.find((n) => n.tag === 'button' && /fs-btn--ghost/.test(String(n.props.class)))[0];
    assert.equal(back.props['aria-disabled'], 'true');
    await new Promise((r) => setTimeout(r, 40));
    await settle(6);
    assert.doesNotMatch(m.text(), /Practice: checking/);
    m.unmount();
});

test('the page walks the path the server walks (facts.subject.named)', () => {
    const named = (run) => ({ mode: run.mode, variant: null, signed_in: true,
        subject: { named: run.mode === 'practice' || /^[a-z][a-z0-9_-]{0,39}:[0-9a-f-]{36}$/i.test(run.subject) } });
    for (const id of FLOWS) {
        const def = json('resources/flows/' + id + '.json');
        for (const run of [runOf(id, def.steps[0].id, 'practice'), runOf(id, def.steps[0].id, 'real', { subject: 'vote:0b6d2c1e-1111-4222-8333-944455556666' }), runOf(id, def.steps[0].id, 'real')]) {
            const nav = createNavigator({ definition: def, run, api: {} });
            const server = pathFor(def.steps, {}, named(run));
            assert.equal(nav.progress().count, server.length, `${id} ${run.mode} ${run.subject || 'no subject'}`);
        }
    }
});

test('the step title draws no focus ring on any screen class; controls keep theirs', () => {
    const css = read('resources/css/cga/first-start.css');
    const rule = css.match(/\.fs-h:focus, \.fs-h:focus-visible, #fs-h:focus, #fs-h:focus-visible \{([^}]*)\}/);
    assert.ok(rule, 'one rule covers the title by class and by id');
    assert.match(rule[1], /outline: none !important/);
    assert.match(rule[1], /box-shadow: none !important/);
    assert.doesNotMatch(css, /\.fs-h:focus-visible \{[^}]*outline: 3px/);
    assert.match(read('resources/css/cga/components.css'), /:focus-visible \{[^}]*box-shadow: var\(--ring-focus\)/, 'controls keep the shared ring');
});

test('the line keys of the civic guides exist in c_flow_civic_a', () => {
    const cat = nsOf('c_flow_civic_a');
    assert.deepEqual([...CHAMBER_KEYS, ...COURT_KEYS].filter((k) => !(k in cat)), []);
});
